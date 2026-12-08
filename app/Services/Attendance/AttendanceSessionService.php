<?php

namespace App\Services\Attendance;

use App\Models\Employee;
use App\Models\EmployeeAttendanceSession;
use App\Models\EmployeeWorkSchedule;
use App\Models\SchoolCalendarDay;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AttendanceSessionService
{
    /**
     * Dapatkan sesi presensi aktif untuk event pegawai (mendukung shift melewati tengah malam).
     */
    public function resolveSessionForEvent(Employee $employee, Carbon $now, bool $createIfMissing = true): EmployeeAttendanceSession
    {
        if (!$employee->is_active) {
            throw new InvalidArgumentException('Pegawai berstatus nonaktif dan tidak dapat melakukan presensi.');
        }

        // Cek apakah ada sesi open yang sudah check-in (termasuk shift malam dari hari kemarin)
        $yesterdayStr = $now->copy()->subDay()->toDateString();
        $todayStr = $now->toDateString();

        $openCheckedInSession = EmployeeAttendanceSession::where('employee_id', $employee->id)
            ->where('session_state', EmployeeAttendanceSession::STATE_OPEN)
            ->whereNotNull('first_check_in_at')
            ->where(function ($q) use ($yesterdayStr, $todayStr) {
                $q->whereDate('attendance_date', $todayStr)
                    ->orWhereDate('attendance_date', $yesterdayStr);
            })
            ->orderByDesc('attendance_date')
            ->first();

        if ($openCheckedInSession) {
            return $openCheckedInSession;
        }

        // Cek sesi pada hari ini yang mungkin masih open tanpa check-in (atau closed/cancelled)
        $todaySession = EmployeeAttendanceSession::where('employee_id', $employee->id)
            ->whereDate('attendance_date', $todayStr)
            ->first();

        if ($todaySession) {
            return $todaySession;
        }

        // Cek apakah ada sesi shift malam kemarin yang masih open dan sedang berada dalam rentang waktunya
        $yesterdayOpen = EmployeeAttendanceSession::where('employee_id', $employee->id)
            ->whereDate('attendance_date', $yesterdayStr)
            ->where('session_state', EmployeeAttendanceSession::STATE_OPEN)
            ->first();

        if (
            $yesterdayOpen
            && $yesterdayOpen->scheduled_start_at
            && $yesterdayOpen->scheduled_end_at
            && $yesterdayOpen->scheduled_end_at->isSameDay($now)
            && $now->lessThanOrEqualTo($yesterdayOpen->scheduled_end_at)
        ) {
            return $yesterdayOpen;
        }

        if (!$createIfMissing) {
            throw new InvalidArgumentException('Sesi presensi untuk hari ini belum tersedia.');
        }

        return $this->getOrCreateSessionForDate($employee, $now);
    }

    /**
     * Dapatkan sesi presensi hari ini atau buat baru jika belum ada (On-demand generation).
     */
    public function getOrCreateTodaySession(Employee $employee, ?Carbon $now = null): EmployeeAttendanceSession
    {
        return $this->getOrCreateSessionForDate($employee, $now ?: Carbon::now());
    }

    /**
     * Dapatkan atau buat sesi presensi pada tanggal kerja tertentu dengan proteksi concurrency.
     */
    public function getOrCreateSessionForDate(Employee $employee, Carbon $date): EmployeeAttendanceSession
    {
        $dateStr = $date->toDateString();

        try {
            return DB::transaction(function () use ($employee, $date, $dateStr) {
                $lockedEmployee = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();

                $existingSession = EmployeeAttendanceSession::where('employee_id', $lockedEmployee->id)
                    ->whereDate('attendance_date', $dateStr)
                    ->lockForUpdate()
                    ->first();

                if ($existingSession) {
                    return $existingSession;
                }

                if (!$lockedEmployee->is_active) {
                    throw new InvalidArgumentException('Pegawai berstatus nonaktif sehingga sesi presensi tidak dapat dibuat.');
                }

                $calendarDay = SchoolCalendarDay::whereDate('calendar_date', $dateStr)->first();
                if ($calendarDay && !$calendarDay->is_working_day) {
                    throw new InvalidArgumentException('Tanggal ini tercatat sebagai hari libur pada kalender sekolah.');
                }

                $empSchedule = $lockedEmployee->getActiveWorkSchedule($dateStr);
                if (!$empSchedule) {
                    throw new InvalidArgumentException('Pegawai belum memiliki jadwal kerja aktif untuk tanggal ini.');
                }

                $workSchedule = $empSchedule->workSchedule;
                if (!$workSchedule || !$workSchedule->is_active) {
                    throw new InvalidArgumentException('Jadwal kerja pegawai sedang non-aktif.');
                }

                $dayOfWeek = $date->dayOfWeekIso;
                $isScheduledDay = $workSchedule->days->contains('day_of_week', $dayOfWeek);

                if (!$isScheduledDay) {
                    throw new InvalidArgumentException('Hari ini bukan hari kerja sesuai jadwal pegawai.');
                }

                [$scheduledStartAt, $scheduledEndAt] = $this->buildScheduledDateTimes($dateStr, $workSchedule);

                return EmployeeAttendanceSession::create([
                    'employee_id' => $lockedEmployee->id,
                    'employee_work_schedule_id' => $empSchedule->id,
                    'school_calendar_day_id' => $calendarDay?->id,
                    'attendance_date' => $dateStr,
                    'session_state' => EmployeeAttendanceSession::STATE_OPEN,
                    'attendance_status' => EmployeeAttendanceSession::STATUS_ALPHA,
                    'scheduled_start_at' => $scheduledStartAt,
                    'scheduled_end_at' => $scheduledEndAt,
                    'snapshot_schedule_name' => $workSchedule->name,
                    'snapshot_start_time' => $workSchedule->start_time,
                    'snapshot_end_time' => $workSchedule->end_time,
                    'snapshot_check_in_open_minutes' => $workSchedule->check_in_open_minutes,
                    'snapshot_late_tolerance_minutes' => $workSchedule->late_tolerance_minutes,
                    'snapshot_early_leave_tolerance_minutes' => $workSchedule->early_leave_tolerance_minutes ?? 0,
                    'snapshot_evaluation_after_minutes' => $workSchedule->evaluation_after_minutes,
                    'late_minutes' => 0,
                    'early_leave_minutes' => 0,
                    'total_temporary_out_minutes' => 0,
                    'total_work_minutes' => 0,
                ]);
            });
        } catch (QueryException $e) {
            if ($this->isUniqueConstraintViolation($e)) {
                return EmployeeAttendanceSession::where('employee_id', $employee->id)
                    ->whereDate('attendance_date', $dateStr)
                    ->firstOrFail();
            }

            throw $e;
        }
    }

    /**
     * Generate sesi absensi massal secara idempoten untuk seluruh pegawai aktif pada tanggal tertentu.
     */
    public function generateSessionsForDate(Carbon $date): int
    {
        $dateStr = $date->toDateString();
        $dayOfWeek = $date->dayOfWeekIso;

        $calendarDay = SchoolCalendarDay::whereDate('calendar_date', $dateStr)->first();
        if ($calendarDay && !$calendarDay->is_working_day) {
            return 0;
        }

        $activeEmployees = Employee::active()
            ->with([
                'employeeWorkSchedules' => function ($q) use ($dateStr) {
                    $q->where('effective_from', '<=', $dateStr)
                        ->where(function ($sub) use ($dateStr) {
                            $sub->whereNull('effective_until')->orWhere('effective_until', '>=', $dateStr);
                        })
                        ->latest('effective_from');
                },
                'employeeWorkSchedules.workSchedule.days',
            ])
            ->get();

        $existingEmployeeIds = EmployeeAttendanceSession::whereDate('attendance_date', $dateStr)
            ->pluck('employee_id')
            ->flip();

        $count = 0;

        foreach ($activeEmployees as $employee) {
            if ($existingEmployeeIds->has($employee->id)) {
                continue;
            }

            $empSchedule = $employee->employeeWorkSchedules->first();
            if (!$empSchedule || !$empSchedule->workSchedule || !$empSchedule->workSchedule->is_active) {
                continue;
            }

            $workSchedule = $empSchedule->workSchedule;
            if (!$workSchedule->days->contains('day_of_week', $dayOfWeek)) {
                continue;
            }

            try {
                DB::transaction(function () use ($employee, $empSchedule, $workSchedule, $calendarDay, $dateStr, &$count) {
                    $alreadyExists = EmployeeAttendanceSession::where('employee_id', $employee->id)
                        ->whereDate('attendance_date', $dateStr)
                        ->lockForUpdate()
                        ->exists();

                    if ($alreadyExists) {
                        return;
                    }

                    [$scheduledStartAt, $scheduledEndAt] = $this->buildScheduledDateTimes($dateStr, $workSchedule);

                    EmployeeAttendanceSession::create([
                        'employee_id' => $employee->id,
                        'employee_work_schedule_id' => $empSchedule->id,
                        'school_calendar_day_id' => $calendarDay?->id,
                        'attendance_date' => $dateStr,
                        'session_state' => EmployeeAttendanceSession::STATE_OPEN,
                        'attendance_status' => EmployeeAttendanceSession::STATUS_ALPHA,
                        'scheduled_start_at' => $scheduledStartAt,
                        'scheduled_end_at' => $scheduledEndAt,
                        'snapshot_schedule_name' => $workSchedule->name,
                        'snapshot_start_time' => $workSchedule->start_time,
                        'snapshot_end_time' => $workSchedule->end_time,
                        'snapshot_check_in_open_minutes' => $workSchedule->check_in_open_minutes,
                        'snapshot_late_tolerance_minutes' => $workSchedule->late_tolerance_minutes,
                        'snapshot_early_leave_tolerance_minutes' => $workSchedule->early_leave_tolerance_minutes ?? 0,
                        'snapshot_evaluation_after_minutes' => $workSchedule->evaluation_after_minutes,
                        'late_minutes' => 0,
                        'early_leave_minutes' => 0,
                        'total_temporary_out_minutes' => 0,
                        'total_work_minutes' => 0,
                    ]);

                    $count++;
                });
            } catch (QueryException $e) {
                if (!$this->isUniqueConstraintViolation($e)) {
                    throw $e;
                }
            }
        }

        return $count;
    }

    /**
     * Hitung DATETIME jadwal masuk dan pulang (mendukung shift melewati tengah malam).
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function buildScheduledDateTimes(string $dateStr, WorkSchedule $workSchedule): array
    {
        $startAt = Carbon::parse("{$dateStr} {$workSchedule->start_time}");
        $endAt = Carbon::parse("{$dateStr} {$workSchedule->end_time}");

        if ($endAt->lessThan($startAt)) {
            $endAt->addDay();
        }

        return [$startAt, $endAt];
    }

    protected function isUniqueConstraintViolation(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? null;
        $driverCode = $e->errorInfo[1] ?? null;

        return $sqlState === '23000' || $driverCode === 1062 || $driverCode === 19;
    }
}

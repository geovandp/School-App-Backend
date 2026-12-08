<?php

namespace App\Services\Attendance;

use App\Models\Employee;
use App\Models\EmployeeAttendanceEvent;
use App\Models\EmployeeAttendanceRequest;
use App\Models\EmployeeAttendanceSession;
use App\Models\EmployeeAttendanceStatusHistory;
use App\Models\EmployeeAttendanceViolation;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AttendanceEventService
{
    public function __construct(
        protected AttendanceSessionService $sessionService
    ) {}

    /**
     * Validasi radius geofencing sekolah.
     */
    protected function validateLocation(float $latitude, float $longitude): void
    {
        if (!EmployeeAttendanceEvent::isWithinAllowedRadius($latitude, $longitude)) {
            $maxKm = config('attendance.max_radius_meters', 1000) / 1000;
            throw new InvalidArgumentException("Lokasi Anda berada di luar radius presensi yang diizinkan (maksimal {$maxKm} km dari sekolah).");
        }
    }

    /**
     * Record Check-In menggunakan waktu server (Carbon::now()).
     */
    public function recordCheckIn(Employee $employee, array $data): EmployeeAttendanceEvent
    {
        $this->validateLocation((float) $data['latitude'], (float) $data['longitude']);

        $now = Carbon::now();

        return DB::transaction(function () use ($employee, $data, $now) {
            $resolved = $this->sessionService->resolveSessionForEvent($employee, $now, true);
            $session = EmployeeAttendanceSession::whereKey($resolved->id)->lockForUpdate()->firstOrFail();

            if (!$session->isOpen()) {
                throw new InvalidArgumentException('Sesi presensi sudah ditutup atau dibatalkan sehingga tidak dapat melakukan check-in.');
            }

            if ($session->validEvents()->where('event_type', EmployeeAttendanceEvent::TYPE_CHECK_IN)->exists()) {
                throw new InvalidArgumentException('Anda sudah melakukan presensi masuk (check-in) untuk sesi ini.');
            }

            $scheduledStartAt = $this->resolveScheduledStartAt($session);
            $openMinutes = $session->snapshot_check_in_open_minutes ?? 60;
            $openWindowAt = $scheduledStartAt->copy()->subMinutes($openMinutes);

            if ($now->lessThan($openWindowAt)) {
                throw new InvalidArgumentException("Jendela check-in belum dibuka. Check-in dibuka mulai {$openWindowAt->format('H:i')}.");
            }

            $event = EmployeeAttendanceEvent::create([
                'attendance_session_id' => $session->id,
                'event_type' => EmployeeAttendanceEvent::TYPE_CHECK_IN,
                'event_at' => $now,
                'event_source' => $data['event_source'] ?? EmployeeAttendanceEvent::SOURCE_WEB,
                'recorded_by' => $employee->user_id,
                'latitude' => $data['latitude'],
                'longitude' => $data['longitude'],
                'location_accuracy' => $data['location_accuracy'] ?? null,
                'device_identifier' => $data['device_identifier'] ?? null,
                'reason' => $data['reason'] ?? null,
                'is_valid' => true,
            ]);

            $lateTolerance = $session->snapshot_late_tolerance_minutes ?? 15;
            $allowedTime = $scheduledStartAt->copy()->addMinutes($lateTolerance);

            $oldStatus = $session->attendance_status;
            $newStatus = EmployeeAttendanceSession::STATUS_HADIR;
            $lateMinutes = 0;

            if ($now->greaterThan($allowedTime)) {
                $newStatus = EmployeeAttendanceSession::STATUS_TERLAMBAT;
                $lateMinutes = (int) $allowedTime->diffInMinutes($now);

                $approvedLateRequest = $this->findApprovedLateRequest($employee, $session, $now);
                if ($approvedLateRequest) {
                    $session->requests()->syncWithoutDetaching([$approvedLateRequest->id]);
                }

                EmployeeAttendanceViolation::create([
                    'attendance_session_id' => $session->id,
                    'violation_type' => EmployeeAttendanceViolation::TYPE_LATE,
                    'detected_at' => $now,
                    'start_at' => $allowedTime,
                    'end_at' => $now,
                    'duration_minutes' => $lateMinutes,
                    'description' => $approvedLateRequest
                        ? "Terlambat {$lateMinutes} menit melewati batas toleransi dengan izin datang terlambat (#{$approvedLateRequest->id})."
                        : "Terlambat {$lateMinutes} menit melewati batas toleransi jadwal.",
                    'review_status' => $approvedLateRequest
                        ? EmployeeAttendanceViolation::STATUS_EXCUSED
                        : EmployeeAttendanceViolation::STATUS_PENDING,
                    'reviewed_by' => $approvedLateRequest?->approved_by,
                    'reviewed_at' => $approvedLateRequest ? $now : null,
                    'resolution_note' => $approvedLateRequest ? 'Dimaafkan otomatis oleh izin datang terlambat yang disetujui.' : null,
                ]);
            }

            $session->update([
                'first_check_in_at' => $now,
                'late_minutes' => $lateMinutes,
                'attendance_status' => $newStatus,
            ]);

            EmployeeAttendanceStatusHistory::create([
                'attendance_session_id' => $session->id,
                'old_status' => $oldStatus,
                'new_status' => $newStatus,
                'change_source' => EmployeeAttendanceStatusHistory::SOURCE_EMPLOYEE_EVENT,
                'reason' => $newStatus === EmployeeAttendanceSession::STATUS_TERLAMBAT
                    ? "Check-in terlambat {$lateMinutes} menit melewati batas toleransi."
                    : 'Check-in tepat waktu.',
                'changed_by' => $employee->user_id,
                'changed_at' => $now,
            ]);

            return $event;
        });
    }

    /**
     * Record Temporary Check-Out
     */
    public function recordTemporaryCheckOut(Employee $employee, array $data): EmployeeAttendanceEvent
    {
        $this->validateLocation((float) $data['latitude'], (float) $data['longitude']);

        $now = Carbon::now();

        return DB::transaction(function () use ($employee, $data, $now) {
            $resolved = $this->sessionService->resolveSessionForEvent($employee, $now, false);
            $session = EmployeeAttendanceSession::whereKey($resolved->id)->lockForUpdate()->firstOrFail();

            if (!$session->isOpen()) {
                throw new InvalidArgumentException('Sesi presensi sudah ditutup atau dibatalkan.');
            }

            $hasValidCheckIn = $session->validEvents()
                ->where('event_type', EmployeeAttendanceEvent::TYPE_CHECK_IN)
                ->exists();

            $lastValidEvent = $session->validEvents()
                ->orderByDesc('event_at')
                ->orderByDesc('id')
                ->first();

            if (!$hasValidCheckIn || !$lastValidEvent || $lastValidEvent->event_type === EmployeeAttendanceEvent::TYPE_FINAL_CHECK_OUT) {
                throw new InvalidArgumentException('Anda belum melakukan check-in atau sudah melakukan final check-out.');
            }

            if ($lastValidEvent->event_type === EmployeeAttendanceEvent::TYPE_TEMPORARY_CHECK_OUT) {
                throw new InvalidArgumentException('Anda sudah berstatus keluar sementara.');
            }

            $approvedOutRequest = $session->requests()
                ->where('request_type', EmployeeAttendanceRequest::TYPE_KELUAR_SEMENTARA)
                ->where('request_status', EmployeeAttendanceRequest::STATUS_APPROVED)
                ->where('start_at', '<=', $now)
                ->where('end_at', '>=', $now)
                ->first();

            if (!$approvedOutRequest) {
                $approvedOutRequest = EmployeeAttendanceRequest::where('employee_id', $employee->id)
                    ->where('request_type', EmployeeAttendanceRequest::TYPE_KELUAR_SEMENTARA)
                    ->where('request_status', EmployeeAttendanceRequest::STATUS_APPROVED)
                    ->where('start_at', '<=', $now)
                    ->where('end_at', '>=', $now)
                    ->first();

                if ($approvedOutRequest) {
                    $session->requests()->syncWithoutDetaching([$approvedOutRequest->id]);
                }
            }

            if (!$approvedOutRequest) {
                EmployeeAttendanceViolation::create([
                    'attendance_session_id' => $session->id,
                    'violation_type' => EmployeeAttendanceViolation::TYPE_UNAUTHORIZED_TEMPORARY_OUT,
                    'detected_at' => $now,
                    'start_at' => $now,
                    'description' => 'Keluar sementara tanpa permohonan/izin resmi yang disetujui: ' . ($data['reason'] ?? '-'),
                    'review_status' => EmployeeAttendanceViolation::STATUS_PENDING,
                ]);
            }

            return EmployeeAttendanceEvent::create([
                'attendance_session_id' => $session->id,
                'attendance_request_id' => $approvedOutRequest?->id,
                'event_type' => EmployeeAttendanceEvent::TYPE_TEMPORARY_CHECK_OUT,
                'event_at' => $now,
                'event_source' => $data['event_source'] ?? EmployeeAttendanceEvent::SOURCE_WEB,
                'recorded_by' => $employee->user_id,
                'latitude' => $data['latitude'],
                'longitude' => $data['longitude'],
                'location_accuracy' => $data['location_accuracy'] ?? null,
                'device_identifier' => $data['device_identifier'] ?? null,
                'reason' => $data['reason'] ?? null,
                'is_valid' => true,
            ]);
        });
    }

    /**
     * Record Return Check-In
     */
    public function recordReturnCheckIn(Employee $employee, array $data): EmployeeAttendanceEvent
    {
        $this->validateLocation((float) $data['latitude'], (float) $data['longitude']);

        $now = Carbon::now();

        return DB::transaction(function () use ($employee, $data, $now) {
            $resolved = $this->sessionService->resolveSessionForEvent($employee, $now, false);
            $session = EmployeeAttendanceSession::whereKey($resolved->id)->lockForUpdate()->firstOrFail();

            if (!$session->isOpen()) {
                throw new InvalidArgumentException('Sesi presensi sudah ditutup atau dibatalkan.');
            }

            $lastValidEvent = $session->validEvents()
                ->orderByDesc('event_at')
                ->orderByDesc('id')
                ->first();

            if (!$lastValidEvent || $lastValidEvent->event_type !== EmployeeAttendanceEvent::TYPE_TEMPORARY_CHECK_OUT) {
                throw new InvalidArgumentException('Anda tidak sedang dalam status keluar sementara.');
            }

            $violation = $session->violations()
                ->where('violation_type', EmployeeAttendanceViolation::TYPE_UNAUTHORIZED_TEMPORARY_OUT)
                ->whereNull('end_at')
                ->latest('detected_at')
                ->first();

            if ($violation) {
                $duration = (int) $violation->start_at->diffInMinutes($now);
                $violation->update([
                    'end_at' => $now,
                    'duration_minutes' => $duration,
                ]);
            }

            return EmployeeAttendanceEvent::create([
                'attendance_session_id' => $session->id,
                'event_type' => EmployeeAttendanceEvent::TYPE_RETURN_CHECK_IN,
                'event_at' => $now,
                'event_source' => $data['event_source'] ?? EmployeeAttendanceEvent::SOURCE_WEB,
                'recorded_by' => $employee->user_id,
                'latitude' => $data['latitude'],
                'longitude' => $data['longitude'],
                'location_accuracy' => $data['location_accuracy'] ?? null,
                'device_identifier' => $data['device_identifier'] ?? null,
                'reason' => $data['reason'] ?? null,
                'is_valid' => true,
            ]);
        });
    }

    /**
     * Record Final Check-Out
     */
    public function recordFinalCheckOut(Employee $employee, array $data): EmployeeAttendanceEvent
    {
        $this->validateLocation((float) $data['latitude'], (float) $data['longitude']);

        $now = Carbon::now();

        return DB::transaction(function () use ($employee, $data, $now) {
            $resolved = $this->sessionService->resolveSessionForEvent($employee, $now, false);
            $session = EmployeeAttendanceSession::whereKey($resolved->id)->lockForUpdate()->firstOrFail();

            if (!$session->isOpen()) {
                throw new InvalidArgumentException('Sesi presensi sudah ditutup atau Anda sudah melakukan final check-out.');
            }

            $validEvents = $session->validEvents()->orderBy('event_at')->orderBy('id')->get();
            $checkInEvent = $validEvents->firstWhere('event_type', EmployeeAttendanceEvent::TYPE_CHECK_IN);

            if (!$checkInEvent) {
                throw new InvalidArgumentException('Anda belum melakukan presensi masuk (check-in).');
            }

            if ($validEvents->contains('event_type', EmployeeAttendanceEvent::TYPE_FINAL_CHECK_OUT)) {
                throw new InvalidArgumentException('Anda sudah melakukan final check-out untuk sesi ini.');
            }

            $lastValidEvent = $validEvents->last();
            if ($lastValidEvent && $lastValidEvent->event_type === EmployeeAttendanceEvent::TYPE_TEMPORARY_CHECK_OUT) {
                throw new InvalidArgumentException('Silakan lakukan presensi kembali (return check-in) terlebih dahulu sebelum pulang.');
            }

            $event = EmployeeAttendanceEvent::create([
                'attendance_session_id' => $session->id,
                'event_type' => EmployeeAttendanceEvent::TYPE_FINAL_CHECK_OUT,
                'event_at' => $now,
                'event_source' => $data['event_source'] ?? EmployeeAttendanceEvent::SOURCE_WEB,
                'recorded_by' => $employee->user_id,
                'latitude' => $data['latitude'],
                'longitude' => $data['longitude'],
                'location_accuracy' => $data['location_accuracy'] ?? null,
                'device_identifier' => $data['device_identifier'] ?? null,
                'reason' => $data['reason'] ?? null,
                'is_valid' => true,
            ]);

            $scheduledEndAt = $this->resolveScheduledEndAt($session);
            $earlyTolerance = $session->snapshot_early_leave_tolerance_minutes ?? 0;
            $earliestAllowedEnd = $scheduledEndAt->copy()->subMinutes($earlyTolerance);

            $earlyLeaveMinutes = 0;
            $oldStatus = $session->attendance_status;
            $newStatus = $oldStatus;

            if ($now->lessThan($earliestAllowedEnd)) {
                $earlyLeaveMinutes = (int) $now->diffInMinutes($earliestAllowedEnd);

                $approvedEarlyLeave = $session->requests()
                    ->whereIn('request_type', [EmployeeAttendanceRequest::TYPE_PULANG_AWAL, EmployeeAttendanceRequest::TYPE_IZIN])
                    ->where('request_status', EmployeeAttendanceRequest::STATUS_APPROVED)
                    ->first();

                if (!$approvedEarlyLeave) {
                    $approvedEarlyLeave = EmployeeAttendanceRequest::where('employee_id', $employee->id)
                        ->whereIn('request_type', [EmployeeAttendanceRequest::TYPE_PULANG_AWAL, EmployeeAttendanceRequest::TYPE_IZIN])
                        ->where('request_status', EmployeeAttendanceRequest::STATUS_APPROVED)
                        ->where('start_at', '<=', $now)
                        ->where('end_at', '>=', $now)
                        ->first();

                    if ($approvedEarlyLeave) {
                        $session->requests()->syncWithoutDetaching([$approvedEarlyLeave->id]);
                    }
                }

                if ($approvedEarlyLeave) {
                    $newStatus = EmployeeAttendanceSession::STATUS_IZIN_PULANG;
                } else {
                    $newStatus = EmployeeAttendanceSession::STATUS_PULANG_CEPAT;
                    EmployeeAttendanceViolation::create([
                        'attendance_session_id' => $session->id,
                        'violation_type' => EmployeeAttendanceViolation::TYPE_EARLY_LEAVE,
                        'detected_at' => $now,
                        'start_at' => $now,
                        'end_at' => $earliestAllowedEnd,
                        'duration_minutes' => $earlyLeaveMinutes,
                        'description' => "Pulang {$earlyLeaveMinutes} menit lebih awal sebelum batas waktu pulang ({$earliestAllowedEnd->format('H:i')}) tanpa izin resmi.",
                        'review_status' => EmployeeAttendanceViolation::STATUS_PENDING,
                    ]);
                }
            }

            $allValidEvents = $validEvents->push($event);
            $totalTempOutMinutes = self::calculateTemporaryOutMinutes($allValidEvents);
            $grossWorkMinutes = max(0, (int) $checkInEvent->event_at->diffInMinutes($now));
            $netWorkMinutes = max(0, $grossWorkMinutes - $totalTempOutMinutes);

            $session->update([
                'first_check_in_at' => $checkInEvent->event_at,
                'last_check_out_at' => $now,
                'early_leave_minutes' => $earlyLeaveMinutes,
                'total_temporary_out_minutes' => $totalTempOutMinutes,
                'total_work_minutes' => $netWorkMinutes,
                'session_state' => EmployeeAttendanceSession::STATE_CLOSED,
                'attendance_status' => $newStatus,
            ]);

            if ($newStatus !== $oldStatus) {
                EmployeeAttendanceStatusHistory::create([
                    'attendance_session_id' => $session->id,
                    'old_status' => $oldStatus,
                    'new_status' => $newStatus,
                    'change_source' => EmployeeAttendanceStatusHistory::SOURCE_EMPLOYEE_EVENT,
                    'reason' => $newStatus === EmployeeAttendanceSession::STATUS_IZIN_PULANG
                        ? 'Pulang lebih awal dengan izin resmi.'
                        : "Pulang cepat {$earlyLeaveMinutes} menit sebelum batas toleransi.",
                    'changed_by' => $employee->user_id,
                    'changed_at' => $now,
                ]);
            }

            return $event;
        });
    }

    /**
     * Hitung total menit keluar sementara dari pasangan event valid (temporary_check_out -> return_check_in).
     */
    public static function calculateTemporaryOutMinutes(Collection $orderedValidEvents): int
    {
        $totalMinutes = 0;
        $openOutAt = null;

        foreach ($orderedValidEvents as $event) {
            if (!$event->is_valid) {
                continue;
            }

            if ($event->event_type === EmployeeAttendanceEvent::TYPE_TEMPORARY_CHECK_OUT) {
                $openOutAt = $event->event_at;
            } elseif ($event->event_type === EmployeeAttendanceEvent::TYPE_RETURN_CHECK_IN && $openOutAt !== null) {
                $totalMinutes += max(0, (int) $openOutAt->diffInMinutes($event->event_at));
                $openOutAt = null;
            }
        }

        return $totalMinutes;
    }

    protected function resolveScheduledStartAt(EmployeeAttendanceSession $session): Carbon
    {
        if ($session->scheduled_start_at) {
            return $session->scheduled_start_at->copy();
        }

        return Carbon::parse($session->attendance_date->toDateString() . ' ' . $session->snapshot_start_time);
    }

    protected function resolveScheduledEndAt(EmployeeAttendanceSession $session): Carbon
    {
        if ($session->scheduled_end_at) {
            return $session->scheduled_end_at->copy();
        }

        $startAt = $this->resolveScheduledStartAt($session);
        $endAt = Carbon::parse($session->attendance_date->toDateString() . ' ' . $session->snapshot_end_time);

        if ($endAt->lessThan($startAt)) {
            $endAt->addDay();
        }

        return $endAt;
    }

    protected function findApprovedLateRequest(Employee $employee, EmployeeAttendanceSession $session, Carbon $now): ?EmployeeAttendanceRequest
    {
        return $session->requests()
            ->where('request_type', EmployeeAttendanceRequest::TYPE_DATANG_TERLAMBAT)
            ->where('request_status', EmployeeAttendanceRequest::STATUS_APPROVED)
            ->first()
            ?? EmployeeAttendanceRequest::where('employee_id', $employee->id)
                ->where('request_type', EmployeeAttendanceRequest::TYPE_DATANG_TERLAMBAT)
                ->where('request_status', EmployeeAttendanceRequest::STATUS_APPROVED)
                ->where('start_at', '<=', $now)
                ->where('end_at', '>=', $now)
                ->first();
    }
}

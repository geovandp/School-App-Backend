<?php

namespace App\Services\Attendance;

use App\Models\Employee;
use App\Models\EmployeeAttendanceRequest;
use App\Models\EmployeeAttendanceSession;
use App\Models\EmployeeAttendanceStatusHistory;
use App\Models\EmployeeAttendanceViolation;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AttendanceRequestService
{
    public function __construct(
        protected AttendanceSessionService $sessionService
    ) {}

    /**
     * Buat permohonan kehadiran baru dengan locking untuk mencegah race condition overlap.
     */
    public function createRequest(Employee $employee, array $data, ?UploadedFile $attachment = null): EmployeeAttendanceRequest
    {
        $start = Carbon::parse($data['start_at']);
        $end = Carbon::parse($data['end_at']);

        if ($end->lessThan($start)) {
            throw new InvalidArgumentException('Waktu selesai tidak boleh lebih awal dari waktu mulai.');
        }

        $attachmentPath = $attachment ? $attachment->store('attendance/requests', 'public') : null;

        return DB::transaction(function () use ($employee, $data, $start, $end, $attachmentPath) {
            $lockedEmployee = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();

            if (!$lockedEmployee->is_active) {
                throw new InvalidArgumentException('Pegawai nonaktif tidak dapat mengajukan permohonan presensi.');
            }

            $overlap = EmployeeAttendanceRequest::where('employee_id', $lockedEmployee->id)
                ->whereIn('request_status', [EmployeeAttendanceRequest::STATUS_PENDING, EmployeeAttendanceRequest::STATUS_APPROVED])
                ->where('start_at', '<=', $end)
                ->where('end_at', '>=', $start)
                ->exists();

            if ($overlap) {
                throw new InvalidArgumentException('Sudah ada permohonan kehadiran lain pada rentang waktu yang bertabrakan.');
            }

            return EmployeeAttendanceRequest::create([
                'employee_id' => $lockedEmployee->id,
                'request_type' => $data['request_type'],
                'start_at' => $start,
                'end_at' => $end,
                'reason' => $data['reason'],
                'attachment_path' => $attachmentPath,
                'request_status' => EmployeeAttendanceRequest::STATUS_PENDING,
                'request_at' => Carbon::now(),
            ]);
        });
    }

    /**
     * Batalkan permohonan kehadiran (hanya jika masih pending).
     */
    public function cancelRequest(EmployeeAttendanceRequest $request, Employee $employee): EmployeeAttendanceRequest
    {
        return DB::transaction(function () use ($request, $employee) {
            $lockedRequest = EmployeeAttendanceRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($lockedRequest->employee_id !== $employee->id) {
                throw new InvalidArgumentException('Anda tidak berhak membatalkan permohonan ini.');
            }

            if ($lockedRequest->request_status !== EmployeeAttendanceRequest::STATUS_PENDING) {
                throw new InvalidArgumentException('Hanya permohonan berstatus pending yang dapat dibatalkan.');
            }

            $lockedRequest->update([
                'request_status' => EmployeeAttendanceRequest::STATUS_CANCELLED,
                'cancelled_at' => Carbon::now(),
            ]);

            return $lockedRequest->fresh();
        });
    }

    /**
     * Setujui permohonan kehadiran oleh Admin/Atasan.
     */
    public function approveRequest(EmployeeAttendanceRequest $request, User $approver, ?string $note = null): EmployeeAttendanceRequest
    {
        return DB::transaction(function () use ($request, $approver, $note) {
            $lockedRequest = EmployeeAttendanceRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($lockedRequest->request_status !== EmployeeAttendanceRequest::STATUS_PENDING) {
                throw new InvalidArgumentException('Hanya permohonan berstatus pending yang dapat disetujui.');
            }

            $now = Carbon::now();

            $lockedRequest->update([
                'request_status' => EmployeeAttendanceRequest::STATUS_APPROVED,
                'approved_by' => $approver->id,
                'approved_at' => $now,
                'approval_note' => $note,
            ]);

            $fullDayStatusMap = [
                EmployeeAttendanceRequest::TYPE_IZIN => EmployeeAttendanceSession::STATUS_IZIN,
                EmployeeAttendanceRequest::TYPE_SAKIT => EmployeeAttendanceSession::STATUS_SAKIT,
                EmployeeAttendanceRequest::TYPE_CUTI => EmployeeAttendanceSession::STATUS_CUTI,
                EmployeeAttendanceRequest::TYPE_DINAS_LUAR => EmployeeAttendanceSession::STATUS_DINAS_LUAR,
            ];

            $period = CarbonPeriod::create(
                $lockedRequest->start_at->toDateString(),
                $lockedRequest->end_at->toDateString()
            );
            $employee = $lockedRequest->employee;

            foreach ($period as $date) {
                try {
                    $session = $this->sessionService->getOrCreateSessionForDate($employee, $date);
                } catch (InvalidArgumentException) {
                    // Hari libur / non-hari kerja tidak dibuatkan atau dihubungkan sesi
                    continue;
                }

                $session = EmployeeAttendanceSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
                $session->requests()->syncWithoutDetaching([$lockedRequest->id]);

                if (isset($fullDayStatusMap[$lockedRequest->request_type])) {
                    $hasValidCheckIn = $session->validEvents()
                        ->where('event_type', 'check_in')
                        ->exists();

                    if (!$hasValidCheckIn) {
                        $newStatus = $fullDayStatusMap[$lockedRequest->request_type];
                        $oldStatus = $session->attendance_status;

                        $session->update([
                            'attendance_status' => $newStatus,
                            'session_state' => EmployeeAttendanceSession::STATE_CLOSED,
                        ]);

                        if ($newStatus !== $oldStatus) {
                            EmployeeAttendanceStatusHistory::create([
                                'attendance_session_id' => $session->id,
                                'old_status' => $oldStatus,
                                'new_status' => $newStatus,
                                'change_source' => EmployeeAttendanceStatusHistory::SOURCE_REQUEST_APPROVAL,
                                'reason' => "Permohonan {$lockedRequest->request_type} (#{$lockedRequest->id}) disetujui oleh {$approver->email}.",
                                'changed_by' => $approver->id,
                                'changed_at' => $now,
                            ]);
                        }
                    }
                } elseif ($lockedRequest->request_type === EmployeeAttendanceRequest::TYPE_DATANG_TERLAMBAT) {
                    $session->violations()
                        ->where('violation_type', EmployeeAttendanceViolation::TYPE_LATE)
                        ->where('review_status', EmployeeAttendanceViolation::STATUS_PENDING)
                        ->update([
                            'review_status' => EmployeeAttendanceViolation::STATUS_EXCUSED,
                            'reviewed_by' => $approver->id,
                            'reviewed_at' => $now,
                            'resolution_note' => "Izin datang terlambat disetujui (Request #{$lockedRequest->id}).",
                        ]);
                }
            }

            return $lockedRequest->fresh(['employee', 'approver', 'sessions']);
        });
    }

    /**
     * Tolak permohonan kehadiran.
     */
    public function rejectRequest(EmployeeAttendanceRequest $request, User $approver, string $note): EmployeeAttendanceRequest
    {
        return DB::transaction(function () use ($request, $approver, $note) {
            $lockedRequest = EmployeeAttendanceRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($lockedRequest->request_status !== EmployeeAttendanceRequest::STATUS_PENDING) {
                throw new InvalidArgumentException('Hanya permohonan berstatus pending yang dapat ditolak.');
            }

            $lockedRequest->update([
                'request_status' => EmployeeAttendanceRequest::STATUS_REJECTED,
                'approved_by' => $approver->id,
                'approved_at' => Carbon::now(),
                'approval_note' => $note,
            ]);

            return $lockedRequest->fresh(['employee', 'approver']);
        });
    }
}

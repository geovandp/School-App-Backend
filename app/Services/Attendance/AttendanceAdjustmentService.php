<?php

namespace App\Services\Attendance;

use App\Models\Employee;
use App\Models\EmployeeAttendanceAdjustment;
use App\Models\EmployeeAttendanceEvent;
use App\Models\EmployeeAttendanceRequest;
use App\Models\EmployeeAttendanceSession;
use App\Models\EmployeeAttendanceStatusHistory;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AttendanceAdjustmentService
{
    public const VALID_STATUS_CODES = [
        EmployeeAttendanceSession::STATUS_HADIR,
        EmployeeAttendanceSession::STATUS_TERLAMBAT,
        EmployeeAttendanceSession::STATUS_ALPHA,
        EmployeeAttendanceSession::STATUS_TAP,
        EmployeeAttendanceSession::STATUS_TAPT,
        EmployeeAttendanceSession::STATUS_IZIN_PULANG,
        EmployeeAttendanceSession::STATUS_PULANG_CEPAT,
        EmployeeAttendanceSession::STATUS_IZIN,
        EmployeeAttendanceSession::STATUS_SAKIT,
        EmployeeAttendanceSession::STATUS_DINAS_LUAR,
        EmployeeAttendanceSession::STATUS_CUTI,
    ];

    /**
     * Buat permohonan koreksi/adjustment presensi.
     */
    public function createAdjustment(Employee $employee, array $data, ?UploadedFile $evidence = null): EmployeeAttendanceAdjustment
    {
        $session = EmployeeAttendanceSession::findOrFail($data['attendance_session_id']);
        if ($session->employee_id !== $employee->id) {
            throw new InvalidArgumentException('Anda tidak berhak mengajukan koreksi untuk sesi ini.');
        }

        $type = $data['adjustment_type'];

        if (in_array($type, [
            EmployeeAttendanceAdjustment::TYPE_CORRECT_EVENT,
            EmployeeAttendanceAdjustment::TYPE_CANCEL_INVALID_EVENT,
        ], true)) {
            if (empty($data['original_event_id'])) {
                throw new InvalidArgumentException('Event asal (original_event_id) wajib dipilih untuk tipe koreksi ini.');
            }

            $originalEvent = EmployeeAttendanceEvent::where('id', $data['original_event_id'])
                ->where('attendance_session_id', $session->id)
                ->first();

            if (!$originalEvent) {
                throw new InvalidArgumentException('Event asal tidak ditemukan pada sesi presensi ini.');
            }

            if (!$originalEvent->is_valid) {
                throw new InvalidArgumentException('Event asal sudah berstatus invalid dan tidak dapat dikoreksi atau dibatalkan lagi.');
            }
        }

        if (in_array($type, [
            EmployeeAttendanceAdjustment::TYPE_ADD_MISSING_EVENT,
            EmployeeAttendanceAdjustment::TYPE_CORRECT_EVENT,
        ], true)) {
            if (empty($data['corrected_event_type']) || empty($data['corrected_event_at'])) {
                throw new InvalidArgumentException('Tipe dan waktu event koreksi wajib diisi.');
            }
        }

        if ($type === EmployeeAttendanceAdjustment::TYPE_STATUS_OVERRIDE) {
            $targetStatus = $data['target_attendance_status'] ?? null;
            if (empty($targetStatus) || !in_array($targetStatus, self::VALID_STATUS_CODES, true)) {
                throw new InvalidArgumentException('Status kehadiran target tidak valid untuk status_override.');
            }
        }

        $evidencePath = $evidence ? $evidence->store('attendance/adjustments', 'public') : null;

        return EmployeeAttendanceAdjustment::create([
            'attendance_session_id' => $session->id,
            'original_event_id' => $data['original_event_id'] ?? null,
            'adjustment_type' => $type,
            'corrected_event_type' => $data['corrected_event_type'] ?? null,
            'corrected_event_at' => isset($data['corrected_event_at']) ? Carbon::parse($data['corrected_event_at']) : null,
            'target_attendance_status' => $data['target_attendance_status'] ?? null,
            'reason' => $data['reason'],
            'evidence_path' => $evidencePath,
            'requested_by' => $employee->user_id,
            'approval_status' => EmployeeAttendanceAdjustment::STATUS_PENDING,
        ]);
    }

    /**
     * Setujui permohonan koreksi presensi secara atomik & audit-safe.
     */
    public function approveAdjustment(EmployeeAttendanceAdjustment $adjustment, User $approver, ?string $note = null): EmployeeAttendanceAdjustment
    {
        return DB::transaction(function () use ($adjustment, $approver, $note) {
            $lockedAdj = EmployeeAttendanceAdjustment::whereKey($adjustment->id)->lockForUpdate()->firstOrFail();

            if ($lockedAdj->approval_status !== EmployeeAttendanceAdjustment::STATUS_PENDING) {
                throw new InvalidArgumentException('Hanya pengajuan berstatus pending yang dapat disetujui.');
            }

            $now = Carbon::now();
            $session = EmployeeAttendanceSession::whereKey($lockedAdj->attendance_session_id)->lockForUpdate()->firstOrFail();
            $oldStatus = $session->attendance_status;
            $createdEvent = null;

            if (in_array($lockedAdj->adjustment_type, [
                EmployeeAttendanceAdjustment::TYPE_CORRECT_EVENT,
                EmployeeAttendanceAdjustment::TYPE_CANCEL_INVALID_EVENT,
            ], true)) {
                $originalEvent = EmployeeAttendanceEvent::whereKey($lockedAdj->original_event_id)
                    ->where('attendance_session_id', $session->id)
                    ->lockForUpdate()
                    ->first();

                if (!$originalEvent || !$originalEvent->is_valid) {
                    throw new InvalidArgumentException('Event asal sudah berstatus invalid atau tidak valid untuk sesi ini.');
                }

                $originalEvent->update([
                    'is_valid' => false,
                    'invalidated_at' => $now,
                    'invalidated_by' => $approver->id,
                ]);
            }

            if (in_array($lockedAdj->adjustment_type, [
                EmployeeAttendanceAdjustment::TYPE_ADD_MISSING_EVENT,
                EmployeeAttendanceAdjustment::TYPE_CORRECT_EVENT,
            ], true)) {
                $createdEvent = EmployeeAttendanceEvent::create([
                    'attendance_session_id' => $session->id,
                    'event_type' => $lockedAdj->corrected_event_type,
                    'event_at' => $lockedAdj->corrected_event_at ?: $now,
                    'event_source' => EmployeeAttendanceEvent::SOURCE_MANUAL_ADJUSTMENT,
                    'recorded_by' => $approver->id,
                    'reason' => "Koreksi presensi disetujui: {$lockedAdj->reason}",
                    'is_valid' => true,
                ]);
            }

            if ($lockedAdj->adjustment_type === EmployeeAttendanceAdjustment::TYPE_STATUS_OVERRIDE) {
                $newStatus = $lockedAdj->target_attendance_status;
                if (empty($newStatus) || !in_array($newStatus, self::VALID_STATUS_CODES, true)) {
                    throw new InvalidArgumentException('Status kehadiran target tidak valid untuk status_override.');
                }

                $session->update([
                    'attendance_status' => $newStatus,
                    'session_state' => EmployeeAttendanceSession::STATE_CLOSED,
                ]);
            } else {
                $this->recalculateSessionFromValidEvents($session);
                $newStatus = $session->attendance_status;
            }

            $lockedAdj->update([
                'created_event_id' => $createdEvent?->id,
                'approved_by' => $approver->id,
                'approval_status' => EmployeeAttendanceAdjustment::STATUS_APPROVED,
                'approved_at' => $now,
                'approval_note' => $note,
            ]);

            if ($newStatus !== $oldStatus) {
                EmployeeAttendanceStatusHistory::create([
                    'attendance_session_id' => $session->id,
                    'old_status' => $oldStatus,
                    'new_status' => $newStatus,
                    'change_source' => EmployeeAttendanceStatusHistory::SOURCE_ADJUSTMENT,
                    'reason' => "Status disesuaikan via koreksi presensi (Adjustment #{$lockedAdj->id}).",
                    'changed_by' => $approver->id,
                    'changed_at' => $now,
                ]);
            }

            return $lockedAdj->fresh(['session', 'originalEvent', 'createdEvent', 'approver']);
        });
    }

    /**
     * Tolak permohonan koreksi presensi tanpa mengubah data event/sesi.
     */
    public function rejectAdjustment(EmployeeAttendanceAdjustment $adjustment, User $approver, ?string $note = null): EmployeeAttendanceAdjustment
    {
        return DB::transaction(function () use ($adjustment, $approver, $note) {
            $lockedAdj = EmployeeAttendanceAdjustment::whereKey($adjustment->id)->lockForUpdate()->firstOrFail();

            if ($lockedAdj->approval_status !== EmployeeAttendanceAdjustment::STATUS_PENDING) {
                throw new InvalidArgumentException('Hanya pengajuan berstatus pending yang dapat ditolak.');
            }

            $lockedAdj->update([
                'approved_by' => $approver->id,
                'approval_status' => EmployeeAttendanceAdjustment::STATUS_REJECTED,
                'approved_at' => Carbon::now(),
                'approval_note' => $note,
            ]);

            return $lockedAdj->fresh(['session', 'originalEvent', 'approver']);
        });
    }

    /**
     * Hitung ulang metrik dan status sesi murni dari event valid (is_valid = true) dan snapshot sesi.
     */
    protected function recalculateSessionFromValidEvents(EmployeeAttendanceSession $session): void
    {
        $validEvents = $session->validEvents()->orderBy('event_at')->orderBy('id')->get();
        $checkInEvent = $validEvents->firstWhere('event_type', EmployeeAttendanceEvent::TYPE_CHECK_IN);
        $finalOutEvent = $validEvents->where('event_type', EmployeeAttendanceEvent::TYPE_FINAL_CHECK_OUT)->last();

        $firstCheckInAt = $checkInEvent?->event_at;
        $lastCheckOutAt = $finalOutEvent?->event_at;

        $lateMinutes = 0;
        $earlyLeaveMinutes = 0;
        $totalTempOutMinutes = AttendanceEventService::calculateTemporaryOutMinutes($validEvents);
        $totalWorkMinutes = 0;

        $scheduledStartAt = $session->scheduled_start_at
            ?? ($session->snapshot_start_time
                ? Carbon::parse($session->attendance_date->toDateString() . ' ' . $session->snapshot_start_time)
                : null);

        $scheduledEndAt = $session->scheduled_end_at;
        if (!$scheduledEndAt && $session->snapshot_end_time) {
            $scheduledEndAt = Carbon::parse($session->attendance_date->toDateString() . ' ' . $session->snapshot_end_time);
            if ($scheduledStartAt && $scheduledEndAt->lessThan($scheduledStartAt)) {
                $scheduledEndAt->addDay();
            }
        }

        if ($firstCheckInAt && $scheduledStartAt) {
            $lateTolerance = $session->snapshot_late_tolerance_minutes ?? 15;
            $allowedAt = $scheduledStartAt->copy()->addMinutes($lateTolerance);
            if ($firstCheckInAt->greaterThan($allowedAt)) {
                $lateMinutes = (int) $allowedAt->diffInMinutes($firstCheckInAt);
            }
        }

        if ($lastCheckOutAt && $scheduledEndAt) {
            $earlyTolerance = $session->snapshot_early_leave_tolerance_minutes ?? 0;
            $earliestAllowedEnd = $scheduledEndAt->copy()->subMinutes($earlyTolerance);
            if ($lastCheckOutAt->lessThan($earliestAllowedEnd)) {
                $earlyLeaveMinutes = (int) $lastCheckOutAt->diffInMinutes($earliestAllowedEnd);
            }
        }

        if ($firstCheckInAt && $lastCheckOutAt) {
            $grossMinutes = max(0, (int) $firstCheckInAt->diffInMinutes($lastCheckOutAt));
            $totalWorkMinutes = max(0, $grossMinutes - $totalTempOutMinutes);
        }

        $newStatus = $this->determineStatusAfterRecalculation(
            $session,
            $firstCheckInAt !== null,
            $lastCheckOutAt !== null,
            $lateMinutes,
            $earlyLeaveMinutes
        );

        $sessionState = ($lastCheckOutAt !== null || $session->isFinalized() || in_array($newStatus, [
            EmployeeAttendanceSession::STATUS_IZIN,
            EmployeeAttendanceSession::STATUS_SAKIT,
            EmployeeAttendanceSession::STATUS_CUTI,
            EmployeeAttendanceSession::STATUS_DINAS_LUAR,
        ], true))
            ? EmployeeAttendanceSession::STATE_CLOSED
            : EmployeeAttendanceSession::STATE_OPEN;

        $session->update([
            'first_check_in_at' => $firstCheckInAt,
            'last_check_out_at' => $lastCheckOutAt,
            'late_minutes' => $lateMinutes,
            'early_leave_minutes' => $earlyLeaveMinutes,
            'total_temporary_out_minutes' => $totalTempOutMinutes,
            'total_work_minutes' => $totalWorkMinutes,
            'attendance_status' => $newStatus,
            'session_state' => $sessionState,
        ]);
    }

    protected function determineStatusAfterRecalculation(
        EmployeeAttendanceSession $session,
        bool $hasCheckIn,
        bool $hasCheckOut,
        int $lateMinutes,
        int $earlyLeaveMinutes
    ): string {
        $fullDayMap = [
            EmployeeAttendanceRequest::TYPE_IZIN => EmployeeAttendanceSession::STATUS_IZIN,
            EmployeeAttendanceRequest::TYPE_SAKIT => EmployeeAttendanceSession::STATUS_SAKIT,
            EmployeeAttendanceRequest::TYPE_CUTI => EmployeeAttendanceSession::STATUS_CUTI,
            EmployeeAttendanceRequest::TYPE_DINAS_LUAR => EmployeeAttendanceSession::STATUS_DINAS_LUAR,
        ];

        if (!$hasCheckIn) {
            $approvedFullDay = $session->requests()
                ->where('request_status', EmployeeAttendanceRequest::STATUS_APPROVED)
                ->whereIn('request_type', array_keys($fullDayMap))
                ->first();

            return $approvedFullDay
                ? $fullDayMap[$approvedFullDay->request_type]
                : EmployeeAttendanceSession::STATUS_ALPHA;
        }

        if (!$hasCheckOut) {
            if ($session->isFinalized()) {
                return $lateMinutes > 0
                    ? EmployeeAttendanceSession::STATUS_TAPT
                    : EmployeeAttendanceSession::STATUS_TAP;
            }

            return $lateMinutes > 0
                ? EmployeeAttendanceSession::STATUS_TERLAMBAT
                : EmployeeAttendanceSession::STATUS_HADIR;
        }

        if ($earlyLeaveMinutes > 0) {
            $hasEarlyPermit = $session->requests()
                ->where('request_status', EmployeeAttendanceRequest::STATUS_APPROVED)
                ->whereIn('request_type', [EmployeeAttendanceRequest::TYPE_PULANG_AWAL, EmployeeAttendanceRequest::TYPE_IZIN])
                ->exists();

            return $hasEarlyPermit
                ? EmployeeAttendanceSession::STATUS_IZIN_PULANG
                : EmployeeAttendanceSession::STATUS_PULANG_CEPAT;
        }

        return $lateMinutes > 0
            ? EmployeeAttendanceSession::STATUS_TERLAMBAT
            : EmployeeAttendanceSession::STATUS_HADIR;
    }
}

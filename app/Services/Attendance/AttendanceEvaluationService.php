<?php

namespace App\Services\Attendance;

use App\Models\EmployeeAttendanceAdjustment;
use App\Models\EmployeeAttendanceEvent;
use App\Models\EmployeeAttendanceRequest;
use App\Models\EmployeeAttendanceSession;
use App\Models\EmployeeAttendanceStatusHistory;
use App\Models\EmployeeAttendanceViolation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class AttendanceEvaluationService
{
    /**
     * Evaluasi dan finalisasi seluruh sesi presensi yang belum difinalisasi pada tanggal tertentu.
     */
    public function finalizeDateAttendance(?string $date = null, ?User $actor = null, bool $respectEvaluationWindow = true): array
    {
        $targetDate = $date ? Carbon::parse($date)->toDateString() : Carbon::today()->toDateString();

        $sessionIds = EmployeeAttendanceSession::whereDate('attendance_date', $targetDate)
            ->whereNull('finalized_at')
            ->orderBy('id')
            ->pluck('id');

        return $this->evaluateSessionIds($sessionIds->all(), $actor, $respectEvaluationWindow);
    }

    /**
     * Evaluasi kumpulan ID sesi secara idempoten (digunakan juga oleh catch-up scheduler).
     *
     * @param  array<int>  $sessionIds
     */
    public function evaluateSessionIds(array $sessionIds, ?User $actor = null, bool $respectEvaluationWindow = true): array
    {
        $now = Carbon::now();

        $recap = [
            'total_evaluated' => 0,
            'skipped_not_due' => 0,
            'overridden' => 0,
            'excused' => 0,
            'alpha' => 0,
            'tap' => 0,
            'tapt' => 0,
            'present' => 0,
        ];

        $fullDayStatusMap = [
            EmployeeAttendanceRequest::TYPE_IZIN => EmployeeAttendanceSession::STATUS_IZIN,
            EmployeeAttendanceRequest::TYPE_SAKIT => EmployeeAttendanceSession::STATUS_SAKIT,
            EmployeeAttendanceRequest::TYPE_CUTI => EmployeeAttendanceSession::STATUS_CUTI,
            EmployeeAttendanceRequest::TYPE_DINAS_LUAR => EmployeeAttendanceSession::STATUS_DINAS_LUAR,
        ];

        foreach ($sessionIds as $sessionId) {
            DB::transaction(function () use ($sessionId, $now, $actor, $respectEvaluationWindow, $fullDayStatusMap, &$recap) {
                $session = EmployeeAttendanceSession::whereKey($sessionId)->lockForUpdate()->first();
                if (!$session || $session->isFinalized()) {
                    return;
                }

                if ($respectEvaluationWindow && !$this->hasReachedEvaluationCutoff($session, $now)) {
                    $recap['skipped_not_due']++;
                    return;
                }

                // Hormati status_override yang sudah disetujui
                $hasStatusOverride = $session->adjustments()
                    ->where('adjustment_type', EmployeeAttendanceAdjustment::TYPE_STATUS_OVERRIDE)
                    ->where('approval_status', EmployeeAttendanceAdjustment::STATUS_APPROVED)
                    ->exists();

                if ($hasStatusOverride) {
                    $session->update([
                        'session_state' => EmployeeAttendanceSession::STATE_CLOSED,
                        'finalized_at' => $now,
                        'finalized_by' => $actor?->id,
                    ]);
                    $recap['overridden']++;
                    $recap['total_evaluated']++;
                    return;
                }

                $validEvents = $session->validEvents()->orderBy('event_at')->orderBy('id')->get();
                $validCheckIn = $validEvents->firstWhere('event_type', EmployeeAttendanceEvent::TYPE_CHECK_IN);
                $validCheckOut = $validEvents->where('event_type', EmployeeAttendanceEvent::TYPE_FINAL_CHECK_OUT)->last();

                $approvedFullDayRequest = $session->requests()
                    ->where('request_status', EmployeeAttendanceRequest::STATUS_APPROVED)
                    ->whereIn('request_type', array_keys($fullDayStatusMap))
                    ->first();

                if (!$approvedFullDayRequest) {
                    $approvedFullDayRequest = EmployeeAttendanceRequest::where('employee_id', $session->employee_id)
                        ->where('request_status', EmployeeAttendanceRequest::STATUS_APPROVED)
                        ->whereIn('request_type', array_keys($fullDayStatusMap))
                        ->whereDate('start_at', '<=', $session->attendance_date->toDateString())
                        ->whereDate('end_at', '>=', $session->attendance_date->toDateString())
                        ->first();

                    if ($approvedFullDayRequest) {
                        $session->requests()->syncWithoutDetaching([$approvedFullDayRequest->id]);
                    }
                }

                $oldStatus = $session->attendance_status;
                $newStatus = $oldStatus;

                if (!$validCheckIn) {
                    if ($approvedFullDayRequest) {
                        $newStatus = $fullDayStatusMap[$approvedFullDayRequest->request_type];
                        $recap['excused']++;
                    } else {
                        $newStatus = EmployeeAttendanceSession::STATUS_ALPHA;
                        $recap['alpha']++;

                        EmployeeAttendanceViolation::firstOrCreate([
                            'attendance_session_id' => $session->id,
                            'violation_type' => EmployeeAttendanceViolation::TYPE_UNAUTHORIZED_ABSENCE,
                        ], [
                            'detected_at' => $now,
                            'description' => 'Tidak hadir dan tidak melakukan presensi masuk tanpa keterangan sah.',
                            'review_status' => EmployeeAttendanceViolation::STATUS_PENDING,
                        ]);
                    }
                } elseif (!$validCheckOut) {
                    $lateMinutes = $this->calculateLateMinutesFromSnapshot($session, $validCheckIn->event_at);

                    if ($lateMinutes > 0) {
                        $newStatus = EmployeeAttendanceSession::STATUS_TAPT;
                        $recap['tapt']++;
                    } else {
                        $newStatus = EmployeeAttendanceSession::STATUS_TAP;
                        $recap['tap']++;
                    }

                    EmployeeAttendanceViolation::firstOrCreate([
                        'attendance_session_id' => $session->id,
                        'violation_type' => EmployeeAttendanceViolation::TYPE_MISSING_CHECK_OUT,
                    ], [
                        'detected_at' => $now,
                        'description' => 'Melakukan presensi masuk namun tidak melakukan presensi pulang.',
                        'review_status' => EmployeeAttendanceViolation::STATUS_PENDING,
                    ]);
                } else {
                    $lateMinutes = $this->calculateLateMinutesFromSnapshot($session, $validCheckIn->event_at);
                    $earlyLeaveMinutes = $this->calculateEarlyLeaveMinutesFromSnapshot($session, $validCheckOut->event_at);

                    if ($earlyLeaveMinutes > 0) {
                        $hasEarlyPermit = $session->requests()
                            ->where('request_status', EmployeeAttendanceRequest::STATUS_APPROVED)
                            ->whereIn('request_type', [EmployeeAttendanceRequest::TYPE_PULANG_AWAL, EmployeeAttendanceRequest::TYPE_IZIN])
                            ->exists();
                        $newStatus = $hasEarlyPermit
                            ? EmployeeAttendanceSession::STATUS_IZIN_PULANG
                            : EmployeeAttendanceSession::STATUS_PULANG_CEPAT;
                    } else {
                        $newStatus = $lateMinutes > 0
                            ? EmployeeAttendanceSession::STATUS_TERLAMBAT
                            : EmployeeAttendanceSession::STATUS_HADIR;
                    }

                    $recap['present']++;
                }

                $session->update([
                    'session_state' => EmployeeAttendanceSession::STATE_CLOSED,
                    'attendance_status' => $newStatus,
                    'finalized_at' => $now,
                    'finalized_by' => $actor?->id,
                ]);

                if ($newStatus !== $oldStatus) {
                    EmployeeAttendanceStatusHistory::create([
                        'attendance_session_id' => $session->id,
                        'old_status' => $oldStatus,
                        'new_status' => $newStatus,
                        'change_source' => $actor
                            ? EmployeeAttendanceStatusHistory::SOURCE_ADMIN_MANUAL
                            : EmployeeAttendanceStatusHistory::SOURCE_SCHEDULER,
                        'reason' => "Finalisasi evaluasi kehadiran hari kerja ({$newStatus}).",
                        'changed_by' => $actor?->id,
                        'changed_at' => $now,
                    ]);
                }

                $recap['total_evaluated']++;
            });
        }

        return $recap;
    }

    public function hasReachedEvaluationCutoff(EmployeeAttendanceSession $session, Carbon $now): bool
    {
        $scheduledEndAt = $this->resolveScheduledEndAt($session);
        if (!$scheduledEndAt) {
            return true;
        }

        $evaluationAfterMinutes = $session->snapshot_evaluation_after_minutes ?? 120;
        $cutoffAt = $scheduledEndAt->copy()->addMinutes($evaluationAfterMinutes);

        return $now->greaterThanOrEqualTo($cutoffAt);
    }

    protected function resolveScheduledStartAt(EmployeeAttendanceSession $session): ?Carbon
    {
        if ($session->scheduled_start_at) {
            return $session->scheduled_start_at->copy();
        }

        if (!$session->snapshot_start_time) {
            return null;
        }

        return Carbon::parse($session->attendance_date->toDateString() . ' ' . $session->snapshot_start_time);
    }

    protected function resolveScheduledEndAt(EmployeeAttendanceSession $session): ?Carbon
    {
        if ($session->scheduled_end_at) {
            return $session->scheduled_end_at->copy();
        }

        if (!$session->snapshot_end_time) {
            return null;
        }

        $startAt = $this->resolveScheduledStartAt($session);
        $endAt = Carbon::parse($session->attendance_date->toDateString() . ' ' . $session->snapshot_end_time);

        if ($startAt && $endAt->lessThan($startAt)) {
            $endAt->addDay();
        }

        return $endAt;
    }

    protected function calculateLateMinutesFromSnapshot(EmployeeAttendanceSession $session, Carbon $checkInAt): int
    {
        $startAt = $this->resolveScheduledStartAt($session);
        if (!$startAt) {
            return $session->late_minutes;
        }

        $tolerance = $session->snapshot_late_tolerance_minutes ?? 15;
        $allowedAt = $startAt->copy()->addMinutes($tolerance);

        return $checkInAt->greaterThan($allowedAt)
            ? (int) $allowedAt->diffInMinutes($checkInAt)
            : 0;
    }

    protected function calculateEarlyLeaveMinutesFromSnapshot(EmployeeAttendanceSession $session, Carbon $checkOutAt): int
    {
        $endAt = $this->resolveScheduledEndAt($session);
        if (!$endAt) {
            return $session->early_leave_minutes;
        }

        $tolerance = $session->snapshot_early_leave_tolerance_minutes ?? 0;
        $earliestAllowedEnd = $endAt->copy()->subMinutes($tolerance);

        return $checkOutAt->lessThan($earliestAllowedEnd)
            ? (int) $checkOutAt->diffInMinutes($earliestAllowedEnd)
            : 0;
    }
}

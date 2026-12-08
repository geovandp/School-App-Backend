<?php

namespace App\Services\Attendance;

use App\Models\Employee;
use App\Models\EmployeeWorkSchedule;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class WorkScheduleAssignmentService
{
    /**
     * Tetapkan jadwal kerja ke satu atau beberapa pegawai tanpa mengizinkan periode overlap.
     *
     * @param  array<int>  $employeeIds
     * @return array<int, EmployeeWorkSchedule>
     */
    public function assignToEmployees(
        array $employeeIds,
        int $workScheduleId,
        string $effectiveFrom,
        ?string $effectiveUntil = null,
        ?User $actor = null,
        ?string $notes = null
    ): array {
        $schedule = WorkSchedule::whereKey($workScheduleId)->firstOrFail();
        if (!$schedule->is_active) {
            throw new InvalidArgumentException('Jadwal kerja tidak aktif dan tidak dapat ditugaskan.');
        }

        $fromDate = Carbon::parse($effectiveFrom)->toDateString();
        $untilDate = !empty($effectiveUntil) ? Carbon::parse($effectiveUntil)->toDateString() : null;

        if (!is_null($untilDate) && $untilDate < $fromDate) {
            throw new InvalidArgumentException('Tanggal berakhir jadwal (effective_until) tidak boleh lebih awal dari tanggal mulai (effective_from).');
        }

        $uniqueEmployeeIds = array_values(array_unique(array_map('intval', $employeeIds)));
        sort($uniqueEmployeeIds);

        return DB::transaction(function () use ($uniqueEmployeeIds, $schedule, $fromDate, $untilDate, $actor, $notes) {
            $created = [];

            foreach ($uniqueEmployeeIds as $employeeId) {
                $employee = Employee::whereKey($employeeId)->lockForUpdate()->firstOrFail();

                if ($employee->isTerminated()) {
                    throw new InvalidArgumentException("Pegawai #{$employee->id} berstatus terminated dan tidak dapat diberi jadwal kerja.");
                }

                $hasOverlap = EmployeeWorkSchedule::where('employee_id', $employee->id)
                    ->when(!is_null($untilDate), function ($q) use ($untilDate) {
                        $q->where('effective_from', '<=', $untilDate);
                    })
                    ->where(function ($q) use ($fromDate) {
                        $q->whereNull('effective_until')
                            ->orWhere('effective_until', '>=', $fromDate);
                    })
                    ->exists();

                if ($hasOverlap) {
                    throw new InvalidArgumentException("Pegawai #{$employee->id} sudah memiliki jadwal kerja pada rentang periode yang bertabrakan.");
                }

                $created[] = EmployeeWorkSchedule::create([
                    'employee_id' => $employee->id,
                    'work_schedule_id' => $schedule->id,
                    'effective_from' => $fromDate,
                    'effective_until' => $untilDate,
                    'assigned_by' => $actor?->id,
                    'notes' => $notes,
                ]);
            }

            return $created;
        });
    }
}

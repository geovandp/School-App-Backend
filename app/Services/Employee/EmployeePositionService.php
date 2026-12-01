<?php

namespace App\Services\Employee;

use App\Models\Employee;
use App\Models\EmployeePosition;
use App\Models\Position;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class EmployeePositionService
{
    public function list(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = EmployeePosition::query()
            ->with(['employee.profile', 'position', 'assigner'])
            ->orderByDesc('effective_from')
            ->orderByDesc('id');

        if (!empty($filters['employee_id'])) {
            $query->where('employee_id', $filters['employee_id']);
        }

        if (!empty($filters['position_id'])) {
            $query->where('position_id', $filters['position_id']);
        }

        if (!empty($filters['status']) && $filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['active_on'])) {
            $query->effectiveOn($filters['active_on']);
        }

        return $query->paginate($perPage);
    }

    public function assignPosition(Employee $employee, array $data, ?User $actor = null): EmployeePosition
    {
        return DB::transaction(function () use ($employee, $data, $actor) {
            $lockedEmployee = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();

            return $this->assignLockedPosition($lockedEmployee, $data, $actor);
        });
    }

    public function endPosition(EmployeePosition $assignment, string $effectiveUntil, ?string $notes = null): EmployeePosition
    {
        return DB::transaction(function () use ($assignment, $effectiveUntil, $notes) {
            Employee::whereKey($assignment->employee_id)->lockForUpdate()->firstOrFail();
            $lockedAssignment = EmployeePosition::whereKey($assignment->id)->lockForUpdate()->firstOrFail();

            if ($lockedAssignment->status !== EmployeePosition::STATUS_ACTIVE) {
                throw new InvalidArgumentException('Hanya penugasan jabatan berstatus aktif yang dapat diakhiri.');
            }

            $endDate = Carbon::parse($effectiveUntil)->toDateString();
            if ($endDate < $lockedAssignment->effective_from->toDateString()) {
                throw new InvalidArgumentException('Tanggal berakhir jabatan tidak boleh lebih awal dari tanggal mulai.');
            }

            $lockedAssignment->update([
                'effective_until' => $endDate,
                'status' => EmployeePosition::STATUS_ENDED,
                'notes' => $notes ?? $lockedAssignment->notes,
            ]);

            return $lockedAssignment->fresh(['employee.profile', 'position', 'assigner']);
        });
    }

    public function cancelPosition(EmployeePosition $assignment, ?string $notes = null): EmployeePosition
    {
        return DB::transaction(function () use ($assignment, $notes) {
            Employee::whereKey($assignment->employee_id)->lockForUpdate()->firstOrFail();
            $lockedAssignment = EmployeePosition::whereKey($assignment->id)->lockForUpdate()->firstOrFail();

            if ($lockedAssignment->status !== EmployeePosition::STATUS_ACTIVE) {
                throw new InvalidArgumentException('Hanya penugasan jabatan berstatus aktif yang dapat dibatalkan.');
            }

            $lockedAssignment->update([
                'status' => EmployeePosition::STATUS_CANCELLED,
                'is_primary' => false,
                'notes' => $notes ?? $lockedAssignment->notes,
            ]);

            return $lockedAssignment->fresh(['employee.profile', 'position', 'assigner']);
        });
    }

    public function changePosition(EmployeePosition $currentAssignment, array $data, ?User $actor = null): EmployeePosition
    {
        return DB::transaction(function () use ($currentAssignment, $data, $actor) {
            $lockedEmployee = Employee::whereKey($currentAssignment->employee_id)->lockForUpdate()->firstOrFail();
            $lockedCurrent = EmployeePosition::whereKey($currentAssignment->id)->lockForUpdate()->firstOrFail();

            if ($lockedCurrent->status !== EmployeePosition::STATUS_ACTIVE) {
                throw new InvalidArgumentException('Hanya penugasan jabatan berstatus aktif yang dapat diubah.');
            }

            if ($lockedEmployee->isTerminated()) {
                throw new InvalidArgumentException('Pegawai yang sudah diterminasi tidak dapat menerima perubahan jabatan.');
            }

            $newFrom = Carbon::parse($data['effective_from'])->toDateString();
            $closeDate = Carbon::parse($newFrom)->subDay()->toDateString();

            if ($closeDate < $lockedCurrent->effective_from->toDateString()) {
                throw new InvalidArgumentException('Tanggal mulai jabatan baru harus lebih besar dari tanggal mulai jabatan sebelumnya.');
            }

            $lockedCurrent->update([
                'effective_until' => $closeDate,
                'status' => EmployeePosition::STATUS_ENDED,
                'notes' => $data['close_notes'] ?? $lockedCurrent->notes,
            ]);

            $newPayload = [
                'position_id' => $data['position_id'],
                'effective_from' => $newFrom,
                'effective_until' => $data['effective_until'] ?? null,
                'is_primary' => array_key_exists('is_primary', $data) ? (bool) $data['is_primary'] : $lockedCurrent->is_primary,
                'decree_number' => $data['decree_number'] ?? null,
                'notes' => $data['notes'] ?? null,
            ];

            return $this->assignLockedPosition($lockedEmployee, $newPayload, $actor);
        });
    }

    /**
     * Mengasumsikan row Employee sudah di-lock dalam DB::transaction.
     */
    protected function assignLockedPosition(Employee $lockedEmployee, array $data, ?User $actor = null): EmployeePosition
    {
        if ($lockedEmployee->isTerminated()) {
            throw new InvalidArgumentException('Pegawai berstatus terminated tidak dapat diberi penugasan jabatan baru.');
        }

        $position = Position::whereKey($data['position_id'])->firstOrFail();
        if (!$position->is_active) {
            throw new InvalidArgumentException('Master jabatan tidak aktif dan tidak dapat ditugaskan.');
        }

        $effectiveFrom = Carbon::parse($data['effective_from'])->toDateString();
        $effectiveUntil = !empty($data['effective_until'])
            ? Carbon::parse($data['effective_until'])->toDateString()
            : null;

        if (!is_null($effectiveUntil) && $effectiveUntil < $effectiveFrom) {
            throw new InvalidArgumentException('Tanggal selesai penugasan jabatan tidak boleh lebih awal dari tanggal mulai.');
        }

        $hasOverlap = EmployeePosition::where('employee_id', $lockedEmployee->id)
            ->where('position_id', $position->id)
            ->whereIn('status', [EmployeePosition::STATUS_ACTIVE, EmployeePosition::STATUS_ENDED])
            ->when(!is_null($effectiveUntil), function ($q) use ($effectiveUntil) {
                $q->where('effective_from', '<=', $effectiveUntil);
            })
            ->where(function ($q) use ($effectiveFrom) {
                $q->whereNull('effective_until')
                    ->orWhere('effective_until', '>=', $effectiveFrom);
            })
            ->exists();

        if ($hasOverlap) {
            throw new InvalidArgumentException('Pegawai sudah memiliki penugasan jabatan yang sama pada periode yang saling bertabrakan.');
        }

        $isPrimary = (bool) ($data['is_primary'] ?? false);
        if ($isPrimary) {
            EmployeePosition::where('employee_id', $lockedEmployee->id)
                ->where('status', EmployeePosition::STATUS_ACTIVE)
                ->where('is_primary', true)
                ->update(['is_primary' => false]);
        }

        $assignment = EmployeePosition::create([
            'employee_id' => $lockedEmployee->id,
            'position_id' => $position->id,
            'effective_from' => $effectiveFrom,
            'effective_until' => $effectiveUntil,
            'is_primary' => $isPrimary,
            'status' => EmployeePosition::STATUS_ACTIVE,
            'decree_number' => $data['decree_number'] ?? null,
            'notes' => $data['notes'] ?? null,
            'assigned_by' => $actor?->id,
        ]);

        return $assignment->load(['employee.profile', 'position', 'assigner']);
    }
}

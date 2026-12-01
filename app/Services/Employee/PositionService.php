<?php

namespace App\Services\Employee;

use App\Models\EmployeePosition;
use App\Models\Position;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class PositionService
{
    public function list(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = Position::query()
            ->withCount([
                'employeePositions as active_employees_count' => function ($q) {
                    $q->where('status', EmployeePosition::STATUS_ACTIVE);
                },
            ])
            ->orderBy('name');

        if (!empty($filters['category'])) {
            $query->where('category', $filters['category']);
        }

        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        if (!empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%");
            });
        }

        return $query->paginate($perPage);
    }

    public function create(array $data): Position
    {
        return DB::transaction(function () use ($data) {
            return Position::create([
                'code' => $data['code'],
                'name' => $data['name'],
                'category' => $data['category'],
                'description' => $data['description'] ?? null,
                'is_active' => $data['is_active'] ?? true,
            ]);
        });
    }

    public function update(Position $position, array $data): Position
    {
        return DB::transaction(function () use ($position, $data) {
            $lockedPosition = Position::whereKey($position->id)->lockForUpdate()->firstOrFail();

            $lockedPosition->update([
                'code' => $data['code'] ?? $lockedPosition->code,
                'name' => $data['name'] ?? $lockedPosition->name,
                'category' => $data['category'] ?? $lockedPosition->category,
                'description' => array_key_exists('description', $data) ? $data['description'] : $lockedPosition->description,
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $lockedPosition->is_active,
            ]);

            return $lockedPosition->fresh();
        });
    }
}

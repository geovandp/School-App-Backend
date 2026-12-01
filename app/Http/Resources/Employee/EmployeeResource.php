<?php

namespace App\Http\Resources\Employee;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EmployeeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'profile_id' => $this->profile_id,
            'user_id' => $this->user_id,
            'employee_number' => $this->employee_number,
            'nip' => $this->nip,
            'employment_type' => $this->employment_type,
            'status' => $this->status,
            'status_reason' => $this->status_reason,
            'status_changed_at' => $this->status_changed_at?->toISOString(),
            'is_active' => $this->is_active,
            'hire_date' => $this->hire_date?->format('Y-m-d'),
            'termination_date' => $this->termination_date?->format('Y-m-d'),
            'profile' => $this->whenLoaded('profile', fn () => $this->profile ? [
                'id' => $this->profile->id,
                'full_name' => $this->profile->full_name,
                'preferred_name' => $this->profile->preferred_name,
                'gender' => $this->profile->gender,
                'phone' => $this->profile->phone,
            ] : null),
            'user' => $this->whenLoaded('user', fn () => $this->user ? [
                'id' => $this->user->id,
                'email' => $this->user->email,
                'status' => $this->user->status,
            ] : null),
            'teacher' => $this->whenLoaded('teacher', fn () => $this->teacher ? [
                'id' => $this->teacher->id,
                'nuptk' => $this->teacher->nuptk,
            ] : null),
            'active_positions' => $this->whenLoaded(
                'activeEmployeePositions',
                fn () => EmployeePositionResource::collection($this->activeEmployeePositions)
            ),
            'positions_history' => $this->whenLoaded(
                'employeePositions',
                fn () => EmployeePositionResource::collection($this->employeePositions)
            ),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}

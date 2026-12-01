<?php

namespace App\Http\Resources\Employee;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EmployeePositionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'position_id' => $this->position_id,
            'effective_from' => $this->effective_from?->format('Y-m-d'),
            'effective_until' => $this->effective_until?->format('Y-m-d'),
            'is_primary' => $this->is_primary,
            'status' => $this->status,
            'decree_number' => $this->decree_number,
            'notes' => $this->notes,
            'assigned_by' => $this->assigned_by,
            'position' => $this->whenLoaded('position', fn () => $this->position ? new PositionResource($this->position) : null),
            'employee' => $this->whenLoaded('employee', fn () => $this->employee ? [
                'id' => $this->employee->id,
                'employee_number' => $this->employee->employee_number,
                'nip' => $this->employee->nip,
                'full_name' => $this->employee->profile?->full_name,
                'status' => $this->employee->status,
            ] : null),
            'assigner' => $this->whenLoaded('assigner', fn () => $this->assigner ? [
                'id' => $this->assigner->id,
                'email' => $this->assigner->email,
            ] : null),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}

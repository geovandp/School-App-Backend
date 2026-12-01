<?php

namespace App\Http\Requests\Employee;

use App\Models\EmployeePosition;
use Illuminate\Foundation\Http\FormRequest;

class AssignEmployeePositionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', EmployeePosition::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'position_id' => ['required', 'integer', 'exists:positions,id'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'is_primary' => ['sometimes', 'boolean'],
            'decree_number' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}

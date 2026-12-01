<?php

namespace App\Http\Requests\Employee;

use App\Models\Employee;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $employee = $this->route('employee');

        return $employee instanceof Employee && ($this->user()?->can('update', $employee) ?? false);
    }

    public function rules(): array
    {
        /** @var Employee $employee */
        $employee = $this->route('employee');

        return [
            'user_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'employee_number' => [
                'sometimes',
                'string',
                'max:50',
                Rule::unique('employees', 'employee_number')->ignore($employee->id),
            ],
            'nip' => [
                'sometimes',
                'nullable',
                'string',
                'max:18',
                Rule::unique('employees', 'nip')->ignore($employee->id),
            ],
            'employment_type' => ['sometimes', Rule::in(Employee::EMPLOYMENT_TYPES)],
            'hire_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'status_reason' => ['sometimes', 'nullable', 'string', 'max:500'],
            'is_teacher' => ['sometimes', 'boolean'],
            'teacher' => ['sometimes', 'array'],
            'teacher.nuptk' => [
                'nullable',
                'string',
                'max:16',
                Rule::unique('teachers', 'nuptk')->ignore($employee->teacher?->id),
            ],
        ];
    }
}

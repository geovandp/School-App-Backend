<?php

namespace App\Http\Requests\Employee;

use App\Models\Employee;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Employee::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'profile_id' => ['required_without:user_id', 'nullable', 'integer', 'exists:user_profiles,id'],
            'user_id' => ['required_without:profile_id', 'nullable', 'integer', 'exists:users,id'],
            'employee_number' => ['required', 'string', 'max:50', 'unique:employees,employee_number'],
            'nip' => ['nullable', 'string', 'max:18', 'unique:employees,nip'],
            'employment_type' => ['required', Rule::in(Employee::EMPLOYMENT_TYPES)],
            'hire_date' => ['nullable', 'date_format:Y-m-d'],
            'status_reason' => ['nullable', 'string', 'max:500'],
            'is_teacher' => ['sometimes', 'boolean'],
            'teacher' => ['sometimes', 'array'],
            'teacher.nuptk' => ['nullable', 'string', 'max:16', 'unique:teachers,nuptk'],
        ];
    }
}

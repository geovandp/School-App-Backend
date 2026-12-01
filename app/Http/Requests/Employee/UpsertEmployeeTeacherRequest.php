<?php

namespace App\Http\Requests\Employee;

use App\Models\Employee;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpsertEmployeeTeacherRequest extends FormRequest
{
    public function authorize(): bool
    {
        $employee = $this->route('employee');

        return $employee instanceof Employee && ($this->user()?->can('manageTeacher', $employee) ?? false);
    }

    public function rules(): array
    {
        /** @var Employee $employee */
        $employee = $this->route('employee');

        return [
            'nuptk' => [
                'nullable',
                'string',
                'max:16',
                Rule::unique('teachers', 'nuptk')->ignore($employee->teacher?->id),
            ],
        ];
    }
}

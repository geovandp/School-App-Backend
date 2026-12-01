<?php

namespace App\Http\Requests\Employee;

use App\Models\Employee;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ChangeEmployeeStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        $employee = $this->route('employee');

        return $employee instanceof Employee && ($this->user()?->can('changeStatus', $employee) ?? false);
    }

    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(Employee::STATUSES)],
            'termination_date' => [
                'required_if:status,' . Employee::STATUS_TERMINATED,
                'nullable',
                'date_format:Y-m-d',
            ],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ];
    }
}

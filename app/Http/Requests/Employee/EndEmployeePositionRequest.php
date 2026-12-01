<?php

namespace App\Http\Requests\Employee;

use App\Models\EmployeePosition;
use Illuminate\Foundation\Http\FormRequest;

class EndEmployeePositionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $assignment = $this->route('employeePosition');

        return $assignment instanceof EmployeePosition && ($this->user()?->can('end', $assignment) ?? false);
    }

    public function rules(): array
    {
        return [
            'effective_until' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}

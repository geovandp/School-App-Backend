<?php

namespace App\Http\Requests\Employee;

use App\Models\EmployeePosition;
use Illuminate\Foundation\Http\FormRequest;

class ChangeEmployeePositionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $assignment = $this->route('employeePosition');

        return $assignment instanceof EmployeePosition && ($this->user()?->can('change', $assignment) ?? false);
    }

    public function rules(): array
    {
        return [
            'position_id' => ['required', 'integer', 'exists:positions,id'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'is_primary' => ['sometimes', 'boolean'],
            'decree_number' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'close_notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}

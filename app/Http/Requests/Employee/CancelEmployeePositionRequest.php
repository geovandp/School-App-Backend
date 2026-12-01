<?php

namespace App\Http\Requests\Employee;

use App\Models\EmployeePosition;
use Illuminate\Foundation\Http\FormRequest;

class CancelEmployeePositionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $assignment = $this->route('employeePosition');

        return $assignment instanceof EmployeePosition && ($this->user()?->can('cancel', $assignment) ?? false);
    }

    public function rules(): array
    {
        return [
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}

<?php

namespace App\Http\Requests\Employee;

use App\Models\Position;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePositionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $position = $this->route('position');

        return $position instanceof Position && ($this->user()?->can('update', $position) ?? false);
    }

    public function rules(): array
    {
        /** @var Position $position */
        $position = $this->route('position');

        return [
            'code' => ['sometimes', 'string', 'max:50', Rule::unique('positions', 'code')->ignore($position->id)],
            'name' => ['sometimes', 'string', 'max:100'],
            'category' => ['sometimes', Rule::in(Position::CATEGORIES)],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}

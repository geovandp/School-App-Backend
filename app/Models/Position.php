<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Position extends Model
{
    use HasFactory;

    protected $table = 'positions';

    public const CATEGORY_STRUCTURAL = 'structural';
    public const CATEGORY_FUNCTIONAL = 'functional';
    public const CATEGORY_ADMINISTRATIVE = 'administrative';
    public const CATEGORY_SUPPORT = 'support';

    public const CATEGORIES = [
        self::CATEGORY_STRUCTURAL,
        self::CATEGORY_FUNCTIONAL,
        self::CATEGORY_ADMINISTRATIVE,
        self::CATEGORY_SUPPORT,
    ];

    protected $fillable = [
        'code',
        'name',
        'category',
        'description',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function employeePositions(): HasMany
    {
        return $this->hasMany(EmployeePosition::class, 'position_id', 'id');
    }

    public function employees(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class, 'employee_positions', 'position_id', 'employee_id')
            ->withPivot([
                'id',
                'effective_from',
                'effective_until',
                'is_primary',
                'status',
                'decree_number',
                'notes',
                'assigned_by',
            ])
            ->withTimestamps();
    }
}

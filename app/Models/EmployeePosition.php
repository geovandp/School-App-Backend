<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

class EmployeePosition extends Model
{
    use HasFactory;

    protected $table = 'employee_positions';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_ENDED = 'ended';
    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_ENDED,
        self::STATUS_CANCELLED,
    ];

    protected $fillable = [
        'employee_id',
        'position_id',
        'effective_from',
        'effective_until',
        'is_primary',
        'status',
        'decree_number',
        'notes',
        'assigned_by',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'effective_until' => 'date',
            'is_primary' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $assignment): void {
            if (
                !is_null($assignment->effective_from)
                && !is_null($assignment->effective_until)
                && $assignment->effective_until->lt($assignment->effective_from)
            ) {
                throw new InvalidArgumentException('Tanggal selesai penugasan jabatan (effective_until) tidak boleh lebih awal dari tanggal mulai (effective_from).');
            }
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id', 'id');
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class, 'position_id', 'id');
    }

    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by', 'id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeEffectiveOn(Builder $query, string|Carbon $date): Builder
    {
        $targetDate = Carbon::parse($date)->toDateString();

        return $query->where('status', self::STATUS_ACTIVE)
            ->where('effective_from', '<=', $targetDate)
            ->where(function (Builder $q) use ($targetDate) {
                $q->whereNull('effective_until')
                    ->orWhere('effective_until', '>=', $targetDate);
            });
    }
}

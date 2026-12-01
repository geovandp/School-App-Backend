<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use InvalidArgumentException;

class Employee extends Model
{
    use HasFactory;

    protected $table = 'employees';

    public const TYPE_PERMANENT = 'permanent';
    public const TYPE_CONTRACT = 'contract';
    public const TYPE_HONORARY = 'honorary';
    public const TYPE_PROBATION = 'probation';

    public const EMPLOYMENT_TYPES = [
        self::TYPE_PERMANENT,
        self::TYPE_CONTRACT,
        self::TYPE_HONORARY,
        self::TYPE_PROBATION,
    ];

    public const STATUS_ACTIVE = 'active';
    public const STATUS_INACTIVE = 'inactive';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_TERMINATED = 'terminated';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_INACTIVE,
        self::STATUS_SUSPENDED,
        self::STATUS_TERMINATED,
    ];

    protected $attributes = [
        'employment_type' => self::TYPE_CONTRACT,
        'status' => self::STATUS_ACTIVE,
        'is_active' => true,
    ];

    protected $fillable = [
        'profile_id',
        'user_id',
        'employee_number',
        'nip',
        'employment_type',
        'employment_status', // Transisi kompatibilitas untuk caller legacy (dipetakan ke employment_type)
        'status',
        'status_reason',
        'status_changed_at',
        'status_changed_by',
        'hire_date',
        'termination_date',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'hire_date' => 'date',
            'termination_date' => 'date',
            'status_changed_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $employee): void {
            $status = $employee->status ?? self::STATUS_ACTIVE;

            if (!in_array($status, self::STATUSES, true)) {
                throw new InvalidArgumentException("Status pegawai '{$status}' tidak valid.");
            }

            if ($employee->isDirty('is_active') && !$employee->isDirty('status')) {
                $expectedActive = $status === self::STATUS_ACTIVE;
                if ((bool) $employee->is_active !== $expectedActive) {
                    throw new InvalidArgumentException('Perubahan is_active harus selaras dengan status kepegawaian (active, inactive, suspended, atau terminated).');
                }
            }

            if ($status === self::STATUS_ACTIVE) {
                if ($employee->isDirty('is_active') && $employee->is_active === false) {
                    throw new InvalidArgumentException('Pegawai dengan status active harus memiliki is_active = true.');
                }
                if (!is_null($employee->termination_date)) {
                    throw new InvalidArgumentException('Pegawai aktif tidak boleh memiliki tanggal berhenti (termination_date).');
                }
                $employee->is_active = true;
            } elseif (in_array($status, [self::STATUS_INACTIVE, self::STATUS_SUSPENDED], true)) {
                if ($employee->isDirty('is_active') && $employee->is_active === true) {
                    throw new InvalidArgumentException("Pegawai dengan status {$status} harus memiliki is_active = false.");
                }
                if (!is_null($employee->termination_date)) {
                    throw new InvalidArgumentException("Status {$status} tidak boleh memiliki tanggal terminasi (termination_date).");
                }
                $employee->is_active = false;
            } elseif ($status === self::STATUS_TERMINATED) {
                if ($employee->isDirty('is_active') && $employee->is_active === true) {
                    throw new InvalidArgumentException('Pegawai berstatus terminated harus memiliki is_active = false.');
                }
                if (is_null($employee->termination_date)) {
                    throw new InvalidArgumentException('Pegawai berstatus terminated wajib memiliki tanggal berhenti (termination_date).');
                }
                if (!is_null($employee->hire_date) && $employee->termination_date->lt($employee->hire_date)) {
                    throw new InvalidArgumentException('Tanggal berhenti (termination_date) tidak boleh lebih awal dari tanggal mulai bekerja (hire_date).');
                }
                $employee->is_active = false;
            }

            if (!is_null($employee->user_id)) {
                $userProfileId = User::whereKey($employee->user_id)->value('profile_id')
                    ?? UserProfile::where('user_id', $employee->user_id)->value('id');

                if (is_null($employee->profile_id) && !is_null($userProfileId)) {
                    $employee->profile_id = $userProfileId;
                } elseif (
                    !is_null($employee->profile_id)
                    && !is_null($userProfileId)
                    && (int) $employee->profile_id !== (int) $userProfileId
                ) {
                    throw new InvalidArgumentException('profile_id dan user_id pada employee tidak boleh merujuk ke individu yang berbeda.');
                }
            }
        });
    }

    /**
     * Mutator transisi: memetakan atribut legacy employment_status ke kolom employment_type.
     */
    public function setEmploymentStatusAttribute(?string $value): void
    {
        if (!is_null($value)) {
            $this->attributes['employment_type'] = $value;
        }
    }

    /**
     * Accessor transisi: mengembalikan nilai employment_type untuk caller legacy.
     */
    public function getEmploymentStatusAttribute(): ?string
    {
        return $this->attributes['employment_type'] ?? null;
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(UserProfile::class, 'profile_id', 'id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function statusChanger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'status_changed_by', 'id');
    }

    public function teacher(): HasOne
    {
        return $this->hasOne(Teacher::class, 'employee_id', 'id');
    }

    public function employeePositions(): HasMany
    {
        return $this->hasMany(EmployeePosition::class, 'employee_id', 'id');
    }

    public function activeEmployeePositions(): HasMany
    {
        return $this->hasMany(EmployeePosition::class, 'employee_id', 'id')
            ->where('status', EmployeePosition::STATUS_ACTIVE);
    }

    public function positions(): BelongsToMany
    {
        return $this->belongsToMany(Position::class, 'employee_positions', 'employee_id', 'position_id')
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

    public function employeeWorkSchedules(): HasMany
    {
        return $this->hasMany(EmployeeWorkSchedule::class, 'employee_id', 'id');
    }

    public function workSchedules(): BelongsToMany
    {
        return $this->belongsToMany(WorkSchedule::class, 'employee_work_schedules', 'employee_id', 'work_schedule_id')
            ->withPivot(['id', 'effective_from', 'effective_until', 'assigned_by', 'notes'])
            ->withTimestamps();
    }

    public function attendanceSessions(): HasMany
    {
        return $this->hasMany(EmployeeAttendanceSession::class, 'employee_id', 'id');
    }

    public function attendanceRequests(): HasMany
    {
        return $this->hasMany(EmployeeAttendanceRequest::class, 'employee_id', 'id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE)->where('is_active', true);
    }

    public function isTerminated(): bool
    {
        return $this->status === self::STATUS_TERMINATED;
    }

    /**
     * Dapatkan work schedule aktif untuk tanggal tertentu.
     * Satu employee hanya memiliki satu work schedule aktif pada satu tanggal kerja.
     */
    public function getActiveWorkSchedule(string|Carbon|null $date = null): ?EmployeeWorkSchedule
    {
        $targetDate = $date ? Carbon::parse($date)->toDateString() : Carbon::today()->toDateString();

        return $this->employeeWorkSchedules()
            ->with('workSchedule.days')
            ->where('effective_from', '<=', $targetDate)
            ->where(function ($query) use ($targetDate) {
                $query->whereNull('effective_until')
                    ->orWhere('effective_until', '>=', $targetDate);
            })
            ->latest('effective_from')
            ->first();
    }
}

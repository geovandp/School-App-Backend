<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class EmployeeAttendanceStatusHistory extends Model
{
    use HasFactory;

    protected $table = 'employee_attendance_status_histories';

    public const SOURCE_SYSTEM = 'system';
    public const SOURCE_EMPLOYEE_EVENT = 'employee_event';
    public const SOURCE_REQUEST_APPROVAL = 'request_approval';
    public const SOURCE_ADJUSTMENT = 'adjustment';
    public const SOURCE_SCHEDULER = 'scheduler';
    public const SOURCE_ADMIN_MANUAL = 'admin_manual';

    protected $attributes = [
        'change_source' => self::SOURCE_SYSTEM,
    ];

    protected $fillable = [
        'attendance_session_id',
        'old_status',
        'new_status',
        'change_source',
        'reason',
        'changed_by',
        'changed_at',
    ];

    protected function casts(): array
    {
        return [
            'changed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Riwayat status kehadiran bersifat immutable dan tidak dapat diubah.');
        });

        static::deleting(function (): void {
            throw new LogicException('Riwayat status kehadiran bersifat immutable dan tidak dapat dihapus.');
        });
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(EmployeeAttendanceSession::class, 'attendance_session_id', 'id');
    }

    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by', 'id');
    }
}

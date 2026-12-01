<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AttendanceSchedulerLog extends Model
{
    use HasFactory;

    protected $table = 'attendance_scheduler_logs';

    public const JOB_GENERATE_SESSIONS = 'generate_sessions';
    public const JOB_FINALIZE_SESSIONS = 'finalize_sessions';

    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'job_type',
        'target_date',
        'status',
        'started_at',
        'finished_at',
        'processed_count',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'target_date' => 'date',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'processed_count' => 'integer',
        ];
    }
}

<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $isSqlite = DB::getDriverName() === 'sqlite';

        // 1. work_schedules: tambah early_leave_tolerance_minutes
        Schema::table('work_schedules', function (Blueprint $table) {
            $table->unsignedSmallInteger('early_leave_tolerance_minutes')
                ->default(0)
                ->after('late_tolerance_minutes');
        });

        // 2. employee_work_schedules: tambah audit & ubah cascade -> restrict
        Schema::table('employee_work_schedules', function (Blueprint $table) {
            $table->dropForeign(['employee_id']);
        });

        Schema::table('employee_work_schedules', function (Blueprint $table) {
            $table->foreignId('assigned_by')
                ->nullable()
                ->after('effective_until')
                ->constrained('users')
                ->nullOnDelete();
            $table->text('notes')
                ->nullable()
                ->after('assigned_by');

            $table->foreign('employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete();
        });

        // 3. employee_attendance_sessions: snapshot DATETIME & parameter aturan + audit finalisasi
        Schema::table('employee_attendance_sessions', function (Blueprint $table) use ($isSqlite) {
            $table->dropForeign($isSqlite ? ['employee_work_schedule_id'] : 'eas_work_sched_fk');
        });

        Schema::table('employee_attendance_sessions', function (Blueprint $table) {
            $table->dateTime('scheduled_start_at')
                ->nullable()
                ->after('attendance_status');
            $table->dateTime('scheduled_end_at')
                ->nullable()
                ->after('scheduled_start_at');
            $table->string('snapshot_schedule_name', 100)
                ->nullable()
                ->after('scheduled_end_at');
            $table->unsignedSmallInteger('snapshot_check_in_open_minutes')
                ->nullable()
                ->after('snapshot_end_time');
            $table->unsignedSmallInteger('snapshot_late_tolerance_minutes')
                ->nullable()
                ->after('snapshot_check_in_open_minutes');
            $table->unsignedSmallInteger('snapshot_early_leave_tolerance_minutes')
                ->default(0)
                ->after('snapshot_late_tolerance_minutes');
            $table->unsignedSmallInteger('snapshot_evaluation_after_minutes')
                ->nullable()
                ->after('snapshot_early_leave_tolerance_minutes');
            $table->unsignedInteger('total_temporary_out_minutes')
                ->default(0)
                ->after('early_leave_minutes');
            $table->foreignId('finalized_by')
                ->nullable()
                ->after('finalized_at')
                ->constrained('users')
                ->nullOnDelete();

            $table->foreign('employee_work_schedule_id', 'eas_work_sched_fk')
                ->references('id')
                ->on('employee_work_schedules')
                ->restrictOnDelete();
        });

        // Backfill snapshot untuk session yang sudah ada (tanpa fabrikasi jika waktu jadwal NULL)
        DB::transaction(function () {
            $sessions = DB::table('employee_attendance_sessions')->get();
            foreach ($sessions as $session) {
                $updates = [];

                $schedule = null;
                if (!is_null($session->employee_work_schedule_id)) {
                    $schedule = DB::table('employee_work_schedules as ews')
                        ->join('work_schedules as ws', 'ws.id', '=', 'ews.work_schedule_id')
                        ->where('ews.id', $session->employee_work_schedule_id)
                        ->select([
                            'ws.name',
                            'ws.start_time',
                            'ws.end_time',
                            'ws.check_in_open_minutes',
                            'ws.late_tolerance_minutes',
                            'ws.early_leave_tolerance_minutes',
                            'ws.evaluation_after_minutes',
                        ])
                        ->first();
                }

                $startTime = $session->snapshot_start_time ?? $schedule?->start_time;
                $endTime = $session->snapshot_end_time ?? $schedule?->end_time;
                $dateStr = Carbon::parse($session->attendance_date)->toDateString();

                if (!is_null($startTime) && !is_null($endTime)) {
                    $startAt = Carbon::parse("{$dateStr} {$startTime}");
                    $endAt = Carbon::parse("{$dateStr} {$endTime}");
                    if ($endAt->lessThan($startAt)) {
                        $endAt->addDay();
                    }
                    $updates['scheduled_start_at'] = $startAt->toDateTimeString();
                    $updates['scheduled_end_at'] = $endAt->toDateTimeString();
                } else {
                    Log::warning("Backfill employee_attendance_sessions: session_id={$session->id} tidak memiliki snapshot waktu yang lengkap sehingga scheduled_start_at/scheduled_end_at dibiarkan NULL.");
                }

                if ($schedule) {
                    $updates['snapshot_schedule_name'] = $schedule->name;
                    $updates['snapshot_check_in_open_minutes'] = $schedule->check_in_open_minutes;
                    $updates['snapshot_late_tolerance_minutes'] = $schedule->late_tolerance_minutes;
                    $updates['snapshot_early_leave_tolerance_minutes'] = $schedule->early_leave_tolerance_minutes ?? 0;
                    $updates['snapshot_evaluation_after_minutes'] = $schedule->evaluation_after_minutes;
                }

                if (!empty($updates)) {
                    DB::table('employee_attendance_sessions')
                        ->where('id', $session->id)
                        ->update($updates);
                }
            }
        });

        // 4. employee_attendance_requests: tambah cancelled_at & restrictOnDelete
        Schema::table('employee_attendance_requests', function (Blueprint $table) {
            $table->dropForeign(['employee_id']);
        });

        Schema::table('employee_attendance_requests', function (Blueprint $table) {
            $table->timestamp('cancelled_at')
                ->nullable()
                ->after('request_at');

            $table->foreign('employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete();
        });

        // 5. employee_attendance_session_requests: restrictOnDelete
        Schema::table('employee_attendance_session_requests', function (Blueprint $table) use ($isSqlite) {
            $table->dropForeign($isSqlite ? ['attendance_session_id'] : 'easr_session_fk');
            $table->dropForeign($isSqlite ? ['attendance_request_id'] : 'easr_request_fk');
        });

        Schema::table('employee_attendance_session_requests', function (Blueprint $table) {
            $table->foreign('attendance_session_id', 'easr_session_fk')
                ->references('id')
                ->on('employee_attendance_sessions')
                ->restrictOnDelete();
            $table->foreign('attendance_request_id', 'easr_request_fk')
                ->references('id')
                ->on('employee_attendance_requests')
                ->restrictOnDelete();
        });

        // 6. employee_attendance_events: hapus discrepancy_id, tambah audit & invalidasi tanpa circular FK, restrictOnDelete
        Schema::table('employee_attendance_events', function (Blueprint $table) use ($isSqlite) {
            $table->dropForeign($isSqlite ? ['attendance_session_id'] : 'eae_session_fk');
        });

        Schema::table('employee_attendance_events', function (Blueprint $table) {
            $table->dropColumn('discrepancy_id');
            $table->foreignId('recorded_by')
                ->nullable()
                ->after('event_source')
                ->constrained('users')
                ->nullOnDelete();
            $table->boolean('is_valid')
                ->default(true)
                ->after('reason');
            $table->timestamp('invalidated_at')
                ->nullable()
                ->after('is_valid');
            $table->foreignId('invalidated_by')
                ->nullable()
                ->after('invalidated_at')
                ->constrained('users')
                ->nullOnDelete();

            $table->index(['attendance_session_id', 'is_valid', 'event_type'], 'emp_att_events_valid_idx');

            $table->foreign('attendance_session_id', 'eae_session_fk')
                ->references('id')
                ->on('employee_attendance_sessions')
                ->restrictOnDelete();
        });

        // 7. employee_attendance_violations: restrictOnDelete
        Schema::table('employee_attendance_violations', function (Blueprint $table) use ($isSqlite) {
            $table->dropForeign($isSqlite ? ['attendance_session_id'] : 'eav_session_fk');
        });

        Schema::table('employee_attendance_violations', function (Blueprint $table) {
            $table->foreign('attendance_session_id', 'eav_session_fk')
                ->references('id')
                ->on('employee_attendance_sessions')
                ->restrictOnDelete();
        });

        // 8. employee_attendance_status_histories: tambah change_source & restrictOnDelete
        Schema::table('employee_attendance_status_histories', function (Blueprint $table) use ($isSqlite) {
            $table->dropForeign($isSqlite ? ['attendance_session_id'] : 'eash_session_fk');
        });

        Schema::table('employee_attendance_status_histories', function (Blueprint $table) {
            $table->enum('change_source', [
                'system',
                'employee_event',
                'request_approval',
                'adjustment',
                'scheduler',
                'admin_manual',
            ])->default('system')->after('new_status');

            $table->foreign('attendance_session_id', 'eash_session_fk')
                ->references('id')
                ->on('employee_attendance_sessions')
                ->restrictOnDelete();
        });

        // 9. employee_attendance_adjustments: tambah target_attendance_status & approval_note, restrictOnDelete
        Schema::table('employee_attendance_adjustments', function (Blueprint $table) use ($isSqlite) {
            $table->dropForeign($isSqlite ? ['attendance_session_id'] : 'eaa_session_fk');
        });

        Schema::table('employee_attendance_adjustments', function (Blueprint $table) {
            $table->string('target_attendance_status', 10)
                ->nullable()
                ->after('corrected_event_at');
            $table->text('approval_note')
                ->nullable()
                ->after('approved_at');

            $table->foreign('attendance_session_id', 'eaa_session_fk')
                ->references('id')
                ->on('employee_attendance_sessions')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $isSqlite = DB::getDriverName() === 'sqlite';

        Schema::table('employee_attendance_adjustments', function (Blueprint $table) use ($isSqlite) {
            $table->dropForeign($isSqlite ? ['attendance_session_id'] : 'eaa_session_fk');
            $table->dropColumn(['target_attendance_status', 'approval_note']);
        });
        Schema::table('employee_attendance_adjustments', function (Blueprint $table) {
            $table->foreign('attendance_session_id', 'eaa_session_fk')
                ->references('id')
                ->on('employee_attendance_sessions')
                ->cascadeOnDelete();
        });

        Schema::table('employee_attendance_status_histories', function (Blueprint $table) use ($isSqlite) {
            $table->dropForeign($isSqlite ? ['attendance_session_id'] : 'eash_session_fk');
            $table->dropColumn('change_source');
        });
        Schema::table('employee_attendance_status_histories', function (Blueprint $table) {
            $table->foreign('attendance_session_id', 'eash_session_fk')
                ->references('id')
                ->on('employee_attendance_sessions')
                ->cascadeOnDelete();
        });

        Schema::table('employee_attendance_violations', function (Blueprint $table) use ($isSqlite) {
            $table->dropForeign($isSqlite ? ['attendance_session_id'] : 'eav_session_fk');
        });
        Schema::table('employee_attendance_violations', function (Blueprint $table) {
            $table->foreign('attendance_session_id', 'eav_session_fk')
                ->references('id')
                ->on('employee_attendance_sessions')
                ->cascadeOnDelete();
        });

        Schema::table('employee_attendance_events', function (Blueprint $table) use ($isSqlite) {
            $table->dropForeign($isSqlite ? ['attendance_session_id'] : 'eae_session_fk');
            $table->dropForeign(['recorded_by']);
            $table->dropForeign(['invalidated_by']);
            $table->dropIndex('emp_att_events_valid_idx');
            $table->dropColumn(['recorded_by', 'is_valid', 'invalidated_at', 'invalidated_by']);
            $table->unsignedBigInteger('discrepancy_id')->nullable()->after('reason');
        });
        Schema::table('employee_attendance_events', function (Blueprint $table) {
            $table->foreign('attendance_session_id', 'eae_session_fk')
                ->references('id')
                ->on('employee_attendance_sessions')
                ->cascadeOnDelete();
        });

        Schema::table('employee_attendance_session_requests', function (Blueprint $table) use ($isSqlite) {
            $table->dropForeign($isSqlite ? ['attendance_session_id'] : 'easr_session_fk');
            $table->dropForeign($isSqlite ? ['attendance_request_id'] : 'easr_request_fk');
        });
        Schema::table('employee_attendance_session_requests', function (Blueprint $table) {
            $table->foreign('attendance_session_id', 'easr_session_fk')
                ->references('id')
                ->on('employee_attendance_sessions')
                ->cascadeOnDelete();
            $table->foreign('attendance_request_id', 'easr_request_fk')
                ->references('id')
                ->on('employee_attendance_requests')
                ->cascadeOnDelete();
        });

        Schema::table('employee_attendance_requests', function (Blueprint $table) {
            $table->dropForeign(['employee_id']);
            $table->dropColumn('cancelled_at');
        });
        Schema::table('employee_attendance_requests', function (Blueprint $table) {
            $table->foreign('employee_id')
                ->references('id')
                ->on('employees')
                ->cascadeOnDelete();
        });

        Schema::table('employee_attendance_sessions', function (Blueprint $table) use ($isSqlite) {
            $table->dropForeign($isSqlite ? ['employee_work_schedule_id'] : 'eas_work_sched_fk');
            $table->dropForeign(['finalized_by']);
            $table->dropColumn([
                'scheduled_start_at',
                'scheduled_end_at',
                'snapshot_schedule_name',
                'snapshot_check_in_open_minutes',
                'snapshot_late_tolerance_minutes',
                'snapshot_early_leave_tolerance_minutes',
                'snapshot_evaluation_after_minutes',
                'total_temporary_out_minutes',
                'finalized_by',
            ]);
        });
        Schema::table('employee_attendance_sessions', function (Blueprint $table) {
            $table->foreign('employee_work_schedule_id', 'eas_work_sched_fk')
                ->references('id')
                ->on('employee_work_schedules')
                ->nullOnDelete();
        });

        Schema::table('employee_work_schedules', function (Blueprint $table) {
            $table->dropForeign(['employee_id']);
            $table->dropForeign(['assigned_by']);
            $table->dropColumn(['assigned_by', 'notes']);
        });
        Schema::table('employee_work_schedules', function (Blueprint $table) {
            $table->foreign('employee_id')
                ->references('id')
                ->on('employees')
                ->cascadeOnDelete();
        });

        Schema::table('work_schedules', function (Blueprint $table) {
            $table->dropColumn('early_leave_tolerance_minutes');
        });
    }
};

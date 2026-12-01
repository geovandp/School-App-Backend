<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('attendance_scheduler_logs', function (Blueprint $table) {
            $table->id();
            $table->enum('job_type', ['generate_sessions', 'finalize_sessions']);
            $table->date('target_date');
            $table->enum('status', ['running', 'completed', 'failed'])->default('running');
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('processed_count')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->unique(['job_type', 'target_date'], 'att_sched_log_job_date_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendance_scheduler_logs');
    }
};

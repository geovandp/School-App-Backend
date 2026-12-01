<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->enum('status', ['active', 'inactive', 'suspended', 'terminated'])
                ->default('active')
                ->after('employment_type');
            $table->text('status_reason')
                ->nullable()
                ->after('status');
            $table->timestamp('status_changed_at')
                ->nullable()
                ->after('status_reason');
            $table->foreignId('status_changed_by')
                ->nullable()
                ->after('status_changed_at')
                ->constrained('users')
                ->nullOnDelete();

            $table->index(['status', 'is_active'], 'emp_status_active_idx');
        });

        // Backfill status berdasarkan is_active dan termination_date yang ada
        DB::table('employees')
            ->where('is_active', false)
            ->whereNotNull('termination_date')
            ->update(['status' => 'terminated']);

        DB::table('employees')
            ->where('is_active', false)
            ->whereNull('termination_date')
            ->update(['status' => 'inactive']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropIndex('emp_status_active_idx');
            $table->dropForeign(['status_changed_by']);
            $table->dropColumn([
                'status',
                'status_reason',
                'status_changed_at',
                'status_changed_by',
            ]);
        });
    }
};

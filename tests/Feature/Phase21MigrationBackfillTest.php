<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Phase21MigrationBackfillTest extends TestCase
{
    public function test_phase_21_backfill_migrates_existing_data_and_rolls_back_cleanly(): void
    {
        // Mulai dari schema kosong di SQLite :memory:, lalu migrate sampai sebelum Phase 2.1
        DB::purge('sqlite');
        Artisan::call('migrate:fresh');
        Artisan::call('migrate:rollback', ['--step' => 7]);

        $this->assertFalse(Schema::hasTable('positions'));
        $this->assertTrue(Schema::hasColumn('employees', 'employment_status'));
        $this->assertTrue(Schema::hasColumn('employee_attendance_events', 'discrepancy_id'));

        $now = now();
        $profileId = DB::table('user_profiles')->insertGetId([
            'full_name' => 'Guru Lama',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $userId = DB::table('users')->insertGetId([
            'profile_id' => $profileId,
            'email' => 'gurulama@school.test',
            'password' => bcrypt('password'),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Teacher lama tanpa employee_id
        $legacyTeacherId = DB::table('teachers')->insertGetId([
            'profile_id' => $profileId,
            'user_id' => $userId,
            'nip' => '197501012000011001',
            'employment_status' => 'permanent',
            'hire_date' => '2000-01-01',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Teacher yatim tanpa user_id/profile_id -> tidak boleh difabrikasi
        $orphanTeacherId = DB::table('teachers')->insertGetId([
            'profile_id' => null,
            'user_id' => null,
            'nip' => '197501012000011099',
            'employment_status' => 'contract',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Employee lama + work schedule + session (termasuk shift lintas hari & tanpa waktu)
        $empProfileId = DB::table('user_profiles')->insertGetId([
            'full_name' => 'Satpam Malam',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $empUserId = DB::table('users')->insertGetId([
            'profile_id' => $empProfileId,
            'email' => 'satpam@school.test',
            'password' => bcrypt('password'),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $empId = DB::table('employees')->insertGetId([
            'user_id' => $empUserId,
            'employee_number' => 'EMP-SEC-01',
            'employment_status' => 'contract',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $wsId = DB::table('work_schedules')->insertGetId([
            'name' => 'Shift Malam',
            'start_time' => '22:00:00',
            'end_time' => '06:00:00',
            'check_in_open_minutes' => 30,
            'late_tolerance_minutes' => 10,
            'evaluation_after_minutes' => 90,
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $ewsId = DB::table('employee_work_schedules')->insertGetId([
            'employee_id' => $empId,
            'work_schedule_id' => $wsId,
            'effective_from' => '2026-01-01',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $sessionNightId = DB::table('employee_attendance_sessions')->insertGetId([
            'employee_id' => $empId,
            'employee_work_schedule_id' => $ewsId,
            'attendance_date' => '2026-11-29',
            'session_state' => 'open',
            'attendance_status' => 'A',
            'snapshot_start_time' => '22:00:00',
            'snapshot_end_time' => '06:00:00',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $sessionNoTimeId = DB::table('employee_attendance_sessions')->insertGetId([
            'employee_id' => $empId,
            'employee_work_schedule_id' => null,
            'attendance_date' => '2026-11-30',
            'session_state' => 'open',
            'attendance_status' => 'A',
            'snapshot_start_time' => null,
            'snapshot_end_time' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Jalankan migration Phase 2.1
        Artisan::call('migrate');

        // Verifikasi backfill teacher -> employee
        $migratedTeacher = DB::table('teachers')->where('id', $legacyTeacherId)->first();
        $this->assertNotNull($migratedTeacher->employee_id);
        $migratedEmployee = DB::table('employees')->where('id', $migratedTeacher->employee_id)->first();
        $this->assertEquals($profileId, $migratedEmployee->profile_id);
        $this->assertEquals('197501012000011001', $migratedEmployee->nip);
        $this->assertEquals('permanent', $migratedEmployee->employment_type);
        $this->assertEquals('2000-01-01', $migratedEmployee->hire_date);

        // Teacher yatim tidak difabrikasi
        $orphanTeacher = DB::table('teachers')->where('id', $orphanTeacherId)->first();
        $this->assertNull($orphanTeacher->employee_id);

        // Verifikasi backfill employee lama
        $satpamEmp = DB::table('employees')->where('id', $empId)->first();
        $this->assertEquals($empProfileId, $satpamEmp->profile_id);
        $this->assertEquals('contract', $satpamEmp->employment_type);

        // Verifikasi backfill snapshot DATETIME (lintas hari & tanpa waktu)
        $nightSession = DB::table('employee_attendance_sessions')->where('id', $sessionNightId)->first();
        $this->assertEquals('2026-11-29 22:00:00', $nightSession->scheduled_start_at);
        $this->assertEquals('2026-11-30 06:00:00', $nightSession->scheduled_end_at);
        $this->assertEquals('Shift Malam', $nightSession->snapshot_schedule_name);
        $this->assertEquals(30, $nightSession->snapshot_check_in_open_minutes);
        $this->assertEquals(10, $nightSession->snapshot_late_tolerance_minutes);
        $this->assertEquals(90, $nightSession->snapshot_evaluation_after_minutes);

        $noTimeSession = DB::table('employee_attendance_sessions')->where('id', $sessionNoTimeId)->first();
        $this->assertNull($noTimeSession->scheduled_start_at);
        $this->assertNull($noTimeSession->scheduled_end_at);

        // Reset DB untuk test berikutnya
        Artisan::call('migrate:fresh');
    }
}

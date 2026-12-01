<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeePosition;
use App\Models\EmployeeWorkSchedule;
use App\Models\Position;
use App\Models\Role;
use App\Models\Teacher;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\WorkSchedule;
use App\Services\Employee\EmployeePositionService;
use App\Services\Employee\EmployeeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmployeeAndPositionTest extends TestCase
{
    use RefreshDatabase;

    private Role $adminRole;
    private Role $teacherRole;
    private Role $studentRole;
    private User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminRole = Role::create(['code' => 'admin', 'name' => 'Administrator']);
        $this->teacherRole = Role::create(['code' => 'teacher', 'name' => 'Guru']);
        $this->studentRole = Role::create(['code' => 'student', 'name' => 'Siswa']);

        $adminProfile = UserProfile::create(['full_name' => 'Admin HR']);
        $this->adminUser = User::create([
            'profile_id' => $adminProfile->id,
            'email' => 'hr.admin@school.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
        // Multi-role admin hanya di role_user (tanpa user_profiles.role_id / users.role_id)
        $this->adminUser->roles()->attach([$this->adminRole->id, $this->teacherRole->id]);
    }

    public function test_admin_can_crud_employee_with_and_without_login_account_and_teacher_profile(): void
    {
        Sanctum::actingAs($this->adminUser);

        // 1. Pegawai non-guru tanpa akun login (cukup user_profiles)
        $staffProfile = UserProfile::create([
            'full_name' => 'Pak Joko Satpam',
            'phone' => '08111111111',
        ]);

        $createStaffRes = $this->postJson('/api/v1/admin/employees', [
            'profile_id' => $staffProfile->id,
            'employee_number' => 'EMP-STF-001',
            'employment_type' => Employee::TYPE_CONTRACT,
            'hire_date' => '2026-01-05',
            'is_teacher' => false,
        ]);

        $createStaffRes->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.employee_number', 'EMP-STF-001')
            ->assertJsonPath('data.employment_type', 'contract')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.user_id', null)
            ->assertJsonPath('data.teacher', null);

        $staffId = $createStaffRes->json('data.id');

        // 2. Pegawai guru dengan akun login
        $teacherProfile = UserProfile::create(['full_name' => 'Ibu Sari, S.Pd']);
        $teacherUser = User::create([
            'profile_id' => $teacherProfile->id,
            'email' => 'sari.guru@school.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
        $teacherUser->roles()->attach($this->teacherRole->id);

        $createTeacherRes = $this->postJson('/api/v1/admin/employees', [
            'user_id' => $teacherUser->id,
            'employee_number' => 'EMP-GRU-001',
            'nip' => '198801012015012001',
            'employment_type' => Employee::TYPE_PERMANENT,
            'hire_date' => '2015-01-01',
            'is_teacher' => true,
            'teacher' => [
                'nuptk' => '1234567890123456',
            ],
        ]);

        $createTeacherRes->assertStatus(201)
            ->assertJsonPath('data.profile_id', $teacherProfile->id)
            ->assertJsonPath('data.user_id', $teacherUser->id)
            ->assertJsonPath('data.teacher.nuptk', '1234567890123456');

        $teacherEmpId = $createTeacherRes->json('data.id');

        // 3. List + filter is_teacher & search
        $listRes = $this->getJson('/api/v1/admin/employees?is_teacher=1&search=Sari');
        $listRes->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $teacherEmpId);

        // 4. Show & Update Employee
        $this->getJson("/api/v1/admin/employees/{$staffId}")
            ->assertStatus(200)
            ->assertJsonPath('data.profile.full_name', 'Pak Joko Satpam');

        $this->putJson("/api/v1/admin/employees/{$staffId}", [
            'employment_type' => Employee::TYPE_PERMANENT,
            'nip' => '199001012026011001',
        ])->assertStatus(200)
            ->assertJsonPath('data.employment_type', 'permanent')
            ->assertJsonPath('data.nip', '199001012026011001');

        // 5. Attach teacher profile belakangan
        $this->putJson("/api/v1/admin/employees/{$staffId}/teacher", [
            'nuptk' => '6543210987654321',
        ])->assertStatus(200)
            ->assertJsonPath('data.teacher.nuptk', '6543210987654321');
    }

    public function test_position_crud_multi_position_different_periods_and_anti_overlap(): void
    {
        Sanctum::actingAs($this->adminUser);

        $profile = UserProfile::create(['full_name' => 'Budi Multi Jabatan']);
        $employee = Employee::create([
            'profile_id' => $profile->id,
            'employee_number' => 'EMP-MP-01',
            'employment_type' => Employee::TYPE_PERMANENT,
            'hire_date' => '2020-01-01',
        ]);

        // 1. CRUD Position
        $pos1Res = $this->postJson('/api/v1/admin/positions', [
            'code' => 'wakasek_kurikulum',
            'name' => 'Wakil Kepala Sekolah Kurikulum',
            'category' => Position::CATEGORY_STRUCTURAL,
        ])->assertStatus(201);
        $pos1Id = $pos1Res->json('data.id');

        $pos2Res = $this->postJson('/api/v1/admin/positions', [
            'code' => 'kepala_lab_rpl',
            'name' => 'Kepala Laboratorium RPL',
            'category' => Position::CATEGORY_FUNCTIONAL,
        ])->assertStatus(201);
        $pos2Id = $pos2Res->json('data.id');

        $this->putJson("/api/v1/admin/positions/{$pos2Id}", [
            'description' => 'Mengelola lab RPL',
        ])->assertStatus(200)->assertJsonPath('data.description', 'Mengelola lab RPL');

        // 2. Multi-jabatan pada periode bersamaan (position_id berbeda -> DIIZINKAN)
        $assign1 = $this->postJson('/api/v1/admin/employee-positions', [
            'employee_id' => $employee->id,
            'position_id' => $pos1Id,
            'effective_from' => '2026-01-01',
            'effective_until' => '2026-06-30',
            'is_primary' => true,
            'decree_number' => 'SK-01/2026',
        ])->assertStatus(201)
            ->assertJsonPath('data.is_primary', true);

        $assign2 = $this->postJson('/api/v1/admin/employee-positions', [
            'employee_id' => $employee->id,
            'position_id' => $pos2Id,
            'effective_from' => '2026-02-01',
            'is_primary' => false,
        ])->assertStatus(201)
            ->assertJsonPath('data.is_primary', false);

        $this->getJson("/api/v1/admin/positions/{$pos1Id}")
            ->assertStatus(200)
            ->assertJsonPath('data.active_employees_count', 1);

        // 3. Penolakan periode jabatan yang overlap untuk position_id yang sama
        $this->postJson('/api/v1/admin/employee-positions', [
            'employee_id' => $employee->id,
            'position_id' => $pos1Id,
            'effective_from' => '2026-06-15',
            'effective_until' => '2026-12-31',
        ])->assertStatus(422);

        // 4. Penetapan jabatan sama dengan periode berbeda (non-overlapping -> DIIZINKAN)
        $this->postJson('/api/v1/admin/employee-positions', [
            'employee_id' => $employee->id,
            'position_id' => $pos1Id,
            'effective_from' => '2026-07-01',
            'effective_until' => '2026-12-31',
            'is_primary' => true,
        ])->assertStatus(201);

        // Assignment 1 sebelumnya otomatis tidak lagi primary karena ada primary baru aktif
        $this->assertFalse(EmployeePosition::findOrFail($assign1->json('data.id'))->is_primary);
        $this->assertCount(3, $employee->employeePositions);

        // 5. Tidak bisa assign ke master jabatan yang nonaktif
        $this->putJson("/api/v1/admin/positions/{$pos2Id}", ['is_active' => false])->assertStatus(200);
        $this->postJson('/api/v1/admin/employee-positions', [
            'employee_id' => $employee->id,
            'position_id' => $pos2Id,
            'effective_from' => '2027-01-01',
        ])->assertStatus(422);

        // End assignment2 tetap bisa dilakukan
        $this->postJson("/api/v1/admin/employee-positions/{$assign2->json('data.id')}/end", [
            'effective_until' => '2026-12-31',
        ])->assertStatus(200)->assertJsonPath('data.status', 'ended');
    }

    public function test_change_position_preserves_history_and_rolls_back_on_failure(): void
    {
        Sanctum::actingAs($this->adminUser);

        $profile = UserProfile::create(['full_name' => 'Siti Mutasi']);
        $employee = Employee::create([
            'profile_id' => $profile->id,
            'employee_number' => 'EMP-MUT-01',
            'employment_type' => Employee::TYPE_PERMANENT,
        ]);

        $posOld = Position::create([
            'code' => 'staff_tu',
            'name' => 'Staff TU',
            'category' => Position::CATEGORY_ADMINISTRATIVE,
            'is_active' => true,
        ]);
        $posNew = Position::create([
            'code' => 'kepala_tu',
            'name' => 'Kepala TU',
            'category' => Position::CATEGORY_STRUCTURAL,
            'is_active' => true,
        ]);
        $posInactive = Position::create([
            'code' => 'jabatan_nonaktif',
            'name' => 'Jabatan Nonaktif',
            'category' => Position::CATEGORY_SUPPORT,
            'is_active' => false,
        ]);

        $current = EmployeePosition::create([
            'employee_id' => $employee->id,
            'position_id' => $posOld->id,
            'effective_from' => '2026-01-01',
            'is_primary' => true,
            'status' => EmployeePosition::STATUS_ACTIVE,
        ]);

        // Gagal change ke jabatan nonaktif -> transaksi harus rollback (jabatan lama tetap active!)
        $this->postJson("/api/v1/admin/employee-positions/{$current->id}/change", [
            'position_id' => $posInactive->id,
            'effective_from' => '2026-07-01',
        ])->assertStatus(422);

        $current->refresh();
        $this->assertEquals(EmployeePosition::STATUS_ACTIVE, $current->status);
        $this->assertNull($current->effective_until);

        // Change sukses ke Kepala TU -> jabatan lama ended (2026-06-30), jabatan baru active (2026-07-01)
        $changeRes = $this->postJson("/api/v1/admin/employee-positions/{$current->id}/change", [
            'position_id' => $posNew->id,
            'effective_from' => '2026-07-01',
            'decree_number' => 'SK-MUT-01',
        ]);

        $changeRes->assertStatus(201)
            ->assertJsonPath('data.position_id', $posNew->id)
            ->assertJsonPath('data.effective_from', '2026-07-01')
            ->assertJsonPath('data.status', 'active');

        $current->refresh();
        $this->assertEquals(EmployeePosition::STATUS_ENDED, $current->status);
        $this->assertEquals('2026-06-30', $current->effective_until->format('Y-m-d'));

        // Riwayat jabatan tetap utuh (2 record)
        $this->getJson("/api/v1/admin/employees/{$employee->id}/positions")
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');
    }

    public function test_temporary_deactivation_and_suspension_do_not_end_positions_or_schedules(): void
    {
        Sanctum::actingAs($this->adminUser);

        $profile = UserProfile::create(['full_name' => 'Andi Cuti Panjang']);
        $employee = Employee::create([
            'profile_id' => $profile->id,
            'employee_number' => 'EMP-TMP-01',
            'employment_type' => Employee::TYPE_PERMANENT,
            'hire_date' => '2022-01-01',
        ]);

        $position = Position::create([
            'code' => 'guru_bk',
            'name' => 'Guru Bimbingan Konseling',
            'category' => Position::CATEGORY_FUNCTIONAL,
        ]);
        $empPos = EmployeePosition::create([
            'employee_id' => $employee->id,
            'position_id' => $position->id,
            'effective_from' => '2024-01-01',
            'is_primary' => true,
            'status' => EmployeePosition::STATUS_ACTIVE,
        ]);

        $ws = WorkSchedule::create([
            'name' => 'Reguler Staf',
            'start_time' => '07:00:00',
            'end_time' => '15:00:00',
        ]);
        $empWs = EmployeeWorkSchedule::create([
            'employee_id' => $employee->id,
            'work_schedule_id' => $ws->id,
            'effective_from' => '2024-01-01',
        ]);

        // 1. Penonaktifan sementara (inactive)
        $this->postJson("/api/v1/admin/employees/{$employee->id}/status", [
            'status' => Employee::STATUS_INACTIVE,
            'reason' => 'Tugas belajar selama 1 semester',
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'inactive')
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.termination_date', null);

        $empPos->refresh();
        $empWs->refresh();
        $this->assertEquals(EmployeePosition::STATUS_ACTIVE, $empPos->status);
        $this->assertNull($empPos->effective_until);
        $this->assertNull($empWs->effective_until);

        // 2. Penangguhan (suspended)
        $this->postJson("/api/v1/admin/employees/{$employee->id}/status", [
            'status' => Employee::STATUS_SUSPENDED,
            'reason' => 'Penangguhan administratif selama pemeriksaan',
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'suspended')
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.termination_date', null);

        $empPos->refresh();
        $empWs->refresh();
        $this->assertEquals(EmployeePosition::STATUS_ACTIVE, $empPos->status);
        $this->assertNull($empPos->effective_until);
        $this->assertNull($empWs->effective_until);

        // 3. Reaktivasi kembali ke active
        $this->postJson("/api/v1/admin/employees/{$employee->id}/status", [
            'status' => Employee::STATUS_ACTIVE,
            'reason' => 'Masa penangguhan selesai',
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.is_active', true);
    }

    public function test_termination_closes_active_positions_and_schedules_and_blocks_future_assignments(): void
    {
        Sanctum::actingAs($this->adminUser);

        $profile = UserProfile::create(['full_name' => 'Rudi Resign']);
        $employee = Employee::create([
            'profile_id' => $profile->id,
            'employee_number' => 'EMP-TRM-01',
            'employment_type' => Employee::TYPE_PERMANENT,
            'hire_date' => '2020-01-01',
        ]);

        $pos1 = Position::create(['code' => 'pustakawan', 'name' => 'Pustakawan', 'category' => Position::CATEGORY_SUPPORT]);
        $pos2 = Position::create(['code' => 'kepala_perpus', 'name' => 'Kepala Perpustakaan', 'category' => Position::CATEGORY_STRUCTURAL]);

        $activePos = EmployeePosition::create([
            'employee_id' => $employee->id,
            'position_id' => $pos1->id,
            'effective_from' => '2025-01-01',
            'is_primary' => true,
            'status' => EmployeePosition::STATUS_ACTIVE,
        ]);

        $futurePos = EmployeePosition::create([
            'employee_id' => $employee->id,
            'position_id' => $pos2->id,
            'effective_from' => '2026-12-01',
            'status' => EmployeePosition::STATUS_ACTIVE,
        ]);

        $ws = WorkSchedule::create(['name' => 'Shift Pagi', 'start_time' => '07:00:00', 'end_time' => '15:00:00']);
        $activeWs = EmployeeWorkSchedule::create([
            'employee_id' => $employee->id,
            'work_schedule_id' => $ws->id,
            'effective_from' => '2025-01-01',
        ]);

        // Terminasi per 2026-11-15
        $this->postJson("/api/v1/admin/employees/{$employee->id}/status", [
            'status' => Employee::STATUS_TERMINATED,
            'termination_date' => '2026-11-15',
            'reason' => 'Mengundurkan diri secara resmi',
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'terminated')
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.termination_date', '2026-11-15');

        $activePos->refresh();
        $futurePos->refresh();
        $activeWs->refresh();

        // Jabatan & jadwal aktif ditutup per termination_date; jabatan masa depan dibatalkan; riwayat tetap tersimpan
        $this->assertEquals(EmployeePosition::STATUS_ENDED, $activePos->status);
        $this->assertEquals('2026-11-15', $activePos->effective_until->format('Y-m-d'));
        $this->assertEquals(EmployeePosition::STATUS_CANCELLED, $futurePos->status);
        $this->assertEquals('2026-11-15', $activeWs->effective_until->format('Y-m-d'));

        // Tidak dapat direaktivasi langsung atau diberi jabatan baru
        $this->postJson("/api/v1/admin/employees/{$employee->id}/status", [
            'status' => Employee::STATUS_ACTIVE,
            'reason' => 'Coba aktifkan kembali',
        ])->assertStatus(422);

        $this->postJson('/api/v1/admin/employee-positions', [
            'employee_id' => $employee->id,
            'position_id' => $pos1->id,
            'effective_from' => '2026-12-01',
        ])->assertStatus(422);
    }

    public function test_orphan_user_and_invalid_identity_relations_are_rejected_without_fabricating_data(): void
    {
        Sanctum::actingAs($this->adminUser);

        // 1. User tanpa user_profiles ditolak
        $orphanUser = User::create([
            'profile_id' => null,
            'email' => 'noprofile@school.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);

        $this->postJson('/api/v1/admin/employees', [
            'user_id' => $orphanUser->id,
            'employee_number' => 'EMP-ORPHAN-01',
            'employment_type' => Employee::TYPE_CONTRACT,
        ])->assertStatus(422);

        $this->assertDatabaseCount('user_profiles', 1); // Hanya adminProfile, tidak ada profil fiktif

        // 2. profile_id dan user_id milik individu berbeda ditolak
        $profileA = UserProfile::create(['full_name' => 'Orang A']);
        $profileB = UserProfile::create(['full_name' => 'Orang B']);
        $userA = User::create([
            'profile_id' => $profileA->id,
            'email' => 'a@school.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);

        $this->postJson('/api/v1/admin/employees', [
            'profile_id' => $profileB->id,
            'user_id' => $userA->id,
            'employee_number' => 'EMP-MISMATCH-01',
            'employment_type' => Employee::TYPE_CONTRACT,
        ])->assertStatus(422);

        // 3. Rollback transaction ketika createEmployee gagal di tahap Teacher (nuptk / teacher konflik)
        $orphanTeacher = Teacher::create([
            'profile_id' => $profileA->id,
            'user_id' => $userA->id,
            'nuptk' => '9999888877776666',
        ]);
        $this->assertNull($orphanTeacher->employee_id);

        try {
            app(EmployeeService::class)->createEmployee([
                'profile_id' => $profileA->id,
                'employee_number' => 'EMP-ROLLBACK-01',
                'employment_type' => Employee::TYPE_PERMANENT,
                'is_teacher' => true,
                'teacher' => ['nuptk' => '9999888877776666'],
            ], $this->adminUser);
            $this->fail('Seharusnya melempar InvalidArgumentException karena konflik teacher.');
        } catch (InvalidArgumentException) {
            // Expected
        }

        // Pastikan Employee tidak ikut tersimpan setelah transaksi gagal
        $this->assertDatabaseMissing('employees', ['employee_number' => 'EMP-ROLLBACK-01']);
    }

    public function test_authorization_and_input_validation_on_employee_and_position_endpoints(): void
    {
        $staffProfile = UserProfile::create(['full_name' => 'Staff Biasa']);
        $staffUser = User::create([
            'profile_id' => $staffProfile->id,
            'email' => 'staff@school.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
        $staffUser->roles()->attach($this->teacherRole->id);

        $staffEmployee = Employee::create([
            'profile_id' => $staffProfile->id,
            'user_id' => $staffUser->id,
            'employee_number' => 'EMP-AUTH-01',
            'employment_type' => Employee::TYPE_CONTRACT,
        ]);

        $studentUser = User::create([
            'email' => 'student@school.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
        $studentUser->roles()->attach($this->studentRole->id);

        // Unauthenticated -> 401
        $this->getJson('/api/v1/admin/employees')->assertStatus(401);
        $this->getJson('/api/v1/employee/profile')->assertStatus(401);

        // Non-admin -> 403 pada endpoint admin
        Sanctum::actingAs($staffUser);
        $this->getJson('/api/v1/admin/employees')->assertStatus(403);
        $this->postJson('/api/v1/admin/positions', [
            'code' => 'test_pos',
            'name' => 'Test',
            'category' => 'support',
        ])->assertStatus(403);

        // Pegawai bisa melihat profil miliknya sendiri
        $this->getJson('/api/v1/employee/profile')
            ->assertStatus(200)
            ->assertJsonPath('data.id', $staffEmployee->id);

        // Non-pegawai (siswa) ditolak 403 di /employee/profile
        Sanctum::actingAs($studentUser);
        $this->getJson('/api/v1/employee/profile')->assertStatus(403);

        // Admin input validation -> 422
        Sanctum::actingAs($this->adminUser);
        $this->postJson('/api/v1/admin/employees', [])->assertStatus(422)
            ->assertJsonValidationErrors(['profile_id', 'user_id', 'employee_number', 'employment_type']);

        $this->postJson("/api/v1/admin/employees/{$staffEmployee->id}/status", [
            'status' => Employee::STATUS_TERMINATED,
            'reason' => 'Resign',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['termination_date']);
    }
}

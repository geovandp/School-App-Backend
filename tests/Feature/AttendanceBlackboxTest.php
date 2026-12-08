<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeAttendanceAdjustment;
use App\Models\EmployeeAttendanceEvent;
use App\Models\EmployeeAttendanceRequest;
use App\Models\EmployeeAttendanceSession;
use App\Models\EmployeeAttendanceStatusHistory;
use App\Models\EmployeeAttendanceViolation;
use App\Models\Role;
use App\Models\SchoolCalendarDay;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\WorkSchedule;
use App\Services\Attendance\AttendanceEvaluationService;
use App\Services\Attendance\AttendanceSessionService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class AttendanceBlackboxTest extends TestCase
{
    use RefreshDatabase;

    private Role $adminRole;
    private Role $staffRole;
    private User $adminUser;
    private User $employeeUser;
    private Employee $employee;
    private WorkSchedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminRole = Role::create(['code' => 'admin', 'name' => 'Administrator']);
        $this->staffRole = Role::create(['code' => 'employee', 'name' => 'Pegawai']);

        $adminProfile = UserProfile::create(['full_name' => 'Admin Presensi']);
        $this->adminUser = User::create([
            'profile_id' => $adminProfile->id,
            'email' => 'admin.att@school.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
        $this->adminUser->roles()->attach($this->adminRole->id);

        $empProfile = UserProfile::create(['full_name' => 'Pegawai Uji']);
        $this->employeeUser = User::create([
            'profile_id' => $empProfile->id,
            'email' => 'pegawai.att@school.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
        $this->employeeUser->roles()->attach($this->staffRole->id);

        $this->employee = Employee::create([
            'profile_id' => $empProfile->id,
            'user_id' => $this->employeeUser->id,
            'employee_number' => 'EMP-BB-001',
            'employment_type' => Employee::TYPE_PERMANENT,
            'status' => Employee::STATUS_ACTIVE,
            'is_active' => true,
        ]);

        // Jadwal default: 08:00 - 16:00, open 60m (07:00), late tolerance 10m (08:10), early tolerance 0m, eval 120m (18:00)
        $this->schedule = WorkSchedule::create([
            'name' => 'Jadwal Standar 08-16',
            'start_time' => '08:00:00',
            'end_time' => '16:00:00',
            'check_in_open_minutes' => 60,
            'late_tolerance_minutes' => 10,
            'early_leave_tolerance_minutes' => 0,
            'evaluation_after_minutes' => 120,
            'is_active' => true,
        ]);

        for ($day = 1; $day <= 5; $day++) {
            $this->schedule->days()->create(['day_of_week' => $day]);
        }

        $this->employee->employeeWorkSchedules()->create([
            'work_schedule_id' => $this->schedule->id,
            'effective_from' => '2026-01-01',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createAnotherEmployee(string $code = 'EMP-BB-002', bool $assignSchedule = true): array
    {
        $profile = UserProfile::create(['full_name' => "Pegawai {$code}"]);
        $user = User::create([
            'profile_id' => $profile->id,
            'email' => strtolower($code) . '@school.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
        $user->roles()->attach($this->staffRole->id);

        $emp = Employee::create([
            'profile_id' => $profile->id,
            'user_id' => $user->id,
            'employee_number' => $code,
            'employment_type' => Employee::TYPE_CONTRACT,
            'status' => Employee::STATUS_ACTIVE,
            'is_active' => true,
        ]);

        if ($assignSchedule) {
            $emp->employeeWorkSchedules()->create([
                'work_schedule_id' => $this->schedule->id,
                'effective_from' => '2026-01-01',
            ]);
        }

        return [$user, $emp];
    }

    // =========================================================================
    // A. PEMBENTUKAN SESI (SES-01 .. SES-09)
    // =========================================================================

    public function test_ses_01_to_06_session_creation_rules_and_idempotency(): void
    {
        $sessionService = app(AttendanceSessionService::class);
        $monday = Carbon::parse('2026-12-07 07:30:00'); // Monday

        // SES-02: Employee tidak aktif (inactive / suspended / terminated) -> tidak dibuat
        [, $inactiveEmp] = $this->createAnotherEmployee('EMP-INACT-1');
        $inactiveEmp->update(['status' => Employee::STATUS_INACTIVE, 'status_reason' => 'Cuti nonaktif']);

        // SES-04: Hari kerja tanpa jadwal -> tidak dibuat
        [, $noScheduleEmp] = $this->createAnotherEmployee('EMP-NOSCH-1', false);

        // SES-01 & SES-05: Generate sesi pertama & kedua -> hanya 1 sesi untuk employee aktif
        $createdFirst = $sessionService->generateSessionsForDate($monday);
        $createdSecond = $sessionService->generateSessionsForDate($monday);

        $this->assertEquals(1, $createdFirst);
        $this->assertEquals(0, $createdSecond);
        $this->assertDatabaseHas('employee_attendance_sessions', [
            'employee_id' => $this->employee->id,
            'attendance_date' => '2026-12-07 00:00:00',
            'scheduled_start_at' => '2026-12-07 08:00:00',
            'scheduled_end_at' => '2026-12-07 16:00:00',
            'snapshot_late_tolerance_minutes' => 10,
        ]);
        $this->assertDatabaseMissing('employee_attendance_sessions', ['employee_id' => $inactiveEmp->id]);
        $this->assertDatabaseMissing('employee_attendance_sessions', ['employee_id' => $noScheduleEmp->id]);

        // SES-06: Dua panggilan getOrCreateSessionForDate pada employee & tanggal sama -> tetap 1 sesi
        $s1 = $sessionService->getOrCreateSessionForDate($this->employee, $monday);
        $s2 = $sessionService->getOrCreateSessionForDate($this->employee, $monday);
        $this->assertEquals($s1->id, $s2->id);
        $this->assertEquals(1, EmployeeAttendanceSession::where('employee_id', $this->employee->id)->whereDate('attendance_date', '2026-12-07')->count());

        // SES-03: Hari libur nasional pada hari Senin terjadwal -> sesi tidak dibuat
        $holidayMonday = Carbon::parse('2026-12-14 07:30:00');
        SchoolCalendarDay::create([
            'calendar_date' => '2026-12-14',
            'day_type' => 'national_holiday',
            'is_working_day' => false,
            'description' => 'Hari Libur Uji',
        ]);
        $holidayCount = $sessionService->generateSessionsForDate($holidayMonday);
        $this->assertEquals(0, $holidayCount);
        $this->assertDatabaseMissing('employee_attendance_sessions', ['attendance_date' => '2026-12-14']);
    }

    public function test_ses_07_to_09_snapshot_immutability_overnight_shift_and_schedule_overlap_rejection(): void
    {
        $sessionService = app(AttendanceSessionService::class);

        // SES-07: Jadwal berubah setelah sesi dibuat -> snapshot lama tetap utuh
        $session = $sessionService->getOrCreateSessionForDate($this->employee, Carbon::parse('2026-12-07'));
        $this->schedule->update([
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'late_tolerance_minutes' => 5,
        ]);
        $session->refresh();
        $this->assertEquals('2026-12-07 08:00:00', $session->scheduled_start_at->toDateTimeString());
        $this->assertEquals('2026-12-07 16:00:00', $session->scheduled_end_at->toDateTimeString());
        $this->assertEquals(10, $session->snapshot_late_tolerance_minutes);

        // SES-08: Jadwal melewati tengah malam (22:00 - 06:00)
        [, $nightEmp] = $this->createAnotherEmployee('EMP-NIGHT-1', false);
        $nightSchedule = WorkSchedule::create([
            'name' => 'Shift Malam',
            'start_time' => '22:00:00',
            'end_time' => '06:00:00',
            'check_in_open_minutes' => 60,
            'late_tolerance_minutes' => 10,
            'evaluation_after_minutes' => 120,
            'is_active' => true,
        ]);
        for ($d = 1; $d <= 7; $d++) {
            $nightSchedule->days()->create(['day_of_week' => $d]);
        }
        $nightEmp->employeeWorkSchedules()->create([
            'work_schedule_id' => $nightSchedule->id,
            'effective_from' => '2026-01-01',
        ]);

        $nightSession = $sessionService->getOrCreateSessionForDate($nightEmp, Carbon::parse('2026-12-07'));
        $this->assertEquals('2026-12-07 22:00:00', $nightSession->scheduled_start_at->toDateTimeString());
        $this->assertEquals('2026-12-08 06:00:00', $nightSession->scheduled_end_at->toDateTimeString());

        // Uji juga alur check-in malam dan final check-out di hari kalender berikutnya (lintas tengah malam)
        Carbon::setTestNow('2026-12-07 22:05:00');
        $nightUser = $nightEmp->user;
        $this->actingAs($nightUser)->postJson('/api/v1/attendance/check-in', [
            'latitude' => -6.2088,
            'longitude' => 106.8456,
        ])->assertStatus(201);

        Carbon::setTestNow('2026-12-08 06:05:00');
        $this->actingAs($nightUser)->postJson('/api/v1/attendance/final-check-out', [
            'latitude' => -6.2088,
            'longitude' => 106.8456,
        ])->assertStatus(200);

        $nightSession->refresh();
        $this->assertEquals('closed', $nightSession->session_state);
        $this->assertEquals('H', $nightSession->attendance_status);
        $this->assertEquals(480, $nightSession->total_work_minutes);

        // SES-09: Assignment jadwal kerja bertumpang tindih ditolak (422)
        $this->actingAs($this->adminUser)->postJson('/api/v1/admin/employee-work-schedules', [
            'employee_ids' => [$this->employee->id],
            'work_schedule_id' => $nightSchedule->id,
            'effective_from' => '2026-06-01',
            'effective_until' => '2026-12-31',
        ])->assertStatus(422);
    }

    // =========================================================================
    // B. EVENT PRESENSI (EVT-01 .. EVT-18)
    // =========================================================================

    public function test_evt_01_to_06_check_in_windows_lateness_duplicates_and_closed_session(): void
    {
        // EVT-03: Check-in sebelum jendela dibuka (05:00 untuk jadwal 08:00, open 60m -> 07:00) -> ditolak
        Carbon::setTestNow('2026-12-07 05:00:00');
        $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/check-in', [
            'latitude' => -6.2088,
            'longitude' => 106.8456,
        ])->assertStatus(422);

        // EVT-01 & EVT-05: Check-in 07:55 (sesi dibuat on-demand, tepat waktu)
        Carbon::setTestNow('2026-12-07 07:55:00');
        $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/check-in', [
            'latitude' => -6.2088,
            'longitude' => 106.8456,
        ])->assertStatus(201);

        $this->assertDatabaseHas('employee_attendance_sessions', [
            'employee_id' => $this->employee->id,
            'attendance_date' => '2026-12-07 00:00:00',
            'attendance_status' => 'H',
            'late_minutes' => 0,
        ]);

        // EVT-04: Check-in dua kali -> ditolak
        $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/check-in', [
            'latitude' => -6.2088,
            'longitude' => 106.8456,
        ])->assertStatus(422);

        // EVT-02: Check-in terlambat (08:20, jadwal 08:00, toleransi 10m -> late_minutes = 10)
        [$user2, $emp2] = $this->createAnotherEmployee('EMP-LATE-01');
        Carbon::setTestNow('2026-12-07 08:20:00');
        $this->actingAs($user2)->postJson('/api/v1/attendance/check-in', [
            'latitude' => -6.2088,
            'longitude' => 106.8456,
        ])->assertStatus(201);

        $this->assertDatabaseHas('employee_attendance_sessions', [
            'employee_id' => $emp2->id,
            'attendance_date' => '2026-12-07 00:00:00',
            'attendance_status' => 'T',
            'late_minutes' => 10,
        ]);

        // EVT-06: Check-in pada sesi tertutup (session_state = closed) -> ditolak
        [$user3, $emp3] = $this->createAnotherEmployee('EMP-CLOSED-01');
        EmployeeAttendanceSession::create([
            'employee_id' => $emp3->id,
            'attendance_date' => '2026-12-07',
            'session_state' => EmployeeAttendanceSession::STATE_CLOSED,
            'attendance_status' => EmployeeAttendanceSession::STATUS_IZIN,
            'scheduled_start_at' => '2026-12-07 08:00:00',
            'scheduled_end_at' => '2026-12-07 16:00:00',
        ]);
        Carbon::setTestNow('2026-12-07 08:00:00');
        $this->actingAs($user3)->postJson('/api/v1/attendance/check-in', [
            'latitude' => -6.2088,
            'longitude' => 106.8456,
        ])->assertStatus(422);

        // EVT-05 (tanpa jadwal): Employee tanpa jadwal kerja -> ditolak
        [$noSchUser] = $this->createAnotherEmployee('EMP-NOEVT-01', false);
        $this->actingAs($noSchUser)->postJson('/api/v1/attendance/check-in', [
            'latitude' => -6.2088,
            'longitude' => 106.8456,
        ])->assertStatus(422);
    }

    public function test_evt_07_to_18_temporary_exit_final_checkout_early_leave_invalid_events_and_server_time(): void
    {
        // EVT-08 & EVT-11: Keluar sementara / kembali masuk tanpa check-in -> ditolak
        Carbon::setTestNow('2026-12-07 08:00:00');
        $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/temporary-check-out', [
            'latitude' => -6.2088,
            'longitude' => 106.8456,
            'reason' => 'Belum check-in',
        ])->assertStatus(422);

        $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/return-check-in', [
            'latitude' => -6.2088,
            'longitude' => 106.8456,
        ])->assertStatus(422);

        // EVT-18: Client mengirim waktu palsu -> waktu server tetap menjadi acuan
        Carbon::setTestNow('2026-12-07 08:00:00');
        $checkInRes = $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/check-in', [
            'latitude' => -6.2088,
            'longitude' => 106.8456,
            'event_at' => '2026-12-07 06:00:00',
            'timestamp' => '2026-12-07 06:00:00',
        ])->assertStatus(201);
        $this->assertSame(
            '2026-12-07 08:00:00',
            Carbon::parse($checkInRes->json('data.event_at'))->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s')
        );

        // EVT-07 & EVT-09: Keluar sementara normal (10:00), lalu keluar sementara dua kali -> ditolak
        Carbon::setTestNow('2026-12-07 10:00:00');
        $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/temporary-check-out', [
            'latitude' => -6.2088,
            'longitude' => 106.8456,
            'reason' => 'Urusan bank sekolah',
        ])->assertStatus(200);

        $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/temporary-check-out', [
            'latitude' => -6.2088,
            'longitude' => 106.8456,
            'reason' => 'Keluar lagi',
        ])->assertStatus(422);

        // EVT-14: Final check-out saat masih keluar sementara -> ditolak
        $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/final-check-out', [
            'latitude' => -6.2088,
            'longitude' => 106.8456,
        ])->assertStatus(422);

        // EVT-10: Kembali masuk normal setelah 30 menit (10:30)
        Carbon::setTestNow('2026-12-07 10:30:00');
        $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/return-check-in', [
            'latitude' => -6.2088,
            'longitude' => 106.8456,
        ])->assertStatus(200);

        // EVT-12, EVT-16, EVT-13: Final check-out normal (16:00 -> 480m - 30m = 450m), lalu ulang -> ditolak
        Carbon::setTestNow('2026-12-07 16:00:00');
        $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/final-check-out', [
            'latitude' => -6.2088,
            'longitude' => 106.8456,
        ])->assertStatus(200);

        $this->assertDatabaseHas('employee_attendance_sessions', [
            'employee_id' => $this->employee->id,
            'attendance_date' => '2026-12-07 00:00:00',
            'session_state' => 'closed',
            'attendance_status' => 'H',
            'total_temporary_out_minutes' => 30,
            'total_work_minutes' => 450,
        ]);

        $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/final-check-out', [
            'latitude' => -6.2088,
            'longitude' => 106.8456,
        ])->assertStatus(422);

        // EVT-15: Pulang lebih awal sebelum batas toleransi (toleransi pulang 10m -> batas 15:50, pulang 15:20 -> early_leave = 30m)
        $this->schedule->update(['early_leave_tolerance_minutes' => 10]);
        [$earlyUser, $earlyEmp] = $this->createAnotherEmployee('EMP-EARLY-01');
        Carbon::setTestNow('2026-12-07 08:00:00');
        $this->actingAs($earlyUser)->postJson('/api/v1/attendance/check-in', [
            'latitude' => -6.2088,
            'longitude' => 106.8456,
        ])->assertStatus(201);

        Carbon::setTestNow('2026-12-07 15:20:00');
        $this->actingAs($earlyUser)->postJson('/api/v1/attendance/final-check-out', [
            'latitude' => -6.2088,
            'longitude' => 106.8456,
        ])->assertStatus(200);

        $this->assertDatabaseHas('employee_attendance_sessions', [
            'employee_id' => $earlyEmp->id,
            'attendance_date' => '2026-12-07 00:00:00',
            'attendance_status' => 'PC',
            'early_leave_minutes' => 30,
        ]);

        // EVT-17: Event invalid (is_valid=false) tidak dipakai untuk evaluasi / validasi check-in
        [$invUser, $invEmp] = $this->createAnotherEmployee('EMP-INV-01');
        $invSession = app(AttendanceSessionService::class)->getOrCreateSessionForDate($invEmp, Carbon::parse('2026-12-07'));
        EmployeeAttendanceEvent::create([
            'attendance_session_id' => $invSession->id,
            'event_type' => EmployeeAttendanceEvent::TYPE_CHECK_IN,
            'event_at' => '2026-12-07 08:00:00',
            'event_source' => EmployeeAttendanceEvent::SOURCE_WEB,
            'is_valid' => false,
            'invalidated_at' => now(),
        ]);
        Carbon::setTestNow('2026-12-07 19:00:00');
        app(AttendanceEvaluationService::class)->finalizeDateAttendance('2026-12-07', $this->adminUser);
        $this->assertDatabaseHas('employee_attendance_sessions', [
            'id' => $invSession->id,
            'attendance_status' => 'A', // Karena check-in invalid tidak dihitung
        ]);
    }

    // =========================================================================
    // C. REQUEST DAN APPROVAL (REQ-01 .. REQ-11)
    // =========================================================================

    public function test_req_01_to_11_request_lifecycle_multiday_authorization_and_cancellation(): void
    {
        // REQ-02: end_at sebelum start_at -> validasi gagal (422)
        $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/requests', [
            'request_type' => 'izin',
            'start_at' => '2026-12-08 08:00:00',
            'end_at' => '2026-12-07 16:00:00',
            'reason' => 'Rentang salah',
        ])->assertStatus(422);

        // Siapkan hari libur di tengah rentang multi-hari (Senin 7 kerja, Selasa 8 libur, Rabu 9 kerja)
        SchoolCalendarDay::create([
            'calendar_date' => '2026-12-08',
            'day_type' => 'national_holiday',
            'is_working_day' => false,
            'description' => 'Libur di Tengah Cuti',
        ]);

        // REQ-01 & REQ-04 & REQ-05: Ajukan izin beberapa hari (7 - 9 Des) -> pending, sesi belum jadi I
        $reqRes = $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/requests', [
            'request_type' => 'izin',
            'start_at' => '2026-12-07 08:00:00',
            'end_at' => '2026-12-09 16:00:00',
            'reason' => 'Keperluan keluarga di luar kota',
        ])->assertStatus(201)
            ->assertJsonPath('data.request_status', 'pending');

        $reqId = $reqRes->json('data.id');
        $this->assertDatabaseMissing('employee_attendance_sessions', [
            'employee_id' => $this->employee->id,
            'attendance_status' => 'I',
        ]);

        // REQ-03: Pengajuan bertabrakan -> ditolak (422)
        $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/requests', [
            'request_type' => 'sakit',
            'start_at' => '2026-12-08 08:00:00',
            'end_at' => '2026-12-10 16:00:00',
            'reason' => 'Bentrok dengan izin pending',
        ])->assertStatus(422);

        // REQ-10: Employee lain mengakses request milik employee ini -> 404
        [$otherUser] = $this->createAnotherEmployee('EMP-OTHER-REQ');
        $this->actingAs($otherUser)->getJson("/api/v1/attendance/requests/{$reqId}")->assertStatus(404);

        // REQ-11: User non-admin mencoba approve -> 403
        $this->actingAs($otherUser)->postJson("/api/v1/admin/attendance-approvals/{$reqId}/approve")->assertStatus(403);

        // REQ-06: Admin berwenang menyetujui -> approved, hanya hari kerja (7 & 9 Des) yang terhubung ke sesi
        $this->actingAs($this->adminUser)->postJson("/api/v1/admin/attendance-approvals/{$reqId}/approve", [
            'approval_note' => 'Disetujui kepala sekolah',
        ])->assertStatus(200)
            ->assertJsonPath('data.request_status', 'approved');

        $this->assertDatabaseHas('employee_attendance_sessions', [
            'employee_id' => $this->employee->id,
            'attendance_date' => '2026-12-07 00:00:00',
            'attendance_status' => 'I',
            'session_state' => 'closed',
        ]);
        $this->assertDatabaseMissing('employee_attendance_sessions', [
            'employee_id' => $this->employee->id,
            'attendance_date' => '2026-12-08 00:00:00',
        ]);
        $this->assertDatabaseHas('employee_attendance_sessions', [
            'employee_id' => $this->employee->id,
            'attendance_date' => '2026-12-09 00:00:00',
            'attendance_status' => 'I',
        ]);

        // REQ-09: Membatalkan pengajuan yang sudah approved -> ditolak (422)
        $this->actingAs($this->employeeUser)->postJson("/api/v1/attendance/requests/{$reqId}/cancel")
            ->assertStatus(422);

        // REQ-08: Pengajuan pending dibatalkan -> cancelled & cancelled_at terisi
        $cancelableRes = $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/requests', [
            'request_type' => 'cuti',
            'start_at' => '2026-12-10 08:00:00',
            'end_at' => '2026-12-10 16:00:00',
            'reason' => 'Cuti tahunan',
        ])->assertStatus(201);
        $cancelId = $cancelableRes->json('data.id');

        $this->actingAs($this->employeeUser)->postJson("/api/v1/attendance/requests/{$cancelId}/cancel")
            ->assertStatus(200)
            ->assertJsonPath('data.request_status', 'cancelled');
        $this->assertNotNull(EmployeeAttendanceRequest::findOrFail($cancelId)->cancelled_at);

        // REQ-07: Pengajuan ditolak oleh admin
        $rejectableRes = $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/requests', [
            'request_type' => 'cuti',
            'start_at' => '2026-12-11 08:00:00',
            'end_at' => '2026-12-11 16:00:00',
            'reason' => 'Cuti mendadak',
        ])->assertStatus(201);
        $rejectId = $rejectableRes->json('data.id');

        $this->actingAs($this->adminUser)->postJson("/api/v1/admin/attendance-approvals/{$rejectId}/reject", [
            'approval_note' => 'Sedang masa ujian sekolah',
        ])->assertStatus(200)
            ->assertJsonPath('data.request_status', 'rejected');
    }

    // =========================================================================
    // D. EVALUASI STATUS (EVA-01 .. EVA-12)
    // =========================================================================

    public function test_eva_01_to_11_evaluation_cutoff_idempotency_requests_snapshots_and_override(): void
    {
        $sessionService = app(AttendanceSessionService::class);
        $evalService = app(AttendanceEvaluationService::class);
        $workDate = Carbon::parse('2026-12-07');

        // EVA-01: Tidak check-in & tidak ada request approved
        $sAlpha = $sessionService->getOrCreateSessionForDate($this->employee, $workDate);

        // EVA-02: Check-in tanpa check-out
        [$uTap, $eTap] = $this->createAnotherEmployee('EMP-TAP-1');
        Carbon::setTestNow('2026-12-07 08:00:00');
        $this->actingAs($uTap)->postJson('/api/v1/attendance/check-in', ['latitude' => -6.2088, 'longitude' => 106.8456])->assertStatus(201);
        $sTap = EmployeeAttendanceSession::where('employee_id', $eTap->id)->firstOrFail();

        // EVA-03: Hadir tepat waktu
        [$uHadir, $eHadir] = $this->createAnotherEmployee('EMP-HDR-1');
        Carbon::setTestNow('2026-12-07 07:55:00');
        $this->actingAs($uHadir)->postJson('/api/v1/attendance/check-in', ['latitude' => -6.2088, 'longitude' => 106.8456])->assertStatus(201);
        Carbon::setTestNow('2026-12-07 16:00:00');
        $this->actingAs($uHadir)->postJson('/api/v1/attendance/final-check-out', ['latitude' => -6.2088, 'longitude' => 106.8456])->assertStatus(200);
        $sHadir = EmployeeAttendanceSession::where('employee_id', $eHadir->id)->firstOrFail();

        // EVA-04: Hadir terlambat
        [$uLate, $eLate] = $this->createAnotherEmployee('EMP-LAT-1');
        Carbon::setTestNow('2026-12-07 08:25:00');
        $this->actingAs($uLate)->postJson('/api/v1/attendance/check-in', ['latitude' => -6.2088, 'longitude' => 106.8456])->assertStatus(201);
        Carbon::setTestNow('2026-12-07 16:00:00');
        $this->actingAs($uLate)->postJson('/api/v1/attendance/final-check-out', ['latitude' => -6.2088, 'longitude' => 106.8456])->assertStatus(200);
        $sLate = EmployeeAttendanceSession::where('employee_id', $eLate->id)->firstOrFail();

        // EVA-05: Izin penuh approved (Sakit)
        [$uSakit, $eSakit] = $this->createAnotherEmployee('EMP-SKT-1');
        $sSakit = $sessionService->getOrCreateSessionForDate($eSakit, $workDate);
        $reqSakit = EmployeeAttendanceRequest::create([
            'employee_id' => $eSakit->id,
            'request_type' => EmployeeAttendanceRequest::TYPE_SAKIT,
            'start_at' => '2026-12-07 08:00:00',
            'end_at' => '2026-12-07 16:00:00',
            'reason' => 'Demam',
            'request_status' => EmployeeAttendanceRequest::STATUS_APPROVED,
            'approved_by' => $this->adminUser->id,
            'approved_at' => now(),
        ]);
        $sSakit->requests()->attach($reqSakit->id);

        // EVA-06: Izin pending -> tidak mengubah hasil evaluasi (menjadi Alpha)
        [$uPending, $ePending] = $this->createAnotherEmployee('EMP-PND-1');
        $sPending = $sessionService->getOrCreateSessionForDate($ePending, $workDate);
        EmployeeAttendanceRequest::create([
            'employee_id' => $ePending->id,
            'request_type' => EmployeeAttendanceRequest::TYPE_IZIN,
            'start_at' => '2026-12-07 08:00:00',
            'end_at' => '2026-12-07 16:00:00',
            'reason' => 'Masih pending',
            'request_status' => EmployeeAttendanceRequest::STATUS_PENDING,
        ]);

        // EVA-07: Izin datang_terlambat approved -> fakta terlambat (late_minutes) tetap tersimpan, violation excused
        [$uLatePermit, $eLatePermit] = $this->createAnotherEmployee('EMP-LTP-1');
        $sLatePermit = $sessionService->getOrCreateSessionForDate($eLatePermit, $workDate);
        $reqLate = EmployeeAttendanceRequest::create([
            'employee_id' => $eLatePermit->id,
            'request_type' => EmployeeAttendanceRequest::TYPE_DATANG_TERLAMBAT,
            'start_at' => '2026-12-07 08:00:00',
            'end_at' => '2026-12-07 09:00:00',
            'reason' => 'Ban bocor di jalan',
            'request_status' => EmployeeAttendanceRequest::STATUS_APPROVED,
            'approved_by' => $this->adminUser->id,
            'approved_at' => now(),
        ]);
        $sLatePermit->requests()->attach($reqLate->id);
        Carbon::setTestNow('2026-12-07 08:25:00'); // terlambat 15m melewati toleransi 10m
        $this->actingAs($uLatePermit)->postJson('/api/v1/attendance/check-in', ['latitude' => -6.2088, 'longitude' => 106.8456])->assertStatus(201);
        Carbon::setTestNow('2026-12-07 16:00:00');
        $this->actingAs($uLatePermit)->postJson('/api/v1/attendance/final-check-out', ['latitude' => -6.2088, 'longitude' => 106.8456])->assertStatus(200);

        // EVA-11: Status override approved pada sesi belum finalized -> evaluasi tidak menimpa override
        [$uOverride, $eOverride] = $this->createAnotherEmployee('EMP-OVR-1');
        $sOverride = $sessionService->getOrCreateSessionForDate($eOverride, $workDate);
        $sOverride->update(['attendance_status' => EmployeeAttendanceSession::STATUS_DINAS_LUAR]);
        EmployeeAttendanceAdjustment::create([
            'attendance_session_id' => $sOverride->id,
            'adjustment_type' => EmployeeAttendanceAdjustment::TYPE_STATUS_OVERRIDE,
            'target_attendance_status' => EmployeeAttendanceSession::STATUS_DINAS_LUAR,
            'reason' => 'Tugas dinas mendadak',
            'requested_by' => $uOverride->id,
            'approved_by' => $this->adminUser->id,
            'approval_status' => EmployeeAttendanceAdjustment::STATUS_APPROVED,
            'approved_at' => now(),
        ]);

        // EVA-10: Master jadwal diubah sebelum evaluasi -> evaluasi tetap memakai snapshot sesi lama
        $this->schedule->update(['late_tolerance_minutes' => 60, 'evaluation_after_minutes' => 0]);

        // EVA-08: Evaluasi sebelum waktunya (17:30, batas snapshot evaluasi 16:00 + 120m = 18:00) -> tidak difinalisasi
        Carbon::setTestNow('2026-12-07 17:30:00');
        $earlyEval = $evalService->finalizeDateAttendance('2026-12-07', $this->adminUser);
        $this->assertEquals(0, $earlyEval['total_evaluated']);
        $this->assertGreaterThanOrEqual(7, $earlyEval['skipped_not_due']);
        $this->assertNull($sAlpha->fresh()->finalized_at);

        // Evaluasi tepat setelah cutoff (18:05)
        Carbon::setTestNow('2026-12-07 18:05:00');
        $eval1 = $evalService->finalizeDateAttendance('2026-12-07', $this->adminUser);
        $this->assertEquals(8, $eval1['total_evaluated']);

        $this->assertEquals('A', $sAlpha->fresh()->attendance_status);
        $this->assertEquals('TAP', $sTap->fresh()->attendance_status);
        $this->assertEquals('H', $sHadir->fresh()->attendance_status);
        $this->assertEquals('T', $sLate->fresh()->attendance_status);
        $this->assertEquals('S', $sSakit->fresh()->attendance_status);
        $this->assertEquals('A', $sPending->fresh()->attendance_status);
        $this->assertEquals('DL', $sOverride->fresh()->attendance_status);

        // EVA-07 verification: fakta terlambat tersimpan & violation excused
        $sLatePermit->refresh();
        $this->assertEquals(15, $sLatePermit->late_minutes);
        $this->assertDatabaseHas('employee_attendance_violations', [
            'attendance_session_id' => $sLatePermit->id,
            'violation_type' => EmployeeAttendanceViolation::TYPE_LATE,
            'review_status' => EmployeeAttendanceViolation::STATUS_EXCUSED,
        ]);

        // EVA-09: Evaluasi dua kali -> tidak ada histori/violation duplikat
        $histCountBefore = EmployeeAttendanceStatusHistory::count();
        $violCountBefore = EmployeeAttendanceViolation::count();
        $eval2 = $evalService->finalizeDateAttendance('2026-12-07', $this->adminUser);
        $this->assertEquals(0, $eval2['total_evaluated']);
        $this->assertEquals($histCountBefore, EmployeeAttendanceStatusHistory::count());
        $this->assertEquals($violCountBefore, EmployeeAttendanceViolation::count());
    }

    public function test_eva_12_night_shift_cross_midnight_evaluation(): void
    {
        [, $nightEmp] = $this->createAnotherEmployee('EMP-NGT-EVA', false);
        $nightSchedule = WorkSchedule::create([
            'name' => 'Shift Malam',
            'start_time' => '22:00:00',
            'end_time' => '06:00:00',
            'check_in_open_minutes' => 60,
            'late_tolerance_minutes' => 10,
            'evaluation_after_minutes' => 120,
            'is_active' => true,
        ]);
        for ($d = 1; $d <= 7; $d++) {
            $nightSchedule->days()->create(['day_of_week' => $d]);
        }
        $nightEmp->employeeWorkSchedules()->create([
            'work_schedule_id' => $nightSchedule->id,
            'effective_from' => '2026-01-01',
        ]);

        $session = app(AttendanceSessionService::class)->getOrCreateSessionForDate($nightEmp, Carbon::parse('2026-12-07'));
        $evalService = app(AttendanceEvaluationService::class);

        // Pada 2026-12-08 07:00 -> belum mencapai 06:00 + 120m (08:00), belum difinalisasi
        Carbon::setTestNow('2026-12-08 07:00:00');
        $resBefore = $evalService->finalizeDateAttendance('2026-12-07');
        $this->assertEquals(0, $resBefore['total_evaluated']);
        $this->assertNull($session->fresh()->finalized_at);

        // Pada 2026-12-08 08:05 -> melewati cutoff, difinalisasi menjadi A
        Carbon::setTestNow('2026-12-08 08:05:00');
        $resAfter = $evalService->finalizeDateAttendance('2026-12-07');
        $this->assertEquals(1, $resAfter['total_evaluated']);
        $this->assertEquals('A', $session->fresh()->attendance_status);
    }

    // =========================================================================
    // E. ADJUSTMENT DAN KEAMANAN (ADJ-01 .. ADJ-10)
    // =========================================================================

    public function test_adj_01_to_10_adjustments_invalidation_security_and_immutability(): void
    {
        Carbon::setTestNow('2026-12-07 08:30:00'); // check-in telat 20m (batas 08:10)
        $checkInRes = $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/check-in', [
            'latitude' => -6.2088,
            'longitude' => 106.8456,
        ])->assertStatus(201);
        $oldCheckInId = $checkInRes->json('data.id');
        $session = EmployeeAttendanceSession::where('employee_id', $this->employee->id)->firstOrFail();

        Carbon::setTestNow('2026-12-07 16:00:00');
        $checkOutRes = $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/final-check-out', [
            'latitude' => -6.2088,
            'longitude' => 106.8456,
        ])->assertStatus(200);
        $checkOutId = $checkOutRes->json('data.id');

        // ADJ-01: Membuat adjustment correct_event (check-in sebenarnya 08:05 karena mesin error) -> pending
        $adjCreateRes = $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/adjustments', [
            'attendance_session_id' => $session->id,
            'original_event_id' => $oldCheckInId,
            'adjustment_type' => 'correct_event',
            'corrected_event_type' => 'check_in',
            'corrected_event_at' => '2026-12-07 08:05:00',
            'reason' => 'Kendala jaringan saat check-in pagi',
        ])->assertStatus(201)
            ->assertJsonPath('data.approval_status', 'pending');
        $adjId = $adjCreateRes->json('data.id');

        // ADJ-07: Employee lain mencoba melihat adjustment ini -> 404
        [$otherUser] = $this->createAnotherEmployee('EMP-ADJ-OTHER');
        $this->actingAs($otherUser)->getJson("/api/v1/attendance/adjustments/{$adjId}")->assertStatus(404);

        // ADJ-08: Non-admin mencoba approve/reject adjustment -> 403
        $this->actingAs($otherUser)->postJson("/api/v1/admin/attendance-adjustments/{$adjId}/approve")->assertStatus(403);

        // ADJ-03: Admin menyetujui koreksi event -> event lama invalid, event baru aktif, status jadi H
        $approveRes = $this->actingAs($this->adminUser)->postJson("/api/v1/admin/attendance-adjustments/{$adjId}/approve", [
            'approval_note' => 'Bukti valid',
        ])->assertStatus(200)
            ->assertJsonPath('data.approval_status', 'approved');

        $newEventId = $approveRes->json('data.created_event_id');
        $this->assertNotNull($newEventId);
        $this->assertFalse(EmployeeAttendanceEvent::findOrFail($oldCheckInId)->is_valid);
        $this->assertTrue(EmployeeAttendanceEvent::findOrFail($newEventId)->is_valid);
        $this->assertEquals('H', $session->fresh()->attendance_status);
        $this->assertEquals(0, $session->fresh()->late_minutes);

        // ADJ-09: Adjustment disetujui dua kali -> ditolak (422), tidak ada duplikasi
        $eventCount = EmployeeAttendanceEvent::count();
        $this->actingAs($this->adminUser)->postJson("/api/v1/admin/attendance-adjustments/{$adjId}/approve")
            ->assertStatus(422);
        $this->assertEquals($eventCount, EmployeeAttendanceEvent::count());

        // ADJ-06: Mencoba mengoreksi event yang sudah invalid -> ditolak (422)
        $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/adjustments', [
            'attendance_session_id' => $session->id,
            'original_event_id' => $oldCheckInId,
            'adjustment_type' => 'correct_event',
            'corrected_event_type' => 'check_in',
            'corrected_event_at' => '2026-12-07 07:55:00',
            'reason' => 'Coba koreksi ulang event invalid',
        ])->assertStatus(422);

        // ADJ-02: Menolak adjustment -> data presensi tidak berubah
        $rejectAdjRes = $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/adjustments', [
            'attendance_session_id' => $session->id,
            'original_event_id' => $checkOutId,
            'adjustment_type' => 'cancel_invalid_event',
            'reason' => 'Salah tap pulang',
        ])->assertStatus(201);
        $rejectAdjId = $rejectAdjRes->json('data.id');

        $this->actingAs($this->adminUser)->postJson("/api/v1/admin/attendance-adjustments/{$rejectAdjId}/reject", [
            'approval_note' => 'Tap pulang sudah valid',
        ])->assertStatus(200)
            ->assertJsonPath('data.approval_status', 'rejected');
        $this->assertTrue(EmployeeAttendanceEvent::findOrFail($checkOutId)->is_valid);

        // ADJ-04: Membatalkan event (cancel_invalid_event) -> event menjadi invalid & sesi dihitung ulang
        $cancelAdjRes = $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/adjustments', [
            'attendance_session_id' => $session->id,
            'original_event_id' => $checkOutId,
            'adjustment_type' => 'cancel_invalid_event',
            'reason' => 'Tap pulang dilakukan tidak sengaja',
        ])->assertStatus(201);
        $this->actingAs($this->adminUser)->postJson("/api/v1/admin/attendance-adjustments/{$cancelAdjRes->json('data.id')}/approve")
            ->assertStatus(200);
        $this->assertFalse(EmployeeAttendanceEvent::findOrFail($checkOutId)->is_valid);
        $this->assertNull($session->fresh()->last_check_out_at);

        // ADJ-05: Override status (status_override) -> status berubah & histori tercatat
        $ovrAdjRes = $this->actingAs($this->employeeUser)->postJson('/api/v1/attendance/adjustments', [
            'attendance_session_id' => $session->id,
            'adjustment_type' => 'status_override',
            'target_attendance_status' => 'DL',
            'reason' => 'Penugasan dinas luar mendadak',
        ])->assertStatus(201);
        $this->actingAs($this->adminUser)->postJson("/api/v1/admin/attendance-adjustments/{$ovrAdjRes->json('data.id')}/approve")
            ->assertStatus(200);
        $this->assertEquals('DL', $session->fresh()->attendance_status);
        $this->assertDatabaseHas('employee_attendance_status_histories', [
            'attendance_session_id' => $session->id,
            'new_status' => 'DL',
            'change_source' => EmployeeAttendanceStatusHistory::SOURCE_ADJUSTMENT,
        ]);

        // ADJ-10: Menghapus event historis ditolak (Eloquent LogicException & DB restrictOnDelete)
        $blockedModelDelete = false;
        try {
            EmployeeAttendanceEvent::findOrFail($newEventId)->delete();
        } catch (LogicException) {
            $blockedModelDelete = true;
        }
        $this->assertTrue($blockedModelDelete);

        $this->expectException(QueryException::class);
        DB::table('employee_attendance_sessions')->where('id', $session->id)->delete();
    }

    public function test_recap_endpoints_use_sql_aggregation_accurately(): void
    {
        $sessionService = app(AttendanceSessionService::class);
        $s1 = $sessionService->getOrCreateSessionForDate($this->employee, Carbon::parse('2026-12-07'));
        $s1->update([
            'attendance_status' => EmployeeAttendanceSession::STATUS_HADIR,
            'total_temporary_out_minutes' => 15,
            'total_work_minutes' => 465,
        ]);

        $s2 = $sessionService->getOrCreateSessionForDate($this->employee, Carbon::parse('2026-12-08'));
        $s2->update([
            'attendance_status' => EmployeeAttendanceSession::STATUS_TERLAMBAT,
            'late_minutes' => 10,
            'total_work_minutes' => 460,
        ]);

        $this->actingAs($this->employeeUser)->getJson('/api/v1/attendance/recap?month=12&year=2026')
            ->assertStatus(200)
            ->assertJsonPath('data.total_days', 2)
            ->assertJsonPath('data.hadir', 1)
            ->assertJsonPath('data.terlambat', 1)
            ->assertJsonPath('data.total_late_minutes', 10)
            ->assertJsonPath('data.total_temporary_out_minutes', 15)
            ->assertJsonPath('data.total_work_minutes', 925);

        $this->actingAs($this->adminUser)->getJson('/api/v1/admin/attendance/recap?start_date=2026-12-01&end_date=2026-12-31')
            ->assertStatus(200)
            ->assertJsonPath('data.0.employee_id', $this->employee->id)
            ->assertJsonPath('data.0.hadir', 1)
            ->assertJsonPath('data.0.terlambat', 1)
            ->assertJsonPath('data.0.total_work_minutes', 925);
    }
}

<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Assignment;
use App\Models\AssignmentRecipient;
use App\Models\AttendanceSchedulerLog;
use App\Models\Classroom;
use App\Models\Course;
use App\Models\Employee;
use App\Models\EmployeeAttendanceAdjustment;
use App\Models\EmployeeAttendanceEvent;
use App\Models\EmployeeAttendanceRequest;
use App\Models\EmployeeAttendanceSession;
use App\Models\EmployeeAttendanceStatusHistory;
use App\Models\EmployeeAttendanceViolation;
use App\Models\EmployeePosition;
use App\Models\EmployeeWorkSchedule;
use App\Models\GradeLevel;
use App\Models\Major;
use App\Models\Position;
use App\Models\Role;
use App\Models\Student;
use App\Models\Submission;
use App\Models\SubmissionReview;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\WorkSchedule;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

class Phase21SchemaAndModelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_remains_compatible(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseHas('users', ['email' => 'admin@gmail.com']);
        $this->assertDatabaseHas('users', ['email' => 'guru.aktif@sekolah.sch.id']);
        $this->assertDatabaseHas('employees', ['employee_number' => 'EMP-198505122010011002']);
    }

    public function test_employee_is_active_and_termination_date_consistency(): void
    {
        $profile = UserProfile::create(['full_name' => 'Pegawai Non Akun']);

        // Pegawai aktif tanpa termination_date -> valid
        $employee = Employee::create([
            'profile_id' => $profile->id,
            'employee_number' => 'EMP-NON-USER-01',
            'employment_type' => Employee::TYPE_CONTRACT,
            'hire_date' => '2026-01-10',
            'is_active' => true,
        ]);

        $this->assertTrue($employee->is_active);
        $this->assertNull($employee->user_id);
        $this->assertNull($employee->termination_date);

        // Pegawai aktif dengan termination_date -> ditolak
        $this->expectException(InvalidArgumentException::class);
        $employee->update([
            'status' => Employee::STATUS_ACTIVE,
            'termination_date' => '2026-12-01',
        ]);
    }

    public function test_inactive_employee_requires_termination_date_after_hire_date(): void
    {
        $profile = UserProfile::create(['full_name' => 'Pegawai Berhenti']);

        $caughtMissingDate = false;
        try {
            Employee::create([
                'profile_id' => $profile->id,
                'employee_number' => 'EMP-TERM-01',
                'employment_type' => Employee::TYPE_PERMANENT,
                'status' => Employee::STATUS_TERMINATED,
                'hire_date' => '2025-01-10',
            ]);
        } catch (InvalidArgumentException) {
            $caughtMissingDate = true;
        }
        $this->assertTrue($caughtMissingDate);

        $caughtBeforeHire = false;
        try {
            Employee::create([
                'profile_id' => $profile->id,
                'employee_number' => 'EMP-TERM-02',
                'employment_type' => Employee::TYPE_PERMANENT,
                'status' => Employee::STATUS_TERMINATED,
                'hire_date' => '2025-05-10',
                'termination_date' => '2025-05-01',
            ]);
        } catch (InvalidArgumentException) {
            $caughtBeforeHire = true;
        }
        $this->assertTrue($caughtBeforeHire);
    }

    public function test_employee_profile_and_user_conflict_is_rejected(): void
    {
        $profileA = UserProfile::create(['full_name' => 'Orang A']);
        $profileB = UserProfile::create(['full_name' => 'Orang B']);
        $userA = User::create([
            'profile_id' => $profileA->id,
            'email' => 'orga@school.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);

        $this->expectException(InvalidArgumentException::class);
        Employee::create([
            'profile_id' => $profileB->id,
            'user_id' => $userA->id,
            'employee_number' => 'EMP-CONFLICT-01',
            'employment_type' => Employee::TYPE_CONTRACT,
        ]);
    }

    public function test_employee_can_hold_multiple_positions_with_history_and_restrict_delete(): void
    {
        $profile = UserProfile::create(['full_name' => 'Guru Merangkap Wakasek']);
        $user = User::create([
            'profile_id' => $profile->id,
            'email' => 'wakasek@school.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);

        $employee = Employee::create([
            'profile_id' => $profile->id,
            'user_id' => $user->id,
            'employee_number' => 'EMP-POS-01',
            'nip' => '198001012005011001',
            'employment_type' => Employee::TYPE_PERMANENT,
            'hire_date' => '2005-01-01',
        ]);

        $posWakasek = Position::create([
            'code' => 'wakasek_kurikulum',
            'name' => 'Wakil Kepala Sekolah Bidang Kurikulum',
            'category' => Position::CATEGORY_STRUCTURAL,
        ]);
        $posKaLab = Position::create([
            'code' => 'kepala_lab',
            'name' => 'Kepala Laboratorium',
            'category' => Position::CATEGORY_FUNCTIONAL,
        ]);

        EmployeePosition::create([
            'employee_id' => $employee->id,
            'position_id' => $posWakasek->id,
            'effective_from' => '2026-01-01',
            'is_primary' => true,
            'status' => EmployeePosition::STATUS_ACTIVE,
            'decree_number' => 'SK-001/2026',
            'assigned_by' => $user->id,
        ]);

        EmployeePosition::create([
            'employee_id' => $employee->id,
            'position_id' => $posKaLab->id,
            'effective_from' => '2026-02-01',
            'is_primary' => false,
            'status' => EmployeePosition::STATUS_ACTIVE,
            'assigned_by' => $user->id,
        ]);

        $this->assertCount(2, $employee->activeEmployeePositions);
        $this->assertCount(2, $employee->positions);

        // restrictOnDelete mencegah penghapusan master position atau employee yang masih punya riwayat jabatan
        $this->expectException(QueryException::class);
        DB::table('positions')->where('id', $posWakasek->id)->delete();
    }

    public function test_attendance_event_and_status_history_immutability_and_restrict_delete(): void
    {
        $profile = UserProfile::create(['full_name' => 'Pegawai Audit']);
        $user = User::create([
            'profile_id' => $profile->id,
            'email' => 'audit@school.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
        $employee = Employee::create([
            'profile_id' => $profile->id,
            'user_id' => $user->id,
            'employee_number' => 'EMP-AUD-01',
            'employment_type' => Employee::TYPE_PERMANENT,
        ]);

        $schedule = WorkSchedule::create([
            'name' => 'Reguler',
            'start_time' => '07:00:00',
            'end_time' => '15:00:00',
            'early_leave_tolerance_minutes' => 5,
        ]);
        $empSchedule = EmployeeWorkSchedule::create([
            'employee_id' => $employee->id,
            'work_schedule_id' => $schedule->id,
            'effective_from' => '2026-01-01',
            'assigned_by' => $user->id,
        ]);

        $session = EmployeeAttendanceSession::create([
            'employee_id' => $employee->id,
            'employee_work_schedule_id' => $empSchedule->id,
            'attendance_date' => '2026-12-01',
            'scheduled_start_at' => '2026-12-01 07:00:00',
            'scheduled_end_at' => '2026-12-01 15:00:00',
            'snapshot_schedule_name' => 'Reguler',
            'snapshot_start_time' => '07:00:00',
            'snapshot_end_time' => '15:00:00',
            'snapshot_check_in_open_minutes' => 60,
            'snapshot_late_tolerance_minutes' => 15,
            'snapshot_early_leave_tolerance_minutes' => 5,
            'snapshot_evaluation_after_minutes' => 120,
        ]);

        $event = EmployeeAttendanceEvent::create([
            'attendance_session_id' => $session->id,
            'event_type' => EmployeeAttendanceEvent::TYPE_CHECK_IN,
            'event_at' => '2026-12-01 07:05:00',
            'event_source' => EmployeeAttendanceEvent::SOURCE_WEB,
            'recorded_by' => $user->id,
        ]);

        $history = EmployeeAttendanceStatusHistory::create([
            'attendance_session_id' => $session->id,
            'old_status' => 'A',
            'new_status' => 'H',
            'change_source' => EmployeeAttendanceStatusHistory::SOURCE_EMPLOYEE_EVENT,
            'changed_by' => $user->id,
            'changed_at' => '2026-12-01 07:05:00',
        ]);

        // 1. Mengubah timestamp event harus ditolak
        $blockedEdit = false;
        try {
            $event->update(['event_at' => '2026-12-01 06:55:00']);
        } catch (LogicException) {
            $blockedEdit = true;
        }
        $this->assertTrue($blockedEdit);
        $event->refresh();

        // 2. Invalidasi event via is_valid=false diizinkan, namun tidak boleh diaktifkan lagi
        $event->update([
            'is_valid' => false,
            'invalidated_at' => now(),
            'invalidated_by' => $user->id,
        ]);
        $this->assertFalse($event->fresh()->is_valid);

        $blockedReactivate = false;
        try {
            $event->update(['is_valid' => true]);
        } catch (LogicException) {
            $blockedReactivate = true;
        }
        $this->assertTrue($blockedReactivate);

        // 3. Menghapus event atau status history ditolak Eloquent
        $blockedDeleteEvent = false;
        try {
            $event->delete();
        } catch (LogicException) {
            $blockedDeleteEvent = true;
        }
        $this->assertTrue($blockedDeleteEvent);

        $blockedDeleteHistory = false;
        try {
            $history->delete();
        } catch (LogicException) {
            $blockedDeleteHistory = true;
        }
        $this->assertTrue($blockedDeleteHistory);

        // 4. Menghapus session langsung di DB ditolak oleh restrictOnDelete
        $this->expectException(QueryException::class);
        DB::table('employee_attendance_sessions')->where('id', $session->id)->delete();
    }

    public function test_scheduler_log_prevents_duplicate_job_per_date(): void
    {
        AttendanceSchedulerLog::create([
            'job_type' => AttendanceSchedulerLog::JOB_GENERATE_SESSIONS,
            'target_date' => '2026-12-01',
            'status' => AttendanceSchedulerLog::STATUS_COMPLETED,
            'started_at' => now(),
            'finished_at' => now(),
            'processed_count' => 10,
        ]);

        $this->expectException(QueryException::class);
        AttendanceSchedulerLog::create([
            'job_type' => AttendanceSchedulerLog::JOB_GENERATE_SESSIONS,
            'target_date' => '2026-12-01',
            'status' => AttendanceSchedulerLog::STATUS_RUNNING,
            'started_at' => now(),
        ]);
    }

    public function test_assignments_and_submission_reviews_use_users_as_audit_actor(): void
    {
        $profile = UserProfile::create(['full_name' => 'Guru Tugas']);
        $teacherUser = User::create([
            'profile_id' => $profile->id,
            'email' => 'gurutugas@school.test',
            'password' => bcrypt('password123'),
            'status' => 'active',
        ]);
        $employee = Employee::create([
            'profile_id' => $profile->id,
            'user_id' => $teacherUser->id,
            'employee_number' => 'EMP-TGS-01',
            'employment_type' => Employee::TYPE_PERMANENT,
        ]);
        $teacher = Teacher::create([
            'employee_id' => $employee->id,
            'user_id' => $teacherUser->id,
            'profile_id' => $profile->id,
        ]);

        $year = AcademicYear::create([
            'name' => '2026/2027',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
            'is_active' => true,
        ]);
        $grade = GradeLevel::create(['level_number' => 10]);
        $major = Major::create(['name' => 'RPL']);
        $classroom = Classroom::create([
            'grade_level_id' => $grade->id,
            'academic_year_id' => $year->id,
            'major_id' => $major->id,
            'name' => 'X RPL 1',
            'status' => true,
        ]);
        $course = Course::create(['code' => 'MAT-10', 'name' => 'Matematika', 'status' => true]);
        $ta = TeachingAssignment::create([
            'classroom_id' => $classroom->id,
            'teacher_id' => $teacher->id,
            'course_id' => $course->id,
            'status' => 'active',
        ]);

        $assignment = Assignment::create([
            'teaching_assignment_id' => $ta->id,
            'created_by' => $teacherUser->id,
            'title' => 'Tugas Aljabar',
            'status' => 'published',
        ]);

        $studentProfile = UserProfile::create(['full_name' => 'Siswa 1']);
        $student = Student::create([
            'profile_id' => $studentProfile->id,
            'nisn' => '1111111111',
            'nis' => '2222222222',
            'admission_year' => 2026,
        ]);
        $recipient = AssignmentRecipient::create([
            'assignment_id' => $assignment->id,
            'student_id' => $student->id,
        ]);
        $submission = Submission::create([
            'assignment_recipient_id' => $recipient->id,
            'attempt_number' => 1,
            'status' => 'submitted',
        ]);
        $review = SubmissionReview::create([
            'submission_id' => $submission->id,
            'reviewed_by' => $teacherUser->id,
            'score' => 95,
            'status' => 'reviewed',
        ]);

        $this->assertEquals($teacherUser->id, $assignment->creator->id);
        $this->assertEquals($teacherUser->id, $review->reviewer->id);
    }
}

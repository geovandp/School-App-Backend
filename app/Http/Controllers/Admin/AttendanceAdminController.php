<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EmployeeAttendanceSession;
use App\Models\EmployeeAttendanceViolation;
use App\Services\Attendance\AttendanceEvaluationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class AttendanceAdminController extends Controller
{
    public function __construct(
        protected AttendanceEvaluationService $evaluationService
    ) {}

    /**
     * GET /api/v1/admin/attendance/sessions
     */
    public function sessions(Request $request): JsonResponse
    {
        $query = EmployeeAttendanceSession::with(['employee.profile', 'employee.user.profile', 'employeeWorkSchedule.workSchedule'])
            ->orderBy('attendance_date', 'desc');

        if ($request->filled('date')) {
            $query->whereDate('attendance_date', $request->query('date'));
        }
        if ($request->filled('status')) {
            $query->where('attendance_status', $request->query('status'));
        }
        if ($request->filled('employee_id')) {
            $query->where('employee_id', $request->query('employee_id'));
        }
        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->whereHas('employee', function ($eq) use ($search) {
                $eq->whereHas('profile', function ($pq) use ($search) {
                    $pq->where('full_name', 'like', "%{$search}%");
                })->orWhereHas('user.profile', function ($pq) use ($search) {
                    $pq->where('full_name', 'like', "%{$search}%");
                });
            });
        }

        return response()->json([
            'success' => true,
            'data' => $query->paginate($request->query('per_page', 20)),
        ]);
    }

    /**
     * GET /api/v1/admin/attendance/sessions/{id}
     */
    public function sessionDetail(int $id): JsonResponse
    {
        $session = EmployeeAttendanceSession::with([
            'employee.profile',
            'employee.user.profile',
            'employeeWorkSchedule.workSchedule',
            'events',
            'requests',
            'violations.reviewer',
            'statusHistories.changer',
            'adjustments',
        ])->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $session,
        ]);
    }

    /**
     * GET /api/v1/admin/attendance/recap
     * Menggunakan agregasi SQL langsung agar efisien pada rentang tanggal besar.
     */
    public function recap(Request $request): JsonResponse
    {
        $startDate = $request->query('start_date', Carbon::today()->startOfMonth()->toDateString());
        $endDate = $request->query('end_date', Carbon::today()->toDateString());

        $rows = DB::table('employee_attendance_sessions as eas')
            ->join('employees as e', 'e.id', '=', 'eas.employee_id')
            ->leftJoin('user_profiles as up', 'up.id', '=', 'e.profile_id')
            ->whereDate('eas.attendance_date', '>=', $startDate)
            ->whereDate('eas.attendance_date', '<=', $endDate)
            ->groupBy('e.id', 'e.employee_number', 'up.full_name')
            ->orderBy('e.id')
            ->selectRaw("
                e.id as employee_id,
                e.employee_number,
                up.full_name as name,
                COUNT(eas.id) as total_days,
                COALESCE(SUM(CASE WHEN eas.attendance_status = 'H' THEN 1 ELSE 0 END), 0) as hadir,
                COALESCE(SUM(CASE WHEN eas.attendance_status = 'T' THEN 1 ELSE 0 END), 0) as terlambat,
                COALESCE(SUM(CASE WHEN eas.attendance_status = 'A' THEN 1 ELSE 0 END), 0) as alpha,
                COALESCE(SUM(CASE WHEN eas.attendance_status = 'TAP' THEN 1 ELSE 0 END), 0) as tap,
                COALESCE(SUM(CASE WHEN eas.attendance_status = 'TAPT' THEN 1 ELSE 0 END), 0) as tapt,
                COALESCE(SUM(CASE WHEN eas.attendance_status = 'I' THEN 1 ELSE 0 END), 0) as izin,
                COALESCE(SUM(CASE WHEN eas.attendance_status = 'S' THEN 1 ELSE 0 END), 0) as sakit,
                COALESCE(SUM(CASE WHEN eas.attendance_status = 'CT' THEN 1 ELSE 0 END), 0) as cuti,
                COALESCE(SUM(CASE WHEN eas.attendance_status = 'DL' THEN 1 ELSE 0 END), 0) as dinas_luar,
                COALESCE(SUM(CASE WHEN eas.attendance_status = 'IP' THEN 1 ELSE 0 END), 0) as izin_pulang,
                COALESCE(SUM(CASE WHEN eas.attendance_status = 'PC' THEN 1 ELSE 0 END), 0) as pulang_cepat,
                COALESCE(SUM(eas.late_minutes), 0) as total_late_minutes,
                COALESCE(SUM(eas.early_leave_minutes), 0) as total_early_leave_minutes,
                COALESCE(SUM(eas.total_temporary_out_minutes), 0) as total_temporary_out_minutes,
                COALESCE(SUM(eas.total_work_minutes), 0) as total_work_minutes
            ")
            ->get()
            ->map(fn ($row) => [
                'employee_id' => (int) $row->employee_id,
                'employee_number' => $row->employee_number,
                'name' => $row->name,
                'total_days' => (int) $row->total_days,
                'hadir' => (int) $row->hadir,
                'terlambat' => (int) $row->terlambat,
                'alpha' => (int) $row->alpha,
                'tap' => (int) $row->tap,
                'tapt' => (int) $row->tapt,
                'izin' => (int) $row->izin,
                'sakit' => (int) $row->sakit,
                'cuti' => (int) $row->cuti,
                'dinas_luar' => (int) $row->dinas_luar,
                'izin_pulang' => (int) $row->izin_pulang,
                'pulang_cepat' => (int) $row->pulang_cepat,
                'total_late_minutes' => (int) $row->total_late_minutes,
                'total_early_leave_minutes' => (int) $row->total_early_leave_minutes,
                'total_temporary_out_minutes' => (int) $row->total_temporary_out_minutes,
                'total_work_minutes' => (int) $row->total_work_minutes,
            ])
            ->values();

        return response()->json([
            'success' => true,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'data' => $rows,
        ]);
    }

    /**
     * GET /api/v1/admin/attendance/violations
     */
    public function violations(Request $request): JsonResponse
    {
        $query = EmployeeAttendanceViolation::with(['session.employee.profile', 'session.employee.user.profile', 'reviewer'])
            ->orderBy('detected_at', 'desc');

        if ($request->filled('violation_type')) {
            $query->where('violation_type', $request->query('violation_type'));
        }
        if ($request->filled('review_status')) {
            $query->where('review_status', $request->query('review_status'));
        }

        return response()->json([
            'success' => true,
            'data' => $query->paginate($request->query('per_page', 20)),
        ]);
    }

    /**
     * POST /api/v1/admin/attendance/violations/{id}/review
     */
    public function reviewViolation(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'review_status' => ['required', 'in:confirmed,excused,dismissed'],
            'resolution_note' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $violation = EmployeeAttendanceViolation::findOrFail($id);

        $violation->update([
            'review_status' => $validated['review_status'],
            'resolution_note' => $validated['resolution_note'],
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => Carbon::now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Status pelanggaran presensi berhasil diperbarui.',
            'data' => $violation,
        ]);
    }

    /**
     * POST /api/v1/admin/attendance/finalize
     */
    public function finalize(Request $request): JsonResponse
    {
        $date = $request->input('date', Carbon::today()->toDateString());

        try {
            $result = $this->evaluationService->finalizeDateAttendance($date, $request->user());

            return response()->json([
                'success' => true,
                'message' => "Presensi tanggal {$date} berhasil dievaluasi dan difinalisasi.",
                'summary' => $result,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }
}

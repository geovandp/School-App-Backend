<?php

namespace App\Http\Controllers\Attendance;

use App\Http\Controllers\Controller;
use App\Models\EmployeeAttendanceSession;
use App\Services\Attendance\AttendanceEventService;
use App\Services\Attendance\AttendanceSessionService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class AttendanceController extends Controller
{
    public function __construct(
        protected AttendanceSessionService $sessionService,
        protected AttendanceEventService $eventService
    ) {}

    /**
     * Dapatkan instance Employee milik user yang sedang login.
     */
    protected function getEmployee(Request $request)
    {
        $employee = $request->user()?->employee;

        if (!$employee) {
            abort(403, 'Akun Anda tidak terdaftar sebagai pegawai/guru.');
        }

        return $employee;
    }

    /**
     * GET /api/v1/attendance/today
     */
    public function today(Request $request): JsonResponse
    {
        $employee = $this->getEmployee($request);

        try {
            $session = $this->sessionService->resolveSessionForEvent($employee, Carbon::now(), true);
            $session->load(['events', 'employeeWorkSchedule.workSchedule', 'violations']);

            return response()->json([
                'success' => true,
                'data' => [
                    'session_id' => $session->id,
                    'attendance_date' => $session->attendance_date->toDateString(),
                    'session_state' => $session->session_state,
                    'attendance_status' => $session->attendance_status,
                    'schedule' => [
                        'name' => $session->snapshot_schedule_name ?? $session->employeeWorkSchedule?->workSchedule?->name,
                        'start_time' => $session->snapshot_start_time,
                        'end_time' => $session->snapshot_end_time,
                        'scheduled_start_at' => $session->scheduled_start_at?->toDateTimeString(),
                        'scheduled_end_at' => $session->scheduled_end_at?->toDateTimeString(),
                        'late_tolerance_minutes' => $session->snapshot_late_tolerance_minutes
                            ?? $session->employeeWorkSchedule?->workSchedule?->late_tolerance_minutes
                            ?? 15,
                        'early_leave_tolerance_minutes' => $session->snapshot_early_leave_tolerance_minutes ?? 0,
                    ],
                    'first_check_in_at' => $session->first_check_in_at?->toDateTimeString(),
                    'last_check_out_at' => $session->last_check_out_at?->toDateTimeString(),
                    'late_minutes' => $session->late_minutes,
                    'early_leave_minutes' => $session->early_leave_minutes,
                    'total_temporary_out_minutes' => $session->total_temporary_out_minutes,
                    'total_work_minutes' => $session->total_work_minutes,
                    'events' => $session->events,
                    'violations' => $session->violations,
                ],
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * POST /api/v1/attendance/check-in
     */
    public function checkIn(Request $request): JsonResponse
    {
        $employee = $this->getEmployee($request);

        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'location_accuracy' => ['nullable', 'numeric'],
            'device_identifier' => ['nullable', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $event = $this->eventService->recordCheckIn($employee, $validated);

            return response()->json([
                'success' => true,
                'message' => 'Presensi masuk (check-in) berhasil dicatat.',
                'data' => $event,
            ], 201);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * POST /api/v1/attendance/temporary-check-out
     */
    public function temporaryCheckOut(Request $request): JsonResponse
    {
        $employee = $this->getEmployee($request);

        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'location_accuracy' => ['nullable', 'numeric'],
            'device_identifier' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        try {
            $event = $this->eventService->recordTemporaryCheckOut($employee, $validated);

            return response()->json([
                'success' => true,
                'message' => 'Presensi keluar sementara berhasil dicatat.',
                'data' => $event,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * POST /api/v1/attendance/return-check-in
     */
    public function returnCheckIn(Request $request): JsonResponse
    {
        $employee = $this->getEmployee($request);

        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'location_accuracy' => ['nullable', 'numeric'],
            'device_identifier' => ['nullable', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $event = $this->eventService->recordReturnCheckIn($employee, $validated);

            return response()->json([
                'success' => true,
                'message' => 'Presensi kembali (return check-in) berhasil dicatat.',
                'data' => $event,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * POST /api/v1/attendance/final-check-out
     */
    public function finalCheckOut(Request $request): JsonResponse
    {
        $employee = $this->getEmployee($request);

        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'location_accuracy' => ['nullable', 'numeric'],
            'device_identifier' => ['nullable', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $event = $this->eventService->recordFinalCheckOut($employee, $validated);

            return response()->json([
                'success' => true,
                'message' => 'Presensi pulang (final check-out) berhasil dicatat.',
                'data' => $event,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * GET /api/v1/attendance/history
     */
    public function history(Request $request): JsonResponse
    {
        $employee = $this->getEmployee($request);

        $query = EmployeeAttendanceSession::with(['events'])
            ->where('employee_id', $employee->id)
            ->orderBy('attendance_date', 'desc');

        if ($request->filled('start_date')) {
            $query->whereDate('attendance_date', '>=', $request->query('start_date'));
        }
        if ($request->filled('end_date')) {
            $query->whereDate('attendance_date', '<=', $request->query('end_date'));
        }
        if ($request->filled('status')) {
            $query->where('attendance_status', $request->query('status'));
        }

        $sessions = $query->paginate($request->query('per_page', 15));

        return response()->json([
            'success' => true,
            'data' => $sessions,
        ]);
    }

    /**
     * GET /api/v1/attendance/sessions/{id}
     */
    public function sessionDetail(Request $request, int $id): JsonResponse
    {
        $employee = $this->getEmployee($request);

        $session = EmployeeAttendanceSession::with(['events', 'requests', 'violations', 'statusHistories'])
            ->where('id', $id)
            ->where('employee_id', $employee->id)
            ->firstOrFail();

        return response()->json([
            'success' => true,
            'data' => $session,
        ]);
    }

    /**
     * GET /api/v1/attendance/recap
     * Menggunakan agregasi SQL langsung tanpa memuat seluruh sesi ke memori PHP.
     */
    public function personalRecap(Request $request): JsonResponse
    {
        $employee = $this->getEmployee($request);

        $month = (int) $request->query('month', Carbon::now()->month);
        $year = (int) $request->query('year', Carbon::now()->year);

        $row = EmployeeAttendanceSession::query()
            ->where('employee_id', $employee->id)
            ->whereYear('attendance_date', $year)
            ->whereMonth('attendance_date', $month)
            ->selectRaw("
                COUNT(*) as total_days,
                COALESCE(SUM(CASE WHEN attendance_status = 'H' THEN 1 ELSE 0 END), 0) as hadir,
                COALESCE(SUM(CASE WHEN attendance_status = 'T' THEN 1 ELSE 0 END), 0) as terlambat,
                COALESCE(SUM(CASE WHEN attendance_status = 'A' THEN 1 ELSE 0 END), 0) as alpha,
                COALESCE(SUM(CASE WHEN attendance_status = 'TAP' THEN 1 ELSE 0 END), 0) as tap,
                COALESCE(SUM(CASE WHEN attendance_status = 'TAPT' THEN 1 ELSE 0 END), 0) as tapt,
                COALESCE(SUM(CASE WHEN attendance_status = 'I' THEN 1 ELSE 0 END), 0) as izin,
                COALESCE(SUM(CASE WHEN attendance_status = 'S' THEN 1 ELSE 0 END), 0) as sakit,
                COALESCE(SUM(CASE WHEN attendance_status = 'CT' THEN 1 ELSE 0 END), 0) as cuti,
                COALESCE(SUM(CASE WHEN attendance_status = 'DL' THEN 1 ELSE 0 END), 0) as dinas_luar,
                COALESCE(SUM(CASE WHEN attendance_status = 'IP' THEN 1 ELSE 0 END), 0) as izin_pulang,
                COALESCE(SUM(CASE WHEN attendance_status = 'PC' THEN 1 ELSE 0 END), 0) as pulang_cepat,
                COALESCE(SUM(late_minutes), 0) as total_late_minutes,
                COALESCE(SUM(early_leave_minutes), 0) as total_early_leave_minutes,
                COALESCE(SUM(total_temporary_out_minutes), 0) as total_temporary_out_minutes,
                COALESCE(SUM(total_work_minutes), 0) as total_work_minutes
            ")
            ->first();

        return response()->json([
            'success' => true,
            'data' => [
                'month' => $month,
                'year' => $year,
                'total_days' => (int) ($row->total_days ?? 0),
                'hadir' => (int) ($row->hadir ?? 0),
                'terlambat' => (int) ($row->terlambat ?? 0),
                'alpha' => (int) ($row->alpha ?? 0),
                'tap' => (int) ($row->tap ?? 0),
                'tapt' => (int) ($row->tapt ?? 0),
                'izin' => (int) ($row->izin ?? 0),
                'sakit' => (int) ($row->sakit ?? 0),
                'cuti' => (int) ($row->cuti ?? 0),
                'dinas_luar' => (int) ($row->dinas_luar ?? 0),
                'izin_pulang' => (int) ($row->izin_pulang ?? 0),
                'pulang_cepat' => (int) ($row->pulang_cepat ?? 0),
                'total_late_minutes' => (int) ($row->total_late_minutes ?? 0),
                'total_early_leave_minutes' => (int) ($row->total_early_leave_minutes ?? 0),
                'total_temporary_out_minutes' => (int) ($row->total_temporary_out_minutes ?? 0),
                'total_work_minutes' => (int) ($row->total_work_minutes ?? 0),
            ],
        ]);
    }
}

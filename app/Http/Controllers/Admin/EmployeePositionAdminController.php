<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Employee\AssignEmployeePositionRequest;
use App\Http\Requests\Employee\CancelEmployeePositionRequest;
use App\Http\Requests\Employee\ChangeEmployeePositionRequest;
use App\Http\Requests\Employee\EndEmployeePositionRequest;
use App\Http\Resources\Employee\EmployeePositionResource;
use App\Models\Employee;
use App\Models\EmployeePosition;
use App\Services\Employee\EmployeePositionService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

class EmployeePositionAdminController extends Controller
{
    use ApiResponse;

    public function __construct(
        protected EmployeePositionService $employeePositionService
    ) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', EmployeePosition::class);

        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);
        $paginator = $this->employeePositionService->list(
            $request->only(['employee_id', 'position_id', 'status', 'active_on']),
            $perPage
        );

        return response()->json([
            'success' => true,
            'message' => 'Daftar penugasan jabatan pegawai berhasil diambil.',
            'data' => EmployeePositionResource::collection($paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'links' => [
                'first' => $paginator->url(1),
                'last' => $paginator->url($paginator->lastPage()),
                'prev' => $paginator->previousPageUrl(),
                'next' => $paginator->nextPageUrl(),
            ],
        ]);
    }

    public function store(AssignEmployeePositionRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $employee = Employee::findOrFail($validated['employee_id']);

        try {
            $assignment = $this->employeePositionService->assignPosition(
                $employee,
                $validated,
                $request->user()
            );

            return $this->createdResponse(
                new EmployeePositionResource($assignment),
                'Penugasan jabatan pegawai berhasil disimpan.'
            );
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        }
    }

    public function show(EmployeePosition $employeePosition): JsonResponse
    {
        Gate::authorize('view', $employeePosition);

        $employeePosition->load(['employee.profile', 'position', 'assigner']);

        return $this->successResponse(
            new EmployeePositionResource($employeePosition),
            'Detail penugasan jabatan berhasil diambil.'
        );
    }

    public function end(EndEmployeePositionRequest $request, EmployeePosition $employeePosition): JsonResponse
    {
        $validated = $request->validated();

        try {
            $updated = $this->employeePositionService->endPosition(
                $employeePosition,
                $validated['effective_until'],
                $validated['notes'] ?? null
            );

            return $this->successResponse(
                new EmployeePositionResource($updated),
                'Penugasan jabatan pegawai berhasil diakhiri.'
            );
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        }
    }

    public function cancel(CancelEmployeePositionRequest $request, EmployeePosition $employeePosition): JsonResponse
    {
        $validated = $request->validated();

        try {
            $updated = $this->employeePositionService->cancelPosition(
                $employeePosition,
                $validated['notes'] ?? null
            );

            return $this->successResponse(
                new EmployeePositionResource($updated),
                'Penugasan jabatan pegawai berhasil dibatalkan.'
            );
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        }
    }

    public function change(ChangeEmployeePositionRequest $request, EmployeePosition $employeePosition): JsonResponse
    {
        try {
            $newAssignment = $this->employeePositionService->changePosition(
                $employeePosition,
                $request->validated(),
                $request->user()
            );

            return $this->createdResponse(
                new EmployeePositionResource($newAssignment),
                'Jabatan pegawai berhasil diubah dengan riwayat periode terjaga.'
            );
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        }
    }
}

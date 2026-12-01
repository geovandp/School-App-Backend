<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Employee\ChangeEmployeeStatusRequest;
use App\Http\Requests\Employee\StoreEmployeeRequest;
use App\Http\Requests\Employee\UpdateEmployeeRequest;
use App\Http\Requests\Employee\UpsertEmployeeTeacherRequest;
use App\Http\Resources\Employee\EmployeePositionResource;
use App\Http\Resources\Employee\EmployeeResource;
use App\Models\Employee;
use App\Services\Employee\EmployeeService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

class EmployeeAdminController extends Controller
{
    use ApiResponse;

    public function __construct(
        protected EmployeeService $employeeService
    ) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Employee::class);

        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);
        $paginator = $this->employeeService->list(
            $request->only(['status', 'employment_type', 'is_active', 'is_teacher', 'position_id', 'search']),
            $perPage
        );

        return response()->json([
            'success' => true,
            'message' => 'Daftar pegawai berhasil diambil.',
            'data' => EmployeeResource::collection($paginator->items()),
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

    public function store(StoreEmployeeRequest $request): JsonResponse
    {
        try {
            $employee = $this->employeeService->createEmployee($request->validated(), $request->user());

            return $this->createdResponse(
                new EmployeeResource($employee),
                'Data pegawai berhasil dibuat.'
            );
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        }
    }

    public function show(Employee $employee): JsonResponse
    {
        Gate::authorize('view', $employee);

        $employee->load([
            'profile',
            'user:id,profile_id,email,status',
            'teacher',
            'activeEmployeePositions.position',
            'employeePositions.position',
            'employeePositions.assigner',
        ]);

        return $this->successResponse(
            new EmployeeResource($employee),
            'Detail pegawai berhasil diambil.'
        );
    }

    public function update(UpdateEmployeeRequest $request, Employee $employee): JsonResponse
    {
        try {
            $updated = $this->employeeService->updateEmployee($employee, $request->validated());

            return $this->successResponse(
                new EmployeeResource($updated),
                'Data pegawai berhasil diperbarui.'
            );
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        }
    }

    public function changeStatus(ChangeEmployeeStatusRequest $request, Employee $employee): JsonResponse
    {
        $validated = $request->validated();

        try {
            $updated = $this->employeeService->changeStatus(
                $employee,
                $validated['status'],
                $validated,
                $request->user()
            );

            return $this->successResponse(
                new EmployeeResource($updated),
                'Status kepegawaian berhasil diperbarui.'
            );
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        }
    }

    public function upsertTeacher(UpsertEmployeeTeacherRequest $request, Employee $employee): JsonResponse
    {
        try {
            $this->employeeService->attachOrUpdateTeacher($employee, $request->validated());
            $employee->load([
                'profile',
                'user:id,profile_id,email,status',
                'teacher',
                'activeEmployeePositions.position',
            ]);

            return $this->successResponse(
                new EmployeeResource($employee),
                'Profil profesi guru pada pegawai berhasil disimpan.'
            );
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        }
    }

    public function positions(Request $request, Employee $employee): JsonResponse
    {
        Gate::authorize('view', $employee);

        $query = $employee->employeePositions()
            ->with(['position', 'assigner'])
            ->orderByDesc('effective_from')
            ->orderByDesc('id');

        if ($request->filled('status') && $request->query('status') !== 'all') {
            $query->where('status', $request->query('status'));
        }

        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);
        $paginator = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'message' => 'Riwayat jabatan pegawai berhasil diambil.',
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
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Employee\StorePositionRequest;
use App\Http\Requests\Employee\UpdatePositionRequest;
use App\Http\Resources\Employee\PositionResource;
use App\Models\EmployeePosition;
use App\Models\Position;
use App\Services\Employee\PositionService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PositionAdminController extends Controller
{
    use ApiResponse;

    public function __construct(
        protected PositionService $positionService
    ) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Position::class);

        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);
        $paginator = $this->positionService->list(
            $request->only(['category', 'is_active', 'search']),
            $perPage
        );

        return response()->json([
            'success' => true,
            'message' => 'Daftar master jabatan berhasil diambil.',
            'data' => PositionResource::collection($paginator->items()),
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

    public function store(StorePositionRequest $request): JsonResponse
    {
        $position = $this->positionService->create($request->validated());

        return $this->createdResponse(
            new PositionResource($position),
            'Master jabatan berhasil dibuat.'
        );
    }

    public function show(Position $position): JsonResponse
    {
        Gate::authorize('view', $position);

        $position->loadCount([
            'employeePositions as active_employees_count' => function ($q) {
                $q->where('status', EmployeePosition::STATUS_ACTIVE);
            },
        ]);

        return $this->successResponse(
            new PositionResource($position),
            'Detail master jabatan berhasil diambil.'
        );
    }

    public function update(UpdatePositionRequest $request, Position $position): JsonResponse
    {
        $updated = $this->positionService->update($position, $request->validated());

        return $this->successResponse(
            new PositionResource($updated),
            'Master jabatan berhasil diperbarui.'
        );
    }
}

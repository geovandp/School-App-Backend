<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Http\Resources\Employee\EmployeeResource;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class EmployeeProfileController extends Controller
{
    use ApiResponse;

    /**
     * Profil kepegawaian dan jabatan milik user yang sedang login.
     * GET /api/v1/employee/profile
     */
    public function show(Request $request): JsonResponse
    {
        $employee = $request->user()?->employee;

        if (!$employee) {
            return $this->forbiddenResponse('Akun Anda tidak terdaftar sebagai pegawai.');
        }

        Gate::authorize('view', $employee);

        $employee->load([
            'profile',
            'user:id,profile_id,email,status',
            'teacher',
            'activeEmployeePositions.position',
            'employeePositions.position',
        ]);

        return $this->successResponse(
            new EmployeeResource($employee),
            'Profil kepegawaian berhasil diambil.'
        );
    }
}

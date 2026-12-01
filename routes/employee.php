<?php

use App\Http\Controllers\Admin\EmployeeAdminController;
use App\Http\Controllers\Admin\EmployeePositionAdminController;
use App\Http\Controllers\Admin\PositionAdminController;
use App\Http\Controllers\Employee\EmployeeProfileController;
use App\Http\Middleware\EnsureUserHasRole;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Employee & Position API Routes — /api/v1
|--------------------------------------------------------------------------
*/

Route::middleware('auth:sanctum')->prefix('employee')->name('employee.')->group(function () {
    Route::get('/profile', [EmployeeProfileController::class, 'show'])->name('profile.show');
});

Route::middleware(['auth:sanctum', EnsureUserHasRole::class . ':admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        // Manajemen Pegawai (Employee & Teacher profile)
        Route::prefix('employees')->name('employees.')->group(function () {
            Route::get('/', [EmployeeAdminController::class, 'index'])->name('index');
            Route::post('/', [EmployeeAdminController::class, 'store'])->name('store');
            Route::get('/{employee}', [EmployeeAdminController::class, 'show'])->name('show');
            Route::put('/{employee}', [EmployeeAdminController::class, 'update'])->name('update');
            Route::post('/{employee}/status', [EmployeeAdminController::class, 'changeStatus'])->name('status');
            Route::put('/{employee}/teacher', [EmployeeAdminController::class, 'upsertTeacher'])->name('teacher.upsert');
            Route::get('/{employee}/positions', [EmployeeAdminController::class, 'positions'])->name('positions');
        });

        // Master Jabatan (Positions)
        Route::prefix('positions')->name('positions.')->group(function () {
            Route::get('/', [PositionAdminController::class, 'index'])->name('index');
            Route::post('/', [PositionAdminController::class, 'store'])->name('store');
            Route::get('/{position}', [PositionAdminController::class, 'show'])->name('show');
            Route::put('/{position}', [PositionAdminController::class, 'update'])->name('update');
        });

        // Penugasan & Riwayat Jabatan Pegawai (Employee Positions)
        Route::prefix('employee-positions')->name('employee-positions.')->group(function () {
            Route::get('/', [EmployeePositionAdminController::class, 'index'])->name('index');
            Route::post('/', [EmployeePositionAdminController::class, 'store'])->name('store');
            Route::get('/{employeePosition}', [EmployeePositionAdminController::class, 'show'])->name('show');
            Route::post('/{employeePosition}/end', [EmployeePositionAdminController::class, 'end'])->name('end');
            Route::post('/{employeePosition}/cancel', [EmployeePositionAdminController::class, 'cancel'])->name('cancel');
            Route::post('/{employeePosition}/change', [EmployeePositionAdminController::class, 'change'])->name('change');
        });
    });

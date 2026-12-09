<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\ClassroomController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\MajorController;

// Route::get('/user', function (Request $request) {
//     return $request->user();
// })->middleware('auth:sanctum')

Route::prefix('v1')->group(function () {
    // Route general
    Route::prefix('auth')->group(function () {
        Route::post('/login', [AuthController::class, 'login']);
        Route::post('/check-email', [AuthController::class, 'checkEmail']);
        Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
    });

    // Route authentikasi setelah login
    Route::middleware('auth:sanctum')->prefix('auth')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
    });

    // Route admin
    Route::middleware(['auth:sanctum', 'admin'])->prefix('admin')->group(function () {
        // CRUD User
        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users-create', [UserController::class, 'store']);
        Route::get('/users-get/{id}', [UserController::class, 'show']);
        Route::put('/users-update/{id}', [UserController::class, 'update']);
        // CRUD User Accounts
        Route::get('/users-accounts', [UserController::class, 'indexAccount']);
        Route::get('/users-accounts/{id}', [UserController::class, 'showAccount']);
        Route::post('/users/{id}/create-account', [UserController::class, 'createAccount']);
        Route::put('/users-accounts-update/{id}', [UserController::class, 'updateAccount']);
        // CRUD Classroom
        Route::get('/classrooms', [ClassroomController::class, 'index']);
        Route::get('/classrooms/{id}', [ClassroomController::class, 'show']);
        Route::post('/classrooms-create', [ClassroomController::class, 'store']);
        Route::put('/classrooms-update/{id}', [ClassroomController::class, 'update']);
    });

    // Route fitur
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/change-password', [AuthController::class, 'changePassword']);
        Route::get('/dashboard', [DashboardController::class, 'index']);

        // CRUD Major
        Route::get('/majors', [MajorController::class, 'index']);
        Route::get('/majors/{id}', [MajorController::class, 'show']);
        Route::post('/majors-create', [MajorController::class, 'store']);
        Route::put('/majors-update/{id}', [MajorController::class, 'update']);
    });

    // Teacher API Routes
    require __DIR__.'/teacher.php';

    // Employee Attendance API Routes
    require __DIR__.'/attendance.php';

    // Employee & Position API Routes
    require __DIR__.'/employee.php';

});

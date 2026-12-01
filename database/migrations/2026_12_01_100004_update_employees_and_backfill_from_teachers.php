<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Siapkan kolom baru pada employees (tanpa langsung menghapus kolom lama sebelum backfill).
        Schema::table('employees', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->foreignId('profile_id')
                ->nullable()
                ->unique()
                ->after('id')
                ->constrained('user_profiles')
                ->restrictOnDelete();
            $table->string('nip', 18)
                ->nullable()
                ->unique()
                ->after('employee_number');
            $table->enum('employment_type', ['permanent', 'contract', 'honorary', 'probation'])
                ->default('contract')
                ->after('nip');
            $table->date('hire_date')
                ->nullable()
                ->after('employment_type');
            $table->date('termination_date')
                ->nullable()
                ->after('hire_date');
            $table->boolean('is_active')
                ->default(true)
                ->after('termination_date');

            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });

        // 2. Backfill data employees & teachers secara aman tanpa fabrikasi data yatim.
        DB::transaction(function () {
            $employees = DB::table('employees')->orderBy('id')->get();
            $usedProfileIds = DB::table('employees')
                ->whereNotNull('profile_id')
                ->pluck('profile_id')
                ->all();
            $usedNips = DB::table('employees')
                ->whereNotNull('nip')
                ->pluck('nip')
                ->all();

            foreach ($employees as $employee) {
                $updates = [
                    'employment_type' => $employee->employment_status ?? 'contract',
                ];

                if (is_null($employee->profile_id)) {
                    $resolvedProfileId = null;

                    if (!is_null($employee->user_id)) {
                        $user = DB::table('users')->where('id', $employee->user_id)->first();
                        if ($user && !is_null($user->profile_id)) {
                            $resolvedProfileId = $user->profile_id;
                        } else {
                            $profileByUser = DB::table('user_profiles')
                                ->where('user_id', $employee->user_id)
                                ->value('id');
                            if (!is_null($profileByUser)) {
                                $resolvedProfileId = $profileByUser;
                            }
                        }
                    }

                    if (is_null($resolvedProfileId)) {
                        $teacherProfileId = DB::table('teachers')
                            ->where('employee_id', $employee->id)
                            ->whereNotNull('profile_id')
                            ->value('profile_id');
                        if (!is_null($teacherProfileId)) {
                            $resolvedProfileId = $teacherProfileId;
                        }
                    }

                    if (!is_null($resolvedProfileId) && !in_array($resolvedProfileId, $usedProfileIds, true)) {
                        $updates['profile_id'] = $resolvedProfileId;
                        $usedProfileIds[] = $resolvedProfileId;
                    } elseif (is_null($resolvedProfileId)) {
                        Log::warning("Backfill employees.profile_id: employee_id={$employee->id} tidak memiliki user_profiles yang terhubung dan dibiarkan NULL.");
                    } else {
                        Log::warning("Backfill employees.profile_id: profile_id={$resolvedProfileId} sudah dipakai employee lain; employee_id={$employee->id} dibiarkan NULL.");
                    }
                }

                DB::table('employees')
                    ->where('id', $employee->id)
                    ->update($updates);
            }

            $teachers = DB::table('teachers')->orderBy('id')->get();

            foreach ($teachers as $teacher) {
                if (!is_null($teacher->employee_id)) {
                    $emp = DB::table('employees')->where('id', $teacher->employee_id)->first();
                    if ($emp) {
                        $empUpdates = [];

                        if (is_null($emp->nip) && !is_null($teacher->nip) && !in_array($teacher->nip, $usedNips, true)) {
                            $empUpdates['nip'] = $teacher->nip;
                            $usedNips[] = $teacher->nip;
                        }

                        if (is_null($emp->hire_date) && !is_null($teacher->hire_date)) {
                            $empUpdates['hire_date'] = $teacher->hire_date;
                        }

                        if (!empty($empUpdates)) {
                            DB::table('employees')->where('id', $emp->id)->update($empUpdates);
                        }
                    }

                    continue;
                }

                // Teacher belum punya employee_id -> coba tautkan atau buat employee dari identitas yang valid.
                $resolvedUserId = $teacher->user_id;
                $resolvedProfileId = $teacher->profile_id;

                if (is_null($resolvedProfileId) && !is_null($resolvedUserId)) {
                    $resolvedProfileId = DB::table('users')->where('id', $resolvedUserId)->value('profile_id')
                        ?? DB::table('user_profiles')->where('user_id', $resolvedUserId)->value('id');
                }

                if (is_null($resolvedUserId) && !is_null($resolvedProfileId)) {
                    $resolvedUserId = DB::table('users')->where('profile_id', $resolvedProfileId)->value('id')
                        ?? DB::table('user_profiles')->where('id', $resolvedProfileId)->value('user_id');
                }

                $existingEmployee = null;
                if (!is_null($resolvedProfileId)) {
                    $existingEmployee = DB::table('employees')->where('profile_id', $resolvedProfileId)->first();
                }
                if (!$existingEmployee && !is_null($resolvedUserId)) {
                    $existingEmployee = DB::table('employees')->where('user_id', $resolvedUserId)->first();
                }

                if ($existingEmployee) {
                    $empUpdates = [];
                    if (is_null($existingEmployee->nip) && !is_null($teacher->nip) && !in_array($teacher->nip, $usedNips, true)) {
                        $empUpdates['nip'] = $teacher->nip;
                        $usedNips[] = $teacher->nip;
                    }
                    if (is_null($existingEmployee->hire_date) && !is_null($teacher->hire_date)) {
                        $empUpdates['hire_date'] = $teacher->hire_date;
                    }
                    if (!empty($empUpdates)) {
                        DB::table('employees')->where('id', $existingEmployee->id)->update($empUpdates);
                    }

                    DB::table('teachers')->where('id', $teacher->id)->update([
                        'employee_id' => $existingEmployee->id,
                    ]);

                    continue;
                }

                if (is_null($resolvedUserId) && is_null($resolvedProfileId)) {
                    Log::warning("Backfill teachers.employee_id: teacher_id={$teacher->id} tidak memiliki user_id maupun profile_id sehingga tidak dapat dibuatkan record employee otomatis.");
                    continue;
                }

                $candidateEmpNumber = $teacher->nip ?: 'EMP-T-' . str_pad((string) $teacher->id, 5, '0', STR_PAD_LEFT);
                if (DB::table('employees')->where('employee_number', $candidateEmpNumber)->exists()) {
                    $candidateEmpNumber = 'EMP-T-' . str_pad((string) $teacher->id, 5, '0', STR_PAD_LEFT) . '-' . $teacher->id;
                }

                $nipToUse = (!is_null($teacher->nip) && !in_array($teacher->nip, $usedNips, true))
                    ? $teacher->nip
                    : null;
                if (!is_null($nipToUse)) {
                    $usedNips[] = $nipToUse;
                }

                $profileToUse = (!is_null($resolvedProfileId) && !in_array($resolvedProfileId, $usedProfileIds, true))
                    ? $resolvedProfileId
                    : null;
                if (!is_null($profileToUse)) {
                    $usedProfileIds[] = $profileToUse;
                }

                $now = now();
                $newEmployeeId = DB::table('employees')->insertGetId([
                    'profile_id' => $profileToUse,
                    'user_id' => $resolvedUserId,
                    'employee_number' => $candidateEmpNumber,
                    'nip' => $nipToUse,
                    'employment_type' => $teacher->employment_status ?? 'contract',
                    'hire_date' => $teacher->hire_date,
                    'termination_date' => null,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('teachers')->where('id', $teacher->id)->update([
                    'employee_id' => $newEmployeeId,
                ]);
            }
        });

        // 3. Hapus kolom employment_status dari employees (digantikan employment_type).
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn('employment_status');
        });

        // 4. Ubah delete behavior teachers.employee_id dari nullOnDelete menjadi restrictOnDelete.
        Schema::table('teachers', function (Blueprint $table) {
            $table->dropForeign(['employee_id']);
        });

        Schema::table('teachers', function (Blueprint $table) {
            $table->foreign('employee_id')
                ->references('id')
                ->on('employees')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('teachers', function (Blueprint $table) {
            $table->dropForeign(['employee_id']);
        });

        Schema::table('teachers', function (Blueprint $table) {
            $table->foreign('employee_id')
                ->references('id')
                ->on('employees')
                ->nullOnDelete();
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->enum('employment_status', ['permanent', 'contract', 'honorary', 'probation'])
                ->default('contract')
                ->after('employee_number');
        });

        DB::table('employees')->update([
            'employment_status' => DB::raw('employment_type'),
        ]);

        Schema::table('employees', function (Blueprint $table) {
            $table->dropForeign(['profile_id']);
            $table->dropUnique(['profile_id']);
            $table->dropUnique(['nip']);
            $table->dropColumn([
                'profile_id',
                'nip',
                'employment_type',
                'hire_date',
                'termination_date',
                'is_active',
            ]);
        });
    }
};

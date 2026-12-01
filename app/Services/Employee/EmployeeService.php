<?php

namespace App\Services\Employee;

use App\Models\Employee;
use App\Models\EmployeePosition;
use App\Models\EmployeeWorkSchedule;
use App\Models\Teacher;
use App\Models\User;
use App\Models\UserProfile;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class EmployeeService
{
    public function list(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = Employee::query()
            ->with([
                'profile',
                'user:id,profile_id,email,status',
                'teacher',
                'activeEmployeePositions.position',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['employment_type'])) {
            $query->where('employment_type', $filters['employment_type']);
        }

        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        if (array_key_exists('is_teacher', $filters) && $filters['is_teacher'] !== null && $filters['is_teacher'] !== '') {
            $isTeacher = filter_var($filters['is_teacher'], FILTER_VALIDATE_BOOLEAN);
            $isTeacher ? $query->has('teacher') : $query->doesntHave('teacher');
        }

        if (!empty($filters['position_id'])) {
            $positionId = $filters['position_id'];
            $query->whereHas('activeEmployeePositions', function ($q) use ($positionId) {
                $q->where('position_id', $positionId);
            });
        }

        if (!empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('employee_number', 'like', "%{$search}%")
                    ->orWhere('nip', 'like', "%{$search}%")
                    ->orWhereHas('profile', function ($pq) use ($search) {
                        $pq->where('full_name', 'like', "%{$search}%")
                            ->orWhere('preferred_name', 'like', "%{$search}%");
                    });
            });
        }

        return $query->paginate($perPage);
    }

    public function createEmployee(array $data, ?User $actor = null): Employee
    {
        return DB::transaction(function () use ($data, $actor) {
            [$profile, $user] = $this->resolveAndLockIdentity(
                $data['profile_id'] ?? null,
                $data['user_id'] ?? null
            );

            if (Employee::where('profile_id', $profile->id)->exists()) {
                throw new InvalidArgumentException('Individu pada profil ini sudah terdaftar sebagai pegawai.');
            }

            if ($user && Employee::where('user_id', $user->id)->exists()) {
                throw new InvalidArgumentException('Akun pengguna ini sudah terhubung dengan data pegawai lain.');
            }

            $employee = Employee::create([
                'profile_id' => $profile->id,
                'user_id' => $user?->id,
                'employee_number' => $data['employee_number'],
                'nip' => $data['nip'] ?? null,
                'employment_type' => $data['employment_type'],
                'status' => Employee::STATUS_ACTIVE,
                'status_reason' => $data['status_reason'] ?? 'Registrasi pegawai baru',
                'status_changed_at' => Carbon::now(),
                'status_changed_by' => $actor?->id,
                'hire_date' => $data['hire_date'] ?? null,
                'termination_date' => null,
                'is_active' => true,
            ]);

            if (!empty($data['is_teacher']) || !empty($data['teacher'])) {
                $this->attachOrUpdateTeacherLocked($employee, $data['teacher'] ?? []);
            }

            return $employee->load([
                'profile',
                'user:id,profile_id,email,status',
                'teacher',
                'activeEmployeePositions.position',
            ]);
        });
    }

    public function updateEmployee(Employee $employee, array $data): Employee
    {
        return DB::transaction(function () use ($employee, $data) {
            $lockedEmployee = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();

            $userId = $lockedEmployee->user_id;
            if (array_key_exists('user_id', $data) && $data['user_id'] !== $lockedEmployee->user_id) {
                if (is_null($data['user_id'])) {
                    $userId = null;
                } else {
                    $user = User::whereKey($data['user_id'])->lockForUpdate()->firstOrFail();
                    $userProfileId = $user->profile_id ?? UserProfile::where('user_id', $user->id)->value('id');

                    if (!is_null($userProfileId) && !is_null($lockedEmployee->profile_id) && (int) $userProfileId !== (int) $lockedEmployee->profile_id) {
                        throw new InvalidArgumentException('Akun user yang dipilih terhubung ke profil individu yang berbeda.');
                    }

                    if (Employee::where('user_id', $user->id)->where('id', '!=', $lockedEmployee->id)->exists()) {
                        throw new InvalidArgumentException('Akun user tersebut sudah terhubung ke pegawai lain.');
                    }

                    $userId = $user->id;
                }
            }

            $lockedEmployee->update([
                'user_id' => $userId,
                'employee_number' => $data['employee_number'] ?? $lockedEmployee->employee_number,
                'nip' => array_key_exists('nip', $data) ? $data['nip'] : $lockedEmployee->nip,
                'employment_type' => $data['employment_type'] ?? $lockedEmployee->employment_type,
                'hire_date' => array_key_exists('hire_date', $data) ? $data['hire_date'] : $lockedEmployee->hire_date,
                'status_reason' => array_key_exists('status_reason', $data) ? $data['status_reason'] : $lockedEmployee->status_reason,
            ]);

            if (!empty($data['is_teacher']) || !empty($data['teacher'])) {
                $this->attachOrUpdateTeacherLocked($lockedEmployee, $data['teacher'] ?? []);
            }

            return $lockedEmployee->fresh([
                'profile',
                'user:id,profile_id,email,status',
                'teacher',
                'activeEmployeePositions.position',
            ]);
        });
    }

    public function attachOrUpdateTeacher(Employee $employee, array $data): Teacher
    {
        return DB::transaction(function () use ($employee, $data) {
            $lockedEmployee = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();

            return $this->attachOrUpdateTeacherLocked($lockedEmployee, $data);
        });
    }

    public function changeStatus(Employee $employee, string $targetStatus, array $data = [], ?User $actor = null): Employee
    {
        $reason = $data['reason'] ?? '';

        return match ($targetStatus) {
            Employee::STATUS_TERMINATED => $this->terminate(
                $employee,
                $data['termination_date'] ?? throw new InvalidArgumentException('Tanggal terminasi wajib diisi.'),
                $reason,
                $actor
            ),
            Employee::STATUS_INACTIVE => $this->deactivateTemporarily($employee, $reason, $actor),
            Employee::STATUS_SUSPENDED => $this->suspend($employee, $reason, $actor),
            Employee::STATUS_ACTIVE => $this->reactivate($employee, $reason !== '' ? $reason : 'Reaktivasi status pegawai', $actor),
            default => throw new InvalidArgumentException("Status tujuan '{$targetStatus}' tidak valid."),
        };
    }

    /**
     * Terminasi hubungan kerja: menutup jabatan aktif & jadwal kerja aktif per termination_date.
     */
    public function terminate(Employee $employee, string $terminationDate, string $reason, ?User $actor = null): Employee
    {
        return DB::transaction(function () use ($employee, $terminationDate, $reason, $actor) {
            $lockedEmployee = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();

            if ($lockedEmployee->isTerminated()) {
                throw new InvalidArgumentException('Pegawai sudah berstatus terminated.');
            }

            if (trim($reason) === '') {
                throw new InvalidArgumentException('Alasan terminasi wajib diisi.');
            }

            $termDate = Carbon::parse($terminationDate)->toDateString();

            $lockedEmployee->update([
                'status' => Employee::STATUS_TERMINATED,
                'is_active' => false,
                'termination_date' => $termDate,
                'status_reason' => $reason,
                'status_changed_at' => Carbon::now(),
                'status_changed_by' => $actor?->id,
            ]);

            // Tutup jabatan aktif yang berjalan pada/melampaui termination_date
            EmployeePosition::where('employee_id', $lockedEmployee->id)
                ->where('status', EmployeePosition::STATUS_ACTIVE)
                ->where('effective_from', '<=', $termDate)
                ->where(function ($q) use ($termDate) {
                    $q->whereNull('effective_until')
                        ->orWhere('effective_until', '>', $termDate);
                })
                ->update([
                    'effective_until' => $termDate,
                    'status' => EmployeePosition::STATUS_ENDED,
                ]);

            // Batalkan penugasan jabatan masa depan yang belum mulai
            EmployeePosition::where('employee_id', $lockedEmployee->id)
                ->where('status', EmployeePosition::STATUS_ACTIVE)
                ->where('effective_from', '>', $termDate)
                ->update([
                    'status' => EmployeePosition::STATUS_CANCELLED,
                    'is_primary' => false,
                ]);

            // Tutup jadwal kerja aktif yang masih berlaku melampaui termination_date
            EmployeeWorkSchedule::where('employee_id', $lockedEmployee->id)
                ->where('effective_from', '<=', $termDate)
                ->where(function ($q) use ($termDate) {
                    $q->whereNull('effective_until')
                        ->orWhere('effective_until', '>', $termDate);
                })
                ->update([
                    'effective_until' => $termDate,
                ]);

            return $lockedEmployee->fresh([
                'profile',
                'user:id,profile_id,email,status',
                'teacher',
                'employeePositions.position',
                'employeeWorkSchedules.workSchedule',
            ]);
        });
    }

    /**
     * Penonaktifan sementara: tidak mengakhiri jabatan maupun jadwal kerja.
     */
    public function deactivateTemporarily(Employee $employee, string $reason, ?User $actor = null): Employee
    {
        return $this->transitionTemporaryNonActive($employee, Employee::STATUS_INACTIVE, $reason, $actor);
    }

    /**
     * Penangguhan (skorsing): tidak mengakhiri jabatan maupun jadwal kerja.
     */
    public function suspend(Employee $employee, string $reason, ?User $actor = null): Employee
    {
        return $this->transitionTemporaryNonActive($employee, Employee::STATUS_SUSPENDED, $reason, $actor);
    }

    public function reactivate(Employee $employee, string $reason = 'Reaktivasi status pegawai', ?User $actor = null): Employee
    {
        return DB::transaction(function () use ($employee, $reason, $actor) {
            $lockedEmployee = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();

            if ($lockedEmployee->isTerminated()) {
                throw new InvalidArgumentException('Pegawai yang sudah diterminasi tidak dapat direaktivasi secara langsung.');
            }

            $lockedEmployee->update([
                'status' => Employee::STATUS_ACTIVE,
                'is_active' => true,
                'termination_date' => null,
                'status_reason' => $reason,
                'status_changed_at' => Carbon::now(),
                'status_changed_by' => $actor?->id,
            ]);

            return $lockedEmployee->fresh(['profile', 'user:id,profile_id,email,status', 'teacher', 'activeEmployeePositions.position']);
        });
    }

    protected function transitionTemporaryNonActive(Employee $employee, string $targetStatus, string $reason, ?User $actor = null): Employee
    {
        return DB::transaction(function () use ($employee, $targetStatus, $reason, $actor) {
            $lockedEmployee = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();

            if ($lockedEmployee->isTerminated()) {
                throw new InvalidArgumentException('Pegawai yang sudah diterminasi tidak dapat diubah ke status nonaktif sementara atau ditangguhkan.');
            }

            if (trim($reason) === '') {
                throw new InvalidArgumentException('Alasan perubahan status wajib diisi.');
            }

            $lockedEmployee->update([
                'status' => $targetStatus,
                'is_active' => false,
                'termination_date' => null,
                'status_reason' => $reason,
                'status_changed_at' => Carbon::now(),
                'status_changed_by' => $actor?->id,
            ]);

            return $lockedEmployee->fresh([
                'profile',
                'user:id,profile_id,email,status',
                'teacher',
                'activeEmployeePositions.position',
                'employeeWorkSchedules.workSchedule',
            ]);
        });
    }

    /**
     * Resolusi dan locking identitas dari user_profiles / users tanpa fabrikasi data palsu.
     *
     * @return array{0: UserProfile, 1: ?User}
     */
    protected function resolveAndLockIdentity(?int $profileId, ?int $userId): array
    {
        if (is_null($profileId) && is_null($userId)) {
            throw new InvalidArgumentException('Salah satu dari profile_id atau user_id wajib diisi.');
        }

        $user = null;
        if (!is_null($userId)) {
            $user = User::whereKey($userId)->lockForUpdate()->first();
            if (!$user) {
                throw new InvalidArgumentException('Akun pengguna (user_id) tidak ditemukan.');
            }

            $resolvedFromUser = $user->profile_id
                ?? UserProfile::where('user_id', $user->id)->value('id');

            if (is_null($profileId)) {
                if (is_null($resolvedFromUser)) {
                    throw new InvalidArgumentException('Akun pengguna belum memiliki data profil individu (user_profiles).');
                }
                $profileId = $resolvedFromUser;
            } elseif (!is_null($resolvedFromUser) && (int) $resolvedFromUser !== (int) $profileId) {
                throw new InvalidArgumentException('user_id dan profile_id merujuk ke individu yang berbeda.');
            }
        }

        $profile = UserProfile::whereKey($profileId)->lockForUpdate()->first();
        if (!$profile) {
            throw new InvalidArgumentException('Data profil individu (user_profiles) tidak ditemukan.');
        }

        if (is_null($user)) {
            $linkedUserId = User::where('profile_id', $profile->id)->value('id')
                ?? $profile->user_id;
            if (!is_null($linkedUserId)) {
                $user = User::whereKey($linkedUserId)->lockForUpdate()->first();
            }
        }

        return [$profile, $user];
    }

    protected function attachOrUpdateTeacherLocked(Employee $lockedEmployee, array $data): Teacher
    {
        if ($lockedEmployee->isTerminated()) {
            throw new InvalidArgumentException('Pegawai berstatus terminated tidak dapat didaftarkan/diubah profil gurunya.');
        }

        $existingByProfileOrUser = Teacher::query()
            ->where(function ($q) use ($lockedEmployee) {
                if (!is_null($lockedEmployee->profile_id)) {
                    $q->orWhere('profile_id', $lockedEmployee->profile_id);
                }
                if (!is_null($lockedEmployee->user_id)) {
                    $q->orWhere('user_id', $lockedEmployee->user_id);
                }
            })
            ->where(function ($q) use ($lockedEmployee) {
                $q->whereNull('employee_id')
                    ->orWhere('employee_id', '!=', $lockedEmployee->id);
            })
            ->first();

        if ($existingByProfileOrUser) {
            throw new InvalidArgumentException('Profil atau akun ini sudah terhubung dengan data guru lain yang tidak sinkron.');
        }

        $teacher = Teacher::where('employee_id', $lockedEmployee->id)->lockForUpdate()->first();

        $attributes = [
            'employee_id' => $lockedEmployee->id,
            'profile_id' => $lockedEmployee->profile_id,
            'user_id' => $lockedEmployee->user_id,
            'nuptk' => array_key_exists('nuptk', $data) ? $data['nuptk'] : $teacher?->nuptk,
        ];

        if ($teacher) {
            $teacher->update($attributes);

            return $teacher->fresh();
        }

        return Teacher::create($attributes);
    }
}

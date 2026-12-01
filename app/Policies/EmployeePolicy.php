<?php

namespace App\Policies;

use App\Models\Employee;
use App\Models\User;

class EmployeePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('admin');
    }

    public function view(User $user, Employee $employee): bool
    {
        if ($user->hasRole('admin')) {
            return true;
        }

        return $user->employee?->id === $employee->id;
    }

    public function create(User $user): bool
    {
        return $user->hasRole('admin');
    }

    public function update(User $user, Employee $employee): bool
    {
        return $user->hasRole('admin');
    }

    public function changeStatus(User $user, Employee $employee): bool
    {
        return $user->hasRole('admin');
    }

    public function manageTeacher(User $user, Employee $employee): bool
    {
        return $user->hasRole('admin');
    }
}

<?php

namespace App\Policies;

use App\Models\EmployeePosition;
use App\Models\User;

class EmployeePositionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('admin');
    }

    public function view(User $user, EmployeePosition $employeePosition): bool
    {
        if ($user->hasRole('admin')) {
            return true;
        }

        return $user->employee?->id === $employeePosition->employee_id;
    }

    public function create(User $user): bool
    {
        return $user->hasRole('admin');
    }

    public function end(User $user, EmployeePosition $employeePosition): bool
    {
        return $user->hasRole('admin');
    }

    public function cancel(User $user, EmployeePosition $employeePosition): bool
    {
        return $user->hasRole('admin');
    }

    public function change(User $user, EmployeePosition $employeePosition): bool
    {
        return $user->hasRole('admin');
    }
}

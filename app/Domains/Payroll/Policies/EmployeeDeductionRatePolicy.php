<?php

namespace App\Domains\Payroll\Policies;

use App\Domains\Payroll\Models\EmployeeDeductionRate;
use App\Domains\Users\Models\User;
use App\Support\Policies\BasePolicy;

/**
 * An employee's own contribution values follow the employee: whoever may view or edit the
 * employee may view or change them. Records are scoped to the current organization by route
 * model binding.
 */
class EmployeeDeductionRatePolicy extends BasePolicy
{
    public function view(User $user, EmployeeDeductionRate $rate): bool
    {
        $employee = $rate->employee;

        return $employee !== null && $user->can('view', $employee);
    }

    public function update(User $user, EmployeeDeductionRate $rate): bool
    {
        $employee = $rate->employee;

        return $employee !== null && $user->can('update', $employee);
    }

    public function delete(User $user, EmployeeDeductionRate $rate): bool
    {
        return $this->update($user, $rate);
    }
}

<?php

namespace App\Domains\Payroll\Requests;

use App\Domains\Organizations\Services\CurrentOrganization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEmployeeRequest extends FormRequest
{
    use EmployeeRules {
        rules as private employeeRules;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $organization = app(CurrentOrganization::class);

        return $this->employeeRules() + [
            // Start from another employee's contribution profile (their own values at the entry date).
            'copy_profile_from' => ['nullable', 'uuid', Rule::exists('employees', 'id')
                ->where('organization_id', $organization->isBound() ? $organization->id() : null)
                ->whereNull('deleted_at')],
        ];
    }
}

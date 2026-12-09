<?php

namespace App\Domains\Payroll\Controllers;

use App\Domains\Organizations\Services\CurrentOrganization;
use App\Domains\Payroll\Actions\CreateEmployeeAction;
use App\Domains\Payroll\Actions\GenerateSalaryCertificateAction;
use App\Domains\Payroll\Actions\UpdateEmployeeAction;
use App\Domains\Payroll\Controllers\Concerns\EnsuresPayrollWritable;
use App\Domains\Payroll\DTOs\CreateEmployeeData;
use App\Domains\Payroll\DTOs\UpdateEmployeeData;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Payroll\Queries\DeductionRateSetQuery;
use App\Domains\Payroll\Queries\EmployeeDeductionRateQuery;
use App\Domains\Payroll\Queries\EmployeeQuery;
use App\Domains\Payroll\Requests\StoreEmployeeRequest;
use App\Domains\Payroll\Requests\UpdateEmployeeRequest;
use App\Http\Controllers\Controller;
use App\Support\FeatureFlag;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Employee record CRUD within the payroll module.
 */
class EmployeeController extends Controller
{
    use EnsuresPayrollWritable;

    public function index(Request $request, CurrentOrganization $currentOrg): Response
    {
        $this->authorize('viewAny', Employee::class);

        return Inertia::render('Payroll/Employees/Index', [
            'employees' => EmployeeQuery::list($request),
            'payrollWritable' => FeatureFlag::enabledForOrg('payroll', $currentOrg->get())
                && $request->user()->can('create', Employee::class),
        ]);
    }

    public function create(CurrentOrganization $currentOrg): Response
    {
        $this->ensurePayrollWritable($currentOrg->get());
        $this->authorize('create', Employee::class);

        return Inertia::render('Payroll/Employees/Create', [
            'deductionRateCodes' => DeductionRateSetQuery::codes(),
            // Employees whose contribution profile a new one can start from.
            'profileSources' => Employee::query()->orderBy('last_name')->get(['id', 'first_name', 'last_name', 'deduction_rate_code'])
                ->map(fn (Employee $e) => ['id' => $e->id, 'name' => $e->fullName(), 'code' => $e->deduction_rate_code])->values(),
            'withholdingTaxEnabled' => FeatureFlag::enabledForOrg('withholding_tax', $currentOrg->get()),
        ]);
    }

    public function store(StoreEmployeeRequest $request, CurrentOrganization $currentOrg, CreateEmployeeAction $action): RedirectResponse
    {
        $this->ensurePayrollWritable($currentOrg->get());
        $this->authorize('create', Employee::class);

        $validated = $request->validated();
        $validated['organization_id'] = $currentOrg->id();

        $employee = DB::transaction(function () use ($action, $validated): Employee {
            $employee = $action->execute(CreateEmployeeData::fromArray($validated));
            // Profile taken over from another employee: their own values valid at the entry date.
            if (! empty($validated['copy_profile_from'])) {
                $source = Employee::query()->whereKey((string) $validated['copy_profile_from'])->firstOrFail();
                EmployeeDeductionRateQuery::copyFrom($source, $employee, $employee->entry_date->copy()->startOfMonth()->toDateString());
            }

            return $employee;
        });

        return redirect()->route('payroll.employees.show', $employee)
            ->with('success', __('app.employee_created'));
    }

    public function show(Employee $employee): Response
    {
        $this->authorize('view', $employee);

        $employee->makeVisible(['ahv_number', 'date_of_birth']);
        $employee->load(['salarySlips' => fn ($query) => $query->with('employee')
            ->orderByDesc('period_year')
            ->orderByDesc('period_month')]);
        $salarySlips = $employee->salarySlips;

        $profileDate = rescue(fn () => request()->date('date')?->toDateString(), null, false) ?? now()->toDateString();

        return Inertia::render('Payroll/Employees/Show', [
            'employee' => $employee,
            // Contributions on a date: the rate set's lines with the employee's own values.
            'profileDate' => $profileDate,
            'profile' => EmployeeDeductionRateQuery::profile($employee, $profileDate),
            'profileHistory' => EmployeeDeductionRateQuery::history($employee)->map(fn ($v) => [
                'id' => $v->id, 'code' => $v->code, 'rate' => $v->rate, 'amount' => $v->amount,
                'date_from' => $v->date_from->toDateString(), 'date_to' => $v->date_to?->toDateString(), 'note' => $v->note,
            ])->values(),
            'profileCodes' => EmployeeDeductionRateQuery::lineCodes($employee),
            'canEditProfile' => request()->user()?->can('update', $employee) ?? false,
            'salarySlips' => $salarySlips,
            'certificateYears' => $salarySlips
                ->whereNotNull('posted_at')
                ->pluck('period_year')
                ->unique()
                ->sortDesc()
                ->values(),
            'payrollWritable' => FeatureFlag::enabledForOrg('payroll', $employee->organization),
            // What a salary certificate still needs (it is refused until then).
            'certificateMissing' => GenerateSalaryCertificateAction::missingData($employee),
        ]);
    }

    public function edit(Employee $employee): Response
    {
        $this->ensurePayrollWritable($employee->organization);
        $this->authorize('update', $employee);

        $employee->makeVisible(['ahv_number', 'date_of_birth']);

        return Inertia::render('Payroll/Employees/Edit', [
            'employee' => $employee,
            'deductionRateCodes' => DeductionRateSetQuery::codes(),
            'withholdingTaxEnabled' => FeatureFlag::enabledForOrg('withholding_tax', $employee->organization),
        ]);
    }

    public function update(UpdateEmployeeRequest $request, Employee $employee, UpdateEmployeeAction $action): RedirectResponse
    {
        $this->ensurePayrollWritable($employee->organization);
        $this->authorize('update', $employee);

        $action->execute($employee, UpdateEmployeeData::fromArray($request->validated()));

        return redirect()->route('payroll.employees.show', $employee)
            ->with('success', __('app.employee_updated'));
    }

    public function destroy(Employee $employee): RedirectResponse
    {
        $this->ensurePayrollWritable($employee->organization);
        $this->authorize('delete', $employee);

        $employee->delete();

        return redirect()->route('payroll.employees.index')
            ->with('success', __('app.employee_deleted'));
    }
}

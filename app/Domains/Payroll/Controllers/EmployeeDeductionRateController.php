<?php

namespace App\Domains\Payroll\Controllers;

use App\Domains\Payroll\Controllers\Concerns\EnsuresPayrollWritable;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Payroll\Models\EmployeeDeductionRate;
use App\Domains\Payroll\Queries\EmployeeDeductionRateQuery;
use App\Domains\Payroll\Requests\EmployeeDeductionRateRequest;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An employee's own contribution values ("profil de cotisations"). Slips already calculated keep
 * the values they were calculated with (their snapshot); a new or recalculated slip uses these.
 */
class EmployeeDeductionRateController extends Controller
{
    use EnsuresPayrollWritable;

    public function store(EmployeeDeductionRateRequest $request, Employee $employee): RedirectResponse
    {
        $this->ensurePayrollWritable($employee->organization);
        $this->authorize('update', $employee);

        DB::transaction(function () use ($request, $employee): void {
            Employee::query()->whereKey($employee->id)->lockForUpdate()->first(); // one change at a time per employee
            $data = $this->values($request);
            $this->ensureNoOverlap($employee, $data, null);
            $superseded = EmployeeDeductionRateQuery::supersededBy($employee, $data['code'], $data['date_from'], $data['date_to']);
            $superseded?->update(['date_to' => EmployeeDeductionRateQuery::dayBefore($data['date_from'])]);
            EmployeeDeductionRate::create($data + ['organization_id' => $employee->organization_id, 'employee_id' => $employee->id]);
        });

        return back()->with('success', __('app.employee_deduction_rate_saved'));
    }

    public function update(EmployeeDeductionRateRequest $request, EmployeeDeductionRate $employeeDeductionRate): RedirectResponse
    {
        $employee = $employeeDeductionRate->employee;
        abort_if($employee === null, 404);
        $this->ensurePayrollWritable($employee->organization);
        $this->authorize('update', $employee);

        DB::transaction(function () use ($request, $employee, $employeeDeductionRate): void {
            Employee::query()->whereKey($employee->id)->lockForUpdate()->first();
            $data = $this->values($request);
            $this->ensureNoOverlap($employee, $data, $employeeDeductionRate->id);
            $superseded = EmployeeDeductionRateQuery::supersededBy($employee, $data['code'], $data['date_from'], $data['date_to'], $employeeDeductionRate->id);
            $superseded?->update(['date_to' => EmployeeDeductionRateQuery::dayBefore($data['date_from'])]);
            $employeeDeductionRate->update($data);
        });

        return back()->with('success', __('app.employee_deduction_rate_saved'));
    }

    public function destroy(EmployeeDeductionRate $employeeDeductionRate): RedirectResponse
    {
        $employee = $employeeDeductionRate->employee;
        abort_if($employee === null, 404);
        $this->ensurePayrollWritable($employee->organization);
        $this->authorize('update', $employee);
        $employeeDeductionRate->delete();

        return back()->with('success', __('app.employee_deduction_rate_deleted'));
    }

    /**
     * The overlap check again, under the employee lock: two identical requests at once must not
     * both pass the validation done before the lock.
     *
     * @param  array{code: string, rate: string|null, amount: string|null, date_from: string, date_to: string|null, note: string|null}  $data
     */
    private function ensureNoOverlap(Employee $employee, array $data, ?int $ignoreId): void
    {
        if (EmployeeDeductionRateQuery::overlapping($employee, $data['code'], $data['date_from'], $data['date_to'], $ignoreId)->isNotEmpty()
            || EmployeeDeductionRate::query()->where('employee_id', $employee->id)->where('code', $data['code'])
                ->where('date_from', $data['date_from'])->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))->exists()) {
            throw ValidationException::withMessages(['date_from' => __('app.employee_deduction_rate_overlap')]);
        }
    }

    /**
     * @return array{code: string, rate: string|null, amount: string|null, date_from: string, date_to: string|null, note: string|null}
     */
    private function values(EmployeeDeductionRateRequest $request): array
    {
        $v = $request->validated();
        $isAmount = $v['method'] === 'amount';

        return [
            'code' => (string) $v['code'],
            'rate' => $isAmount ? null : (string) $v['rate'],
            'amount' => $isAmount ? (string) $v['amount'] : null,
            'date_from' => (string) $v['date_from'],
            'date_to' => isset($v['date_to']) && $v['date_to'] !== '' ? (string) $v['date_to'] : null,
            'note' => $v['note'] ?? null,
        ];
    }
}

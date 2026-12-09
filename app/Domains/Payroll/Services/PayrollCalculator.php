<?php

namespace App\Domains\Payroll\Services;

use App\Domains\Payroll\Contracts\SourceTaxServiceInterface;
use App\Domains\Payroll\Models\DeductionRate;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Payroll\Models\SalarySlip;
use App\Domains\Payroll\Queries\DeductionRateSetQuery;
use App\Domains\Payroll\Queries\EmployeeDeductionRateQuery;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;

/**
 * Calculates employee salary slips including gross-to-net computation,
 * Swiss social deductions, and pro-rata handling for partial months.
 */
class PayrollCalculator
{
    public function __construct(
        private SwissDeductionService $deductionService,
        private SourceTaxServiceInterface $sourceTax,
    ) {}

    // ──────────────────────────────────────────────────────────────
    //  Calculation
    // ──────────────────────────────────────────────────────────────

    /**
     * Calculate salary for a given employee and period.
     * Handles pro-rata for partial months (entry/exit mid-month).
     *
     * $reimbursementAmount is the manual amount (booked on the general expense
     * account); $reimbursementItems are items already resolved by the
     * ReimbursementSourceInterface and are added to it.
     *
     * @param  list<array{id: string, date: string, label: string, amount: string, account_code: string}>  $reimbursementItems
     * @param  list<array{code: string, amount: string, period: string, source_slip_id: string, note?: string|null}>  $corrections  Corrections of earlier posted months
     */
    public function calculate(
        Employee $employee,
        int $month,
        int $year,
        int $unpaidLeaveDays = 0,
        string $reimbursementAmount = '0.00',
        array $reimbursementItems = [],
        array $corrections = [],
    ): SalarySlip {
        $period = Carbon::create($year, $month, 1);
        $baseSalary = $this->proRataGross($employee, $month, $year);
        if ($unpaidLeaveDays < 0 || $unpaidLeaveDays > $period->daysInMonth) {
            throw new \InvalidArgumentException('Unpaid leave days must be within the selected calendar month.');
        }

        $unpaidLeaveAmount = $unpaidLeaveDays > 0
            ? Money::divideRounded(
                Money::multiply($baseSalary, (string) $unpaidLeaveDays),
                (string) $period->daysInMonth,
            )
            : '0.00';
        $thirteenthSalary = $employee->has_thirteenth_salary && $month === 12
            ? $baseSalary
            : '0.00';

        if (! is_numeric($reimbursementAmount) || (float) $reimbursementAmount < 0) {
            throw new \InvalidArgumentException('Reimbursement amount must be a non-negative number.');
        }

        $reimbursementAmount = Money::normalize($reimbursementAmount);
        foreach ($reimbursementItems as $item) {
            $reimbursementAmount = Money::add($reimbursementAmount, $item['amount']);
        }
        $grossSalary = Money::subtract(
            Money::add($baseSalary, $thirteenthSalary),
            $unpaidLeaveAmount,
        );

        // The set whose code matches the employee's and whose date range
        // covers this payroll period is resolved automatically — the same
        // code can point to a different set (different rates) each year
        // without anything changing on the employee record. Throws when the
        // organization has sets but none applies; null (built-in defaults)
        // only when it has no set at all.
        $set = DeductionRateSetQuery::forEmployee($employee, $period->toDateString());
        $rates = $set?->rates()->where('is_active', true)->get();
        // The employee's own values (profile) for the period replace the set's: a rate, or a fixed
        // monthly amount (LPP), scaled to the part of the month worked and paid. The set still gives
        // each line's name, account and certificate box.
        $paid = Money::subtract($baseSalary, $unpaidLeaveAmount);
        $own = $rates === null ? ['fixed' => [], 'codes' => []] : EmployeeDeductionRateQuery::apply($employee, $period->toDateString(), $rates, $paid, Money::normalize((string) $employee->gross_salary));
        $fixedAmounts = $own['fixed'];
        $deductions = $this->deductionService->calculateDeductions($grossSalary, $rates, $fixedAmounts);
        // Corrections of earlier months: signed amounts on lines of the set, in the totals and net.
        $corrections = $this->corrections($corrections, $rates, $employee, $period);
        // All corrections of a line summed first, then compared with the month's own amount.
        $booked = [];
        foreach ($corrections as $correction) {
            $booked[$correction['code']] = Money::add($booked[$correction['code']] ?? ($deductions[$correction['code']] ?? Money::zero()), $correction['amount']);
        }
        foreach ($booked as $code => $amount) {
            if (Money::compare($amount, Money::zero()) < 0) {
                throw new \DomainException(__('app.payroll_correction_exceeds_month', ['code' => $code, 'name' => $employee->fullName()]));
            }
        }
        foreach ($corrections as $correction) {
            $side = $correction['type'] === 'employer' ? 'total_employer' : 'total_employee';
            $deductions[$side] = Money::add($deductions[$side], $correction['amount']);
            if ($correction['type'] !== 'employer') {
                $deductions['net_salary'] = Money::subtract($deductions['net_salary'], $correction['amount']);
            }
        }
        $deductions['base_salary'] = $baseSalary;
        $deductions['thirteenth_salary'] = $thirteenthSalary;
        $deductions['unpaid_leave_days'] = $unpaidLeaveDays;
        $deductions['unpaid_leave_amount'] = $unpaidLeaveAmount;
        $deductions['reimbursement_amount'] = $reimbursementAmount;
        $deductions['net_salary'] = Money::add($deductions['net_salary'], $reimbursementAmount);

        $slip = new SalarySlip([
            'employee_id' => $employee->id,
            'organization_id' => $employee->organization_id,
            'period_month' => $month,
            'period_year' => $year,
            'gross_salary' => $grossSalary,
            'net_salary' => $deductions['net_salary'],
            'deductions' => $deductions,
            'deduction_snapshot' => [
                'set_id' => $set?->id,
                'set_code' => $set?->code,
                'lines' => DeductionRateSetQuery::snapshotLines($rates, $fixedAmounts, $grossSalary, $own['codes']),
            ],
            'adjustments' => [
                'base_salary' => $baseSalary,
                'thirteenth_salary' => $thirteenthSalary,
                'unpaid_leave_days' => $unpaidLeaveDays,
                'unpaid_leave_amount' => $unpaidLeaveAmount,
                'reimbursement_amount' => $reimbursementAmount,
                ...($reimbursementItems !== [] ? ['reimbursement_items' => $reimbursementItems] : []),
                ...($corrections !== [] ? ['corrections' => $corrections] : []),
            ],
            'employee_snapshot' => [
                'first_name' => (string) $employee->first_name,
                'last_name' => (string) $employee->last_name,
                'email' => $employee->email,
                'ahv_number' => $employee->ahv_number
                    ? Crypt::encryptString($employee->ahv_number)
                    : null,
                'ahv_number_encrypted' => true,
                'iban' => $employee->iban
                    ? Crypt::encryptString($employee->iban)
                    : null,
                'iban_encrypted' => true,
                'address' => $employee->address,
                'postal_code' => $employee->postal_code,
                'city' => $employee->city,
                'country' => $employee->country,
            ],
        ]);

        $this->sourceTax->applyToSlip($slip, $employee);
        $sourceTaxAmount = Money::normalize((string) ($slip->source_tax_amount ?? '0.00'));
        $deductions['source_tax'] = $sourceTaxAmount;
        $deductions['net_salary'] = Money::subtract($deductions['net_salary'], $sourceTaxAmount);

        $slip->forceFill([
            'net_salary' => $deductions['net_salary'],
            'deductions' => $deductions,
        ]);

        return $slip;
    }

    // ──────────────────────────────────────────────────────────────
    //  Helpers
    // ──────────────────────────────────────────────────────────────

    /**
     * Calculate pro-rata gross salary for partial months.
     */
    private function proRataGross(Employee $employee, int $month, int $year): string
    {
        $periodStart = Carbon::create($year, $month, 1)->startOfMonth();
        $periodEnd = $periodStart->copy()->endOfMonth()->startOfDay();
        $totalDays = $periodStart->daysInMonth;

        $effectiveStart = $periodStart->copy();
        $effectiveEnd = $periodEnd->copy();

        if ($employee->entry_date->greaterThan($periodEnd)
            || ($employee->exit_date && $employee->exit_date->lessThan($periodStart))) {
            return Money::zero();
        }

        // Employee started mid-month
        if ($employee->entry_date->greaterThan($periodStart) && $employee->entry_date->lessThanOrEqualTo($periodEnd)) {
            $effectiveStart = $employee->entry_date->copy();
        }

        // Employee exited mid-month
        if ($employee->exit_date && $employee->exit_date->greaterThanOrEqualTo($periodStart) && $employee->exit_date->lessThan($periodEnd)) {
            $effectiveEnd = $employee->exit_date->copy();
        }

        $workedDays = $effectiveStart->diffInDays($effectiveEnd) + 1;

        if ($workedDays >= $totalDays) {
            return $employee->gross_salary;
        }

        // Pro-rata: gross * workedDays / totalDays
        return Money::divideRounded(
            Money::multiply($employee->gross_salary, (string) $workedDays),
            (string) $totalDays,
        );
    }

    /**
     * Normalise corrections: each must name a line of the slip's set (its account is credited).
     *
     * @param  list<array{code: string, amount: string, period: string, source_slip_id: string, note?: string|null}>  $corrections
     * @param  Collection<int, DeductionRate>|null  $rates
     * @return list<array{code: string, name: string, type: string, amount: string, period: string, source_slip_id: string, note: string|null}>
     */
    private function corrections(array $corrections, ?Collection $rates, Employee $employee, Carbon $period): array
    {
        $lines = $rates?->keyBy('code') ?? collect();
        $normalised = [];
        foreach ($corrections as $correction) {
            $line = $lines->get($correction['code']);
            if ($line === null) {
                throw new \DomainException(__('app.payroll_correction_line_missing', [
                    'name' => $employee->fullName(), 'code' => $correction['code'], 'period' => $period->format('m.Y'),
                ]));
            }
            /** @var numeric-string $amount */
            $amount = (string) $correction['amount'];
            $normalised[] = [
                'code' => (string) $correction['code'],
                'name' => (string) $line->name,
                'type' => (string) $line->type,
                // Signed (a refund is negative): Money::normalize only takes positive amounts.
                'amount' => bcadd($amount, '0', 2),
                'period' => (string) $correction['period'],
                'source_slip_id' => (string) $correction['source_slip_id'],
                'note' => $correction['note'] ?? null,
            ];
        }

        return $normalised;
    }
}

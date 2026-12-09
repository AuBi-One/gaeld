<?php

namespace App\Domains\Payroll\Services;

use App\Domains\Payroll\Models\Employee;
use App\Domains\Payroll\Models\SalarySlip;
use App\Support\Money;

/**
 * Correcting a posted (paid) month on a later slip: the month is recalculated with the rates
 * and the employee's own values as they are now, and the difference per line, less what later
 * slips already corrected for it, is proposed. The posted month itself never changes.
 */
class SalarySlipCorrection
{
    public function __construct(private PayrollCalculator $calculator) {}

    /**
     * The month as it should have been (not saved): for the corrected statement.
     */
    public function recalculated(SalarySlip $source): SalarySlip
    {
        $employee = Employee::withTrashed()->withoutGlobalScopes()
            ->where('organization_id', $source->organization_id)->findOrFail($source->employee_id);
        $adjustments = (array) $source->adjustments;
        $deductions = (array) $source->deductions;
        // The month as it was paid: its salary, 13th and rate set, not today's (a raise or a new set
        // since then is not a correction). Migrated slips keep these in `deductions`. In memory
        // only; the employee is never saved here.
        $thirteenth = (string) ($adjustments['thirteenth_salary'] ?? $deductions['thirteenth_salary'] ?? '0.00');
        $employee->has_thirteenth_salary = Money::isPositive($thirteenth);
        $snapshotCode = $source->deduction_snapshot['set_code'] ?? null;
        if (is_string($snapshotCode) && $snapshotCode !== '') {
            $employee->deduction_rate_code = $snapshotCode;
        }
        $calculate = fn (): SalarySlip => $this->calculator->calculate(
            $employee,
            $source->period_month,
            $source->period_year,
            (int) ($adjustments['unpaid_leave_days'] ?? 0),
            (string) ($adjustments['reimbursement_amount'] ?? '0.00'),
        );
        $fresh = $calculate();
        $paidBase = (string) ($adjustments['base_salary'] ?? $deductions['base_salary'] ?? $fresh->deductions['base_salary']);
        $freshBase = (string) $fresh->deductions['base_salary'];
        if (Money::compare($paidBase, $freshBase) !== 0 && Money::isPositive($freshBase)) {
            // Pro rata is linear in the monthly salary: scale it so the month's base comes back.
            $employee->gross_salary = Money::divideRounded(Money::multiply((string) $employee->gross_salary, $paidBase), $freshBase);
            $fresh = $calculate();
        }
        // Only the rates may differ: if the salary itself cannot be reproduced (dates changed, a
        // cent of pro-rata rounding, an unusual migrated month), no correction is proposed.
        if (Money::compare((string) $fresh->gross_salary, (string) $source->gross_salary) !== 0) {
            throw new \DomainException(__('app.payroll_correction_not_reproducible'));
        }

        return $fresh;
    }

    /**
     * The corrections still due for a posted month, by line (signed: negative = the employee or
     * employer paid too much).
     *
     * @return list<array{code: string, name: string, type: string, old: string, new: string, already: string, amount: string, period: string, source_slip_id: string}>
     */
    public function propose(SalarySlip $source): array
    {
        if ($source->posted_at === null) {
            throw new \DomainException(__('app.payroll_correction_source_not_posted'));
        }
        $fresh = $this->recalculated($source);
        $old = $source->chargeAmounts();
        $new = $fresh->chargeAmounts();
        $already = $this->alreadyCorrected($source);
        $lines = $fresh->rateLines() + $source->rateLines();
        $period = sprintf('%04d-%02d', $source->period_year, $source->period_month);

        $proposal = [];
        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $code) {
            $was = $old[$code] ?? Money::zero();
            $is = $new[$code] ?? Money::zero();
            $done = $already[$code] ?? Money::zero();
            $due = Money::subtract(Money::subtract($is, $was), $done);
            if (Money::isZero($due)) {
                continue;
            }
            $proposal[] = [
                'code' => (string) $code,
                'name' => (string) ($lines[$code]['name'] ?? $code),
                'type' => (string) ($lines[$code]['type'] ?? (str_ends_with((string) $code, '_employer') ? 'employer' : 'employee')),
                'old' => $was,
                'new' => $is,
                'already' => $done,
                'amount' => $due,
                'period' => $period,
                'source_slip_id' => (string) $source->id,
            ];
        }

        return $proposal;
    }

    /**
     * What other slips of the employee already corrected for this month, by code.
     *
     * @return array<string, string>
     */
    private function alreadyCorrected(SalarySlip $source): array
    {
        $done = [];
        $slips = SalarySlip::withoutGlobalScopes()
            ->where('organization_id', $source->organization_id)
            ->where('employee_id', $source->employee_id)
            ->whereKeyNot($source->id)
            ->get();
        foreach ($slips as $slip) {
            foreach ($slip->corrections() as $correction) {
                if ($correction['source_slip_id'] === (string) $source->id) {
                    $done[$correction['code']] = Money::add($done[$correction['code']] ?? Money::zero(), $correction['amount']);
                }
            }
        }

        return $done;
    }
}

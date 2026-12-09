<?php

namespace App\Domains\Payroll\Queries;

use App\Domains\Payroll\Models\DeductionRate;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Payroll\Models\EmployeeDeductionRate;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * An employee's personal values for rate-set lines ("profil de cotisations"), by period.
 */
class EmployeeDeductionRateQuery
{
    /**
     * The personal values valid on a date, by line code.
     *
     * @return array<string, EmployeeDeductionRate>
     */
    public static function forDate(Employee $employee, string $date): array
    {
        return EmployeeDeductionRate::withoutGlobalScopes()
            ->where('organization_id', $employee->organization_id)
            ->where('employee_id', $employee->id)
            ->where('date_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('date_to')->orWhere('date_to', '>=', $date))
            ->orderBy('date_from')
            ->get()
            ->keyBy('code')
            ->all();
    }

    /**
     * Every personal value of the employee, newest first within each line.
     *
     * @return Collection<int, EmployeeDeductionRate>
     */
    public static function history(Employee $employee): Collection
    {
        return EmployeeDeductionRate::query()
            ->where('employee_id', $employee->id)
            ->orderBy('code')
            ->orderByDesc('date_from')
            ->get();
    }

    /**
     * Periods of the employee and line that overlap [$from, $to] ($to null = open-ended),
     * the open-ended one a new value takes over from excepted.
     *
     * @return Collection<int, EmployeeDeductionRate>
     */
    public static function overlapping(Employee $employee, string $code, string $from, ?string $to, ?int $ignoreId = null): Collection
    {
        $superseded = self::supersededBy($employee, $code, $from, $to);

        return EmployeeDeductionRate::query()
            ->where('employee_id', $employee->id)
            ->where('code', $code)
            ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
            ->when($superseded !== null, fn ($q) => $q->whereKeyNot($superseded->id))
            ->when($to !== null, fn ($q) => $q->where('date_from', '<=', $to))
            ->where(fn ($q) => $q->whereNull('date_to')->orWhere('date_to', '>=', $from))
            ->get();
    }

    /**
     * The open-ended value an open-ended new one starting on $from replaces: it is closed on
     * the day before. A value with an end date replaces nothing.
     */
    public static function supersededBy(Employee $employee, string $code, string $from, ?string $to, ?int $ignoreId = null): ?EmployeeDeductionRate
    {
        if ($to !== null) {
            return null;
        }

        return EmployeeDeductionRate::query()
            ->where('employee_id', $employee->id)
            ->where('code', $code)
            ->whereNull('date_to')
            ->where('date_from', '<', $from)
            ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
            ->first();
    }

    /**
     * Copy another employee's values valid on $date to $employee, starting on $date.
     */
    public static function copyFrom(Employee $source, Employee $employee, string $date): int
    {
        $count = 0;
        // Only lines the new employee's set has: anything else would stop their payroll.
        $codes = array_keys(self::lineCodes($employee));
        foreach (self::forDate($source, $date) as $value) {
            if (! in_array($value->code, $codes, true)) {
                continue;
            }
            EmployeeDeductionRate::create([
                'organization_id' => $employee->organization_id,
                'employee_id' => $employee->id,
                'code' => $value->code,
                'rate' => $value->rate,
                'amount' => $value->amount,
                'date_from' => $date,
                'date_to' => null,
                'note' => $value->note,
            ]);
            $count++;
        }

        return $count;
    }

    public static function dayBefore(string $date): string
    {
        return Carbon::parse($date)->subDay()->toDateString();
    }

    /**
     * The employee's contributions on a date: each line of the applicable set, with the
     * employee's own value where there is one. Null set: none applies (or no set at all).
     *
     * @return array{set_code: string|null, set_title: string|null, lines: list<array{code: string, name: string, type: string, set_rate: string, own: array{id: int, rate: string|null, amount: string|null, date_from: string, date_to: string|null}|null}>}
     */
    public static function profile(Employee $employee, string $date): array
    {
        $set = DeductionRateSetQuery::resolve((string) $employee->organization_id, $employee->deduction_rate_code, $date);
        $own = self::forDate($employee, $date);
        $lines = [];
        foreach ($set === null ? [] : $set->rates()->where('is_active', true)->orderBy('type')->orderBy('name')->get() as $rate) {
            $value = $own[$rate->code] ?? null;
            $lines[] = [
                'code' => $rate->code,
                'name' => $rate->name,
                'type' => $rate->type,
                'set_rate' => (string) $rate->rate,
                'own' => $value === null ? null : [
                    'id' => $value->id,
                    'rate' => $value->rate,
                    'amount' => $value->amount,
                    'date_from' => $value->date_from->toDateString(),
                    'date_to' => $value->date_to?->toDateString(),
                ],
            ];
        }

        return ['set_code' => $set?->code, 'set_title' => $set?->title, 'lines' => $lines];
    }

    /**
     * Line codes an employee's own value can be given for: the lines of every set of the
     * employee's code (any period), with their names.
     *
     * @return array<string, string>
     */
    public static function lineCodes(Employee $employee): array
    {
        return DeductionRate::query()
            ->where('is_active', true)
            ->whereHas('set', fn ($q) => $q->where('code', $employee->deduction_rate_code))
            ->orderBy('name')
            ->pluck('name', 'code')
            ->map(fn ($name): string => (string) $name)
            ->all();
    }

    /**
     * Apply the employee's own values valid on $date to the set's active lines: a rate replaces
     * the line's rate on the (unsaved) model, a fixed amount is returned by code, scaled by
     * $paid / $full (the part of a full month worked and paid: entry/exit mid-month, unpaid leave).
     *
     * @param  \Illuminate\Support\Collection<int, DeductionRate>  $rates
     * @return array{fixed: array<string, string>, codes: list<string>}
     *
     * @throws \DomainException when an own value names a line the set does not have
     */
    public static function apply(Employee $employee, string $date, \Illuminate\Support\Collection $rates, ?string $paid = null, ?string $full = null): array
    {
        $personal = self::forDate($employee, $date);
        $unknown = array_diff(array_keys($personal), $rates->pluck('code')->all());
        if ($unknown !== []) {
            throw new \DomainException(__('app.employee_deduction_rate_not_in_set', [
                'name' => $employee->fullName(), 'codes' => implode(', ', $unknown), 'period' => Carbon::parse($date)->format('m.Y'),
            ]));
        }
        $fixed = [];
        foreach ($rates as $rate) {
            $own = $personal[$rate->code] ?? null;
            if ($own === null) {
                continue;
            }
            if ($own->isFixedAmount()) {
                $amount = Money::normalize((string) $own->amount);
                $fixed[$rate->code] = $paid === null || $full === null || Money::compare($paid, $full) === 0
                    ? $amount
                    : (Money::isPositive($full) ? Money::divideRounded(Money::multiply($amount, $paid), $full) : Money::zero());
            } else {
                $rate->rate = (string) $own->rate; // in memory only, never saved
            }
        }

        return ['fixed' => $fixed, 'codes' => array_keys($personal)];
    }

    /**
     * Whether a line may carry a fixed monthly amount: LPP lines only (certificate box 10 or an
     * lpp code). Other contributions follow the salary (13th month, ceilings).
     */
    public static function allowsFixedAmount(string $code, ?string $certificateBox): bool
    {
        return $certificateBox === '10' || str_starts_with($code, 'lpp');
    }
}

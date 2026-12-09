<?php

namespace App\Domains\Payroll\Requests;

use App\Domains\Payroll\Models\DeductionRate;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Payroll\Models\EmployeeDeductionRate;
use App\Domains\Payroll\Queries\EmployeeDeductionRateQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * An employee's own value for one line of the rate set: a rate in % or a fixed monthly amount,
 * from a date (and optionally to a date). Periods of one line never overlap; an open-ended new
 * value closes the open-ended one it follows.
 */
class EmployeeDeductionRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the controller authorises on the employee
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $employee = $this->employee();

        return [
            'code' => ['required', 'string', Rule::in(array_keys(EmployeeDeductionRateQuery::lineCodes($employee)))],
            'method' => ['required', Rule::in(['rate', 'amount'])],
            'rate' => ['nullable', 'required_if:method,rate', 'numeric', 'decimal:0,4', 'min:0', 'max:99.9999'],
            'amount' => ['nullable', 'required_if:method,amount', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999'],
            'date_from' => ['required', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            // Payroll takes the value valid on the 1st of the month: periods are whole months.
            $from = Carbon::parse((string) $this->input('date_from'));
            if ($from->day !== 1) {
                $validator->errors()->add('date_from', __('app.employee_deduction_rate_from_first'));
            }
            if ($this->filled('date_to') && ! Carbon::parse((string) $this->input('date_to'))->isLastOfMonth()) {
                $validator->errors()->add('date_to', __('app.employee_deduction_rate_to_last'));
            }
            if ($this->input('method') === 'amount') {
                $employee = $this->employee();
                $box = DeductionRate::query()->where('code', (string) $this->input('code'))->where('is_active', true)
                    ->whereHas('set', fn ($q) => $q->where('code', $employee->deduction_rate_code))->value('certificate_box');
                if (! EmployeeDeductionRateQuery::allowsFixedAmount((string) $this->input('code'), $box === null ? null : (string) $box)) {
                    $validator->errors()->add('method', __('app.employee_deduction_rate_amount_lpp_only'));
                }
            }
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $current = $this->route('employeeDeductionRate');
            $ignore = $current instanceof EmployeeDeductionRate ? $current->id : null;
            $overlap = EmployeeDeductionRateQuery::overlapping(
                $this->employee(), (string) $this->input('code'), (string) $this->input('date_from'),
                $this->filled('date_to') ? (string) $this->input('date_to') : null, $ignore,
            );
            if ($overlap->isNotEmpty()) {
                $validator->errors()->add('date_from', __('app.employee_deduction_rate_overlap'));
            }
        }];
    }

    private function employee(): Employee
    {
        $current = $this->route('employeeDeductionRate');
        $employee = $current instanceof EmployeeDeductionRate ? $current->employee()->first() : $this->route('employee');
        abort_unless($employee instanceof Employee, 404);

        return $employee;
    }
}

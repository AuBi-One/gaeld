<?php

namespace App\Domains\Payroll\Models;

use App\Support\Traits\Auditable;
use App\Support\Traits\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An employee's own value for one line of the rate set, for a period: either a rate in % of
 * the gross salary or a fixed monthly amount (exactly one of the two).
 *
 * @property int $id
 * @property string $organization_id
 * @property string $employee_id
 * @property string $code Line code of the rate set (e.g. lpp_employee)
 * @property string|null $rate Percent of gross, e.g. "3.0300"
 * @property string|null $amount Fixed CHF per month, e.g. "245.50"
 * @property Carbon $date_from
 * @property Carbon|null $date_to Null = still valid
 * @property string|null $note
 */
class EmployeeDeductionRate extends Model
{
    use Auditable, BelongsToOrganization;

    protected $fillable = [
        'organization_id',
        'employee_id',
        'code',
        'rate',
        'amount',
        'date_from',
        'date_to',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'date_from' => 'date:Y-m-d',
            'date_to' => 'date:Y-m-d',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function isFixedAmount(): bool
    {
        return $this->amount !== null;
    }
}

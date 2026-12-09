<?php

namespace App\Domains\Payroll\Models;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Users\Models\User;
use App\Support\Traits\Auditable;
use App\Support\Traits\BelongsToOrganization;
use Database\Factories\Domains\Payroll\Models\EmployeeFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Employee record within an organization's payroll module.
 *
 * Tracks AHV number, salary, entry/exit dates, and source-tax liability.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $first_name
 * @property string $last_name
 * @property string|null $email
 * @property string|null $ahv_number
 * @property string|null $date_of_birth Y-m-d, encrypted at rest
 * @property string|null $address
 * @property string|null $postal_code
 * @property string|null $city
 * @property string|null $country
 * @property Carbon $entry_date
 * @property Carbon|null $exit_date
 * @property string $gross_salary
 * @property bool $is_active
 * @property bool $is_source_tax_subject
 * @property bool $has_thirteenth_salary
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Employee extends Model
{
    /** @use HasFactory<EmployeeFactory> */
    use Auditable, BelongsToOrganization, HasFactory, HasUuids, SoftDeletes;

    protected $appends = ['status'];

    // ahv_number and date_of_birth are hidden from array/JSON serialization; access explicitly only.
    protected $hidden = ['ahv_number', 'date_of_birth'];

    protected $attributes = [
        'has_thirteenth_salary' => false,
    ];

    protected $fillable = [
        'organization_id',
        'user_id',
        'first_name',
        'last_name',
        'email',
        'iban',
        'address',
        'postal_code',
        'city',
        'country',
        'ahv_number',
        'date_of_birth',
        'entry_date',
        'exit_date',
        'gross_salary',
        'is_active',
        'deduction_rate_code',
        'is_source_tax_subject',
        'has_thirteenth_salary',
        'source_tax_canton',
        'source_tax_tariff',
        'source_tax_municipality_code',
    ];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date:Y-m-d',
            'exit_date' => 'date:Y-m-d',
            'gross_salary' => 'decimal:2',
            'is_active' => 'boolean',
            'is_source_tax_subject' => 'boolean',
            'has_thirteenth_salary' => 'boolean',
            // ahv_number is encrypted at rest using Laravel's Encrypter (APP_KEY).
            // Stored ciphertext is never interpretable without the application key.
            'ahv_number' => 'encrypted',
            // IBAN is encrypted at rest — same rationale as ahv_number.
            'iban' => 'encrypted',
            // Date of birth (Y-m-d string, validated on input): encrypted like the AHV number.
            'date_of_birth' => 'encrypted',
        ];
    }

    /**
     * Audit trail without the personal data kept encrypted at rest: the
     * activity log (Settings > Activity log) would store the AHV number, IBAN
     * and date of birth in clear text on every change.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll()
            ->logExcept(['ahv_number', 'iban', 'date_of_birth'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $event) => 'Employee '.$event);
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<EmployeeDeductionRate, $this> */
    public function deductionRates(): HasMany
    {
        return $this->hasMany(EmployeeDeductionRate::class);
    }

    /** @return HasMany<SalarySlip, $this> */
    public function salarySlips(): HasMany
    {
        return $this->hasMany(SalarySlip::class);
    }

    public function fullName(): string
    {
        return "{$this->first_name} {$this->last_name}";
    }

    public function getStatusAttribute(): string
    {
        return $this->is_active ? 'active' : 'inactive';
    }
}

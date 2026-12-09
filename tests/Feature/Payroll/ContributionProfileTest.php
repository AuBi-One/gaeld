<?php

namespace Tests\Feature\Payroll;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Payroll\Models\DeductionRateSet;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Payroll\Models\EmployeeDeductionRate;
use App\Domains\Payroll\Models\SalarySlip;
use App\Domains\Payroll\Services\PayrollCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;

/**
 * Contribution profiles: the organisation's rate set ("barème", same for everyone, versioned by
 * date) plus each employee's own values for some lines (a rate or a fixed monthly amount, with
 * dates). Covers: a new employee from the default or from another employee, changing one
 * employee's profile, changing a rate for everyone, and generating salary slips.
 */
class ContributionProfileTest extends TestCase
{
    use RefreshDatabase, WithAuthenticatedOrganization;

    private DeductionRateSet $set;

    private Employee $marlene;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();

        $this->set = DeductionRateSet::create([
            'organization_id' => $this->org->id, 'code' => 'STANDARD', 'title' => 'Barème 2026',
            'date_from' => '2026-01-01', 'date_to' => null,
        ]);
        foreach ([['AVS/AI/APG', 'avs_employee', '5.3000', 'employee'], ['AVS/AI/APG', 'avs_employer', '5.3000', 'employer'],
            ['LPP', 'lpp_employee', '3.4000', 'employee'], ['LPP', 'lpp_employer', '11.0000', 'employer']] as [$name, $code, $rate, $type]) {
            $this->set->rates()->create(['organization_id' => $this->org->id, 'name' => $name, 'code' => $code, 'rate' => $rate, 'type' => $type]);
        }

        $this->marlene = $this->employee('Marlène', 'Test', '2025-01-01');
    }

    private function employee(string $first, string $last, string $entry): Employee
    {
        return Employee::create([
            'organization_id' => $this->org->id, 'first_name' => $first, 'last_name' => $last,
            'entry_date' => $entry, 'gross_salary' => '6000.00', 'is_active' => true, 'deduction_rate_code' => 'STANDARD',
        ]);
    }

    private function own(Employee $employee, array $values)
    {
        return $this->actAsOrg()->post("/payroll/employees/{$employee->id}/deduction-rates", $values);
    }

    /** Run payroll for a month (draft slips) and return the employee's slip. */
    private function runPayroll(int $month, Employee $employee, int $year = 2026): SalarySlip
    {
        $this->actAsOrg()->postJson('/payroll/run', ['month' => $month, 'year' => $year, 'employee_ids' => [$employee->id]])->assertSuccessful();

        return SalarySlip::query()->where('employee_id', $employee->id)->where('period_month', $month)->where('period_year', $year)->sole();
    }

    private function newEmployee(array $extra = []): Employee
    {
        $this->actAsOrg()->post('/payroll/employees', array_merge([
            'first_name' => 'Nina', 'last_name' => 'Neuve', 'entry_date' => '2026-11-01', 'gross_salary' => '5000.00',
            'is_active' => true, 'deduction_rate_code' => 'STANDARD',
        ], $extra))->assertSessionHasNoErrors()->assertRedirect();

        return Employee::query()->where('last_name', 'Neuve')->sole();
    }

    public function test_a_new_employee_from_the_default_uses_the_rate_set(): void
    {
        $nina = $this->newEmployee();

        $this->assertSame(0, EmployeeDeductionRate::query()->where('employee_id', $nina->id)->count());
        $slip = $this->runPayroll(11, $nina);
        $this->assertSame('170.00', $slip->deductions['lpp_employee']);   // 3.4 % of 5000
        $this->assertSame('550.00', $slip->deductions['lpp_employer']);   // 11 %
        $this->assertArrayNotHasKey('source', $slip->deduction_snapshot['lines']['lpp_employee']);
    }

    public function test_a_new_employee_can_start_from_another_employees_profile(): void
    {
        $this->own($this->marlene, ['code' => 'lpp_employee', 'method' => 'amount', 'amount' => '151.50', 'date_from' => '2026-01-01'])->assertSessionHasNoErrors();
        $this->own($this->marlene, ['code' => 'lpp_employer', 'method' => 'rate', 'rate' => '9.8', 'date_from' => '2026-01-01'])->assertSessionHasNoErrors();

        $nina = $this->newEmployee(['copy_profile_from' => $this->marlene->id]);

        $copied = EmployeeDeductionRate::query()->where('employee_id', $nina->id)->orderBy('code')->get();
        $this->assertSame(['lpp_employee', 'lpp_employer'], $copied->pluck('code')->all());
        $this->assertSame(['2026-11-01', '2026-11-01'], $copied->map(fn ($v) => $v->date_from->toDateString())->all());

        $slip = $this->runPayroll(11, $nina);
        $this->assertSame('151.50', $slip->deductions['lpp_employee']);   // fixed amount
        $this->assertSame('490.00', $slip->deductions['lpp_employer']);   // 9.8 % of 5000
        $this->assertSame('employee', $slip->deduction_snapshot['lines']['lpp_employee']['source']);
        $this->assertSame('151.50', $slip->deduction_snapshot['lines']['lpp_employee']['amount']);
        $this->assertSame('3.0300', $slip->deduction_snapshot['lines']['lpp_employee']['rate']); // what it comes to
        // Copying does not tie the two: Marlène's later change does not touch Nina.
        $this->own($this->marlene, ['code' => 'lpp_employer', 'method' => 'rate', 'rate' => '11', 'date_from' => '2026-12-01'])->assertSessionHasNoErrors();
        $this->assertSame('9.8000', EmployeeDeductionRate::query()->where('employee_id', $nina->id)->where('code', 'lpp_employer')->sole()->rate);
    }

    public function test_changing_one_employees_profile_from_a_date_keeps_earlier_months(): void
    {
        $this->own($this->marlene, ['code' => 'lpp_employee', 'method' => 'rate', 'rate' => '2.52', 'date_from' => '2026-01-01'])->assertSessionHasNoErrors();
        $this->own($this->marlene, ['code' => 'lpp_employee', 'method' => 'rate', 'rate' => '3.03', 'date_from' => '2026-10-01', 'note' => 'Certificat LPP'])->assertSessionHasNoErrors();

        $values = EmployeeDeductionRate::query()->where('employee_id', $this->marlene->id)->orderBy('date_from')->get();
        $this->assertSame('2026-09-30', $values[0]->date_to?->toDateString());   // the earlier value was closed
        $this->assertNull($values[1]->date_to);

        $this->assertSame('151.20', $this->runPayroll(9, $this->marlene)->deductions['lpp_employee']);   // 2.52 %
        $this->assertSame('181.80', $this->runPayroll(10, $this->marlene)->deductions['lpp_employee']);  // 3.03 %
        $this->assertSame('660.00', $this->runPayroll(10, $this->marlene)->deductions['lpp_employer']);  // set's 11 %, untouched

        // A bounded value inside an existing period is refused; so is a line the set does not have.
        $this->own($this->marlene, ['code' => 'lpp_employee', 'method' => 'rate', 'rate' => '1', 'date_from' => '2026-05-01', 'date_to' => '2026-05-31'])
            ->assertSessionHasErrors('date_from');
        $this->own($this->marlene, ['code' => 'ac_employee', 'method' => 'rate', 'rate' => '1', 'date_from' => '2026-05-01'])
            ->assertSessionHasErrors('code');

        // Back to the set: removing the value.
        $this->actAsOrg()->delete('/payroll/employee-deduction-rates/'.$values[1]->id)->assertRedirect();
        SalarySlip::query()->delete();
        $this->assertSame('204.00', $this->runPayroll(11, $this->marlene)->deductions['lpp_employee']);  // the set's 3.4 %: the Jan–Sep value does not reach November
    }

    public function test_changing_a_rate_for_everyone_is_a_new_version_of_the_set(): void
    {
        $nina = $this->employee('Nina', 'Neuve', '2026-01-01');
        $this->own($nina, ['code' => 'lpp_employee', 'method' => 'amount', 'amount' => '120.00', 'date_from' => '2026-01-01'])->assertSessionHasNoErrors();

        // New version from December with AVS 5.5 %, the previous one is closed on 30.11.
        $this->actAsOrg()->post("/payroll/deduction-rate-sets/{$this->set->id}/duplicate", ['title' => 'Barème 12.2026', 'date_from' => '2026-12-01'])
            ->assertSessionHasNoErrors();
        $december = DeductionRateSet::query()->where('date_from', '2026-12-01')->sole();
        $avs = $december->rates()->where('code', 'avs_employee')->sole();
        $this->actAsOrg()->put("/payroll/deduction-rates/{$avs->id}", ['name' => $avs->name, 'rate' => '5.5'])->assertSessionHasNoErrors();
        $this->assertSame('2026-11-30', $this->set->refresh()->date_to?->toDateString());

        foreach ([$this->marlene, $nina] as $employee) {
            $this->assertSame('318.00', $this->runPayroll(11, $employee)->deductions['avs_employee']);   // 5.3 %
            $this->assertSame('330.00', $this->runPayroll(12, $employee)->deductions['avs_employee']);   // 5.5 %
        }
        // The employee's own value is kept across the new version.
        $this->assertSame('120.00', SalarySlip::query()->where('employee_id', $nina->id)->where('period_month', 12)->sole()->deductions['lpp_employee']);
    }

    public function test_salary_slips_add_up_with_personal_values_and_the_employee_page_shows_the_profile(): void
    {
        $this->own($this->marlene, ['code' => 'lpp_employee', 'method' => 'amount', 'amount' => '181.80', 'date_from' => '2026-10-01'])->assertSessionHasNoErrors();

        $slip = $this->runPayroll(11, $this->marlene);
        $d = $slip->deductions;
        $this->assertSame('318.00', $d['avs_employee']);
        $this->assertSame('181.80', $d['lpp_employee']);
        $this->assertSame('499.80', $d['total_employee']);
        $this->assertSame('5500.20', $d['net_salary']);
        $this->assertSame('5500.20', (string) $slip->net_salary);

        $this->actAsOrg()->get("/payroll/employees/{$this->marlene->id}?date=2026-11-15")->assertOk()
            ->assertInertia(fn ($page) => $page->where('profile.set_code', 'STANDARD')
                ->where('profile.lines', fn ($lines) => collect($lines)->firstWhere('code', 'lpp_employee')['own']['amount'] === '181.80'
                    && collect($lines)->firstWhere('code', 'avs_employee')['own'] === null)
                ->has('profileHistory', 1));
    }

    public function test_a_personal_value_for_a_line_the_set_no_longer_has_stops_the_calculation(): void
    {
        $this->own($this->marlene, ['code' => 'lpp_employer', 'method' => 'rate', 'rate' => '9', 'date_from' => '2026-01-01'])->assertSessionHasNoErrors();
        $this->set->rates()->where('code', 'lpp_employer')->delete();

        $this->actAsOrg()->postJson('/payroll/run', ['month' => 11, 'year' => 2026, 'employee_ids' => [$this->marlene->id]])->assertStatus(422);
    }

    public function test_an_employee_joining_mid_month_takes_over_the_profile_from_the_first_and_pays_a_share_of_a_fixed_amount(): void
    {
        $this->own($this->marlene, ['code' => 'lpp_employee', 'method' => 'amount', 'amount' => '151.50', 'date_from' => '2026-01-01'])->assertSessionHasNoErrors();

        $nina = $this->newEmployee(['copy_profile_from' => $this->marlene->id, 'entry_date' => '2026-11-15']);

        $this->assertSame('2026-11-01', EmployeeDeductionRate::query()->where('employee_id', $nina->id)->sole()->date_from->toDateString());
        $slip = $this->runPayroll(11, $nina);
        // 16 of 30 days: gross 2666.67, so 151.50 × 2666.67 / 5000 = 80.80.
        $this->assertSame('2666.67', (string) $slip->gross_salary);
        $this->assertSame('80.80', $slip->deductions['lpp_employee']);
    }

    public function test_unpaid_leave_reduces_a_fixed_amount_in_proportion(): void
    {
        $this->own($this->marlene, ['code' => 'lpp_employee', 'method' => 'amount', 'amount' => '181.80', 'date_from' => '2026-01-01'])->assertSessionHasNoErrors();

        // 3 unpaid days of 30: 6000 − 600 = 5400 paid, 181.80 × 5400 / 6000 = 163.62.
        $slip = app(PayrollCalculator::class)->calculate($this->marlene->fresh(), 11, 2026, 3);
        $this->assertSame('163.62', $slip->deductions['lpp_employee']);
        // The 13th salary month leaves the fixed LPP amount as it is.
        $this->marlene->update(['has_thirteenth_salary' => true]);
        $this->assertSame('181.80', app(PayrollCalculator::class)->calculate($this->marlene->fresh(), 12, 2026)->deductions['lpp_employee']);
    }

    public function test_values_run_in_whole_months_fixed_amounts_are_for_lpp_and_rates_stay_in_range(): void
    {
        $this->own($this->marlene, ['code' => 'lpp_employee', 'method' => 'rate', 'rate' => '3', 'date_from' => '2026-11-15'])->assertSessionHasErrors('date_from');
        $this->own($this->marlene, ['code' => 'lpp_employee', 'method' => 'rate', 'rate' => '3', 'date_from' => '2026-11-01', 'date_to' => '2026-11-20'])->assertSessionHasErrors('date_to');
        $this->own($this->marlene, ['code' => 'avs_employee', 'method' => 'amount', 'amount' => '300', 'date_from' => '2026-11-01'])->assertSessionHasErrors('method');
        $this->own($this->marlene, ['code' => 'lpp_employee', 'method' => 'rate', 'rate' => '100', 'date_from' => '2026-11-01'])->assertSessionHasErrors('rate');
        $this->own($this->marlene, ['code' => 'lpp_employee', 'method' => 'rate', 'rate' => '3.12345', 'date_from' => '2026-11-01'])->assertSessionHasErrors('rate');
        $this->own($this->marlene, ['code' => 'avs_employee', 'method' => 'rate', 'rate' => '5.1', 'date_from' => '2026-11-01'])->assertSessionHasNoErrors();
        $this->assertSame(1, EmployeeDeductionRate::query()->count());
    }

    public function test_a_value_can_be_moved_and_a_deactivated_line_is_no_longer_offered(): void
    {
        $this->own($this->marlene, ['code' => 'lpp_employee', 'method' => 'rate', 'rate' => '2.52', 'date_from' => '2026-01-01'])->assertSessionHasNoErrors();
        $this->own($this->marlene, ['code' => 'lpp_employee', 'method' => 'rate', 'rate' => '3.03', 'date_from' => '2026-10-01'])->assertSessionHasNoErrors();
        $later = EmployeeDeductionRate::query()->where('date_from', '2026-10-01')->sole();

        // Moving the later one into the earlier period is refused; moving it later leaves a gap on the set.
        $this->actAsOrg()->put("/payroll/employee-deduction-rates/{$later->id}", ['code' => 'lpp_employee', 'method' => 'rate', 'rate' => '3.03', 'date_from' => '2026-07-01'])
            ->assertSessionHasErrors('date_from');
        $this->actAsOrg()->put("/payroll/employee-deduction-rates/{$later->id}", ['code' => 'lpp_employee', 'method' => 'rate', 'rate' => '3.03', 'date_from' => '2026-12-01'])
            ->assertSessionHasNoErrors();
        $this->assertSame('204.00', $this->runPayroll(11, $this->marlene)->deductions['lpp_employee']);   // set's 3.4 %
        $this->assertSame('181.80', $this->runPayroll(12, $this->marlene)->deductions['lpp_employee']);   // 3.03 %

        $this->set->rates()->where('code', 'lpp_employer')->update(['is_active' => false]);
        $this->own($this->marlene, ['code' => 'lpp_employer', 'method' => 'rate', 'rate' => '9', 'date_from' => '2026-12-01'])->assertSessionHasErrors('code');
    }

    public function test_another_organisations_value_is_out_of_reach_and_the_matrix_shows_own_values(): void
    {
        $this->own($this->marlene, ['code' => 'lpp_employee', 'method' => 'amount', 'amount' => '181.80', 'date_from' => '2026-01-01'])->assertSessionHasNoErrors();
        $other = Organization::factory()->create();
        $foreign = EmployeeDeductionRate::withoutGlobalScopes()->create([
            'organization_id' => $other->id,
            'employee_id' => Employee::factory()->create(['organization_id' => $other->id])->id,
            'code' => 'lpp_employee', 'rate' => '1.0000', 'date_from' => '2026-01-01',
        ]);
        $this->actAsOrg()->delete("/payroll/employee-deduction-rates/{$foreign->id}")->assertNotFound();
        $this->assertNotNull($foreign->fresh());

        $this->actAsOrg()->get('/payroll/deduction-rates?date=2026-11-15')->assertOk()
            ->assertInertia(fn ($page) => $page->where('profileMatrix.cells.'.$this->marlene->id.'.lpp_employee', ['value' => 'CHF 181.80', 'own' => true])
                ->where('profileMatrix.cells.'.$this->marlene->id.'.avs_employee', ['value' => '5.3000 %', 'own' => false]));
    }
}

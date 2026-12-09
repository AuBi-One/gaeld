<?php

namespace Tests\Feature\Payroll;

use App\Domains\Accounting\Enums\AccountType;
use App\Domains\Accounting\Models\Account;
use App\Domains\Payroll\Actions\GenerateSalaryCertificateAction;
use App\Domains\Payroll\Models\DeductionRateSet;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Payroll\Models\EmployeeDeductionRate;
use App\Domains\Payroll\Models\SalarySlip;
use App\Domains\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;

/**
 * Correcting a posted, paid month on the next slip: November was calculated with the set's LPP
 * rate although the employee's own amounts applied; December carries "Correction LPP 11.2026"
 * lines, the November slip and entry stay as they were.
 */
class SalaryCorrectionTest extends TestCase
{
    use RefreshDatabase, WithAuthenticatedOrganization;

    private Employee $david;

    private Account $lpp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();

        $accounts = [];
        foreach ([['1020', 'Bank', AccountType::Asset], ['5000', 'Salaries', AccountType::Expense], ['5700', 'Social Charges', AccountType::Expense],
            ['6530', 'General Expense', AccountType::Expense], ['2270', 'AVS Payable', AccountType::Liability], ['2272', 'LPP Payable', AccountType::Liability]] as [$code, $name, $type]) {
            $accounts[$code] = Account::create(['organization_id' => $this->org->id, 'code' => $code, 'name' => $name, 'type' => $type->value]);
        }
        $this->lpp = $accounts['2272'];

        $set = DeductionRateSet::create(['organization_id' => $this->org->id, 'code' => 'STANDARD', 'title' => 'Barème', 'date_from' => '2026-01-01']);
        foreach ([['AVS', 'avs_employee', '5.3000', 'employee', '2270', '9'], ['AVS', 'avs_employer', '5.3000', 'employer', '2270', null],
            ['LPP (employé)', 'lpp_employee', '3.4000', 'employee', '2272', '10'], ['LPP (employeur)', 'lpp_employer', '11.0000', 'employer', '2272', null]] as [$name, $code, $rate, $type, $acc, $box]) {
            $set->rates()->create(['organization_id' => $this->org->id, 'name' => $name, 'code' => $code, 'rate' => $rate, 'type' => $type,
                'account_id' => $accounts[$acc]->id, 'certificate_box' => $box]);
        }

        $this->david = Employee::create([
            'organization_id' => $this->org->id, 'first_name' => 'David', 'last_name' => 'Test', 'entry_date' => '2025-01-01',
            'gross_salary' => '6000.00', 'is_active' => true, 'deduction_rate_code' => 'STANDARD',
            'date_of_birth' => '1973-10-29', 'ahv_number' => '756.1234.5678.97',
            'address' => 'Rue du Test 1', 'postal_code' => '1003', 'city' => 'Lausanne', 'country' => 'CH',
        ]);
    }

    private function run_(int $month, array $adjustment = [], bool $post = true): SalarySlip
    {
        $this->actAsOrg()->postJson('/payroll/run', ['month' => $month, 'year' => 2026, 'post' => $post, 'employee_ids' => [$this->david->id],
            'adjustments' => [array_merge(['employee_id' => $this->david->id], $adjustment)]])->assertSuccessful();

        return SalarySlip::query()->where('employee_id', $this->david->id)->where('period_month', $month)->sole();
    }

    /** November posted with the set's 3.4 % / 11 %, then David's own October amounts entered from November. */
    private function wrongNovember(): SalarySlip
    {
        $november = $this->run_(11);
        $this->assertSame('204.00', $november->deductions['lpp_employee']);
        $this->actAsOrg()->post("/payroll/employees/{$this->david->id}/deduction-rates", ['code' => 'lpp_employee', 'method' => 'amount', 'amount' => '181.80', 'date_from' => '2026-11-01'])->assertSessionHasNoErrors();
        $this->actAsOrg()->post("/payroll/employees/{$this->david->id}/deduction-rates", ['code' => 'lpp_employer', 'method' => 'amount', 'amount' => '588.00', 'date_from' => '2026-11-01'])->assertSessionHasNoErrors();

        return $november->refresh();
    }

    public function test_the_correction_of_a_posted_month_is_proposed_line_by_line(): void
    {
        $november = $this->wrongNovember();

        $this->actAsOrg()->getJson("/payroll/salary-slips/{$november->id}/correction")->assertOk()
            ->assertJsonCount(2, 'lines')
            ->assertJsonFragment(['code' => 'lpp_employee', 'old' => '204.00', 'new' => '181.80', 'amount' => '-22.20', 'period' => '2026-11'])
            ->assertJsonFragment(['code' => 'lpp_employer', 'old' => '660.00', 'new' => '588.00', 'amount' => '-72.00']);
    }

    public function test_december_carries_the_correction_and_november_stays_as_it_was(): void
    {
        $november = $this->wrongNovember();
        $novemberEntry = $november->journal_entry_id;

        $december = $this->run_(12, ['correct_slip_ids' => [$november->id]]);

        $d = $december->deductions;
        $this->assertSame('181.80', $d['lpp_employee']);          // December's own amount
        $this->assertSame('477.60', $d['total_employee']);         // 318.00 + 181.80 − 22.20
        $this->assertSame('5522.40', $d['net_salary']);            // 6000 − (318 + 181.80) + 22.20
        $this->assertSame('5522.40', (string) $december->net_salary);
        $this->assertSame('834.00', $d['total_employer']);         // 318 + 588 − 72
        $this->assertCount(2, $december->corrections());

        // November: same amounts, same entry.
        $november->refresh();
        $this->assertSame('204.00', $november->deductions['lpp_employee']);
        $this->assertSame($novemberEntry, $november->journal_entry_id);

        // December's entry: LPP payable credited with 181.80 + 588.00 − 22.20 − 72.00 = 675.60; balanced.
        $lines = $december->journalEntry()->with('lines')->first()->lines;
        $this->assertSame(0, bccomp('675.60', (string) $lines->where('account_id', $this->lpp->id)->sum('credit'), 2));
        $this->assertSame(0, bccomp((string) $lines->sum('debit'), (string) $lines->sum('credit'), 2));

        // Nothing more to correct for November.
        $this->actAsOrg()->getJson("/payroll/salary-slips/{$november->id}/correction")->assertOk()->assertJsonCount(0, 'lines');

        // The slip lists the correction rows apart from December's own LPP.
        $this->assertContains('Correction LPP 11.2026', collect($december->deductionRows())->pluck('name')->all());
    }

    public function test_the_salary_certificate_counts_the_year_as_corrected(): void
    {
        $this->org->update(['address' => 'Rue de l\'Employeur 2', 'postal_code' => '1003', 'city' => 'Lausanne']);
        $november = $this->wrongNovember();
        $this->run_(12, ['correct_slip_ids' => [$november->id]]);

        // Box 10 (LPP employee) for Nov + Dec: 204.00 + 181.80 − 22.20 = 363.60 = 2 × 181.80.
        $certificate = app(GenerateSalaryCertificateAction::class)->execute($this->david->fresh(), 2026);
        $this->assertSame('363.60', $certificate['pension_contributions']);
    }

    public function test_a_month_that_is_not_posted_or_not_earlier_cannot_be_corrected(): void
    {
        $november = $this->run_(11, [], post: false);
        $this->actAsOrg()->getJson("/payroll/salary-slips/{$november->id}/correction")->assertStatus(422);
        $this->actAsOrg()->postJson('/payroll/run', ['month' => 12, 'year' => 2026, 'employee_ids' => [$this->david->id],
            'adjustments' => [['employee_id' => $this->david->id, 'correct_slip_ids' => [$november->id]]]])->assertStatus(422);
    }

    public function test_the_corrected_statement_is_a_document_with_the_right_values(): void
    {
        $november = $this->wrongNovember();

        $response = $this->actAsOrg()->get("/payroll/salary-slips/{$november->id}/corrected-pdf")->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('_'.__('app.payroll_corrected_file_word').'.pdf', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame(1, SalarySlip::query()->where('employee_id', $this->david->id)->count()); // nothing saved
    }

    public function test_a_raise_after_the_month_is_not_proposed_as_a_correction(): void
    {
        $november = $this->wrongNovember();
        $this->david->update(['gross_salary' => '7000.00']);

        // Only the LPP lines differ: AVS stays at 5.3 % of November's 6000.
        $this->actAsOrg()->getJson("/payroll/salary-slips/{$november->id}/correction")->assertOk()
            ->assertJsonCount(2, 'lines')
            ->assertJsonMissing(['code' => 'avs_employee']);
        $this->assertSame('7000.00', (string) $this->david->fresh()->gross_salary);   // never saved by the recalculation
    }

    public function test_the_standard_pdf_lists_the_refund_rows_with_their_sign(): void
    {
        $november = $this->wrongNovember();
        $december = $this->run_(12, ['correct_slip_ids' => [$november->id]]);

        $html = view('exports.salary-slip', ['slip' => $december->load('organization'), 'employeeData' => $december->employeeDocumentData(), 'organization' => $this->org])->render();
        $this->assertStringContainsString('Correction LPP 11.2026', $html);
        $this->assertStringContainsString('22.20', $html);
        $this->assertStringNotContainsString('--22.20', $html);
    }

    public function test_a_month_corrected_on_a_later_slip_can_no_longer_be_unposted(): void
    {
        $november = $this->wrongNovember();
        $november->forceFill(['payment_file_at' => null])->save();
        $this->run_(12, ['correct_slip_ids' => [$november->id]]);

        $this->actAsOrg()->postJson("/payroll/salary-slips/{$november->id}/unpost")
            ->assertStatus(422)->assertJsonPath('message', __('app.salary_slip_corrected_later'));
    }

    public function test_a_migrated_slip_is_recalculated_from_its_own_base_and_an_irreproducible_month_gets_no_proposal(): void
    {
        $november = $this->wrongNovember();
        // Like the Airtable migration: no adjustments, the base in deductions.
        $november->forceFill(['adjustments' => null])->save();
        $this->david->update(['gross_salary' => '6500.00']);
        $this->actAsOrg()->getJson("/payroll/salary-slips/{$november->id}/correction")->assertOk()->assertJsonCount(2, 'lines');

        // Dates changed so that November cannot be reproduced: no proposal, a clear message.
        $this->david->update(['entry_date' => '2026-11-20']);
        $this->actAsOrg()->getJson("/payroll/salary-slips/{$november->id}/correction")
            ->assertStatus(422)->assertJsonPath('message', __('app.payroll_correction_not_reproducible'));
    }

    public function test_a_correction_bigger_than_the_months_contribution_is_refused_at_preview(): void
    {
        $november = $this->wrongNovember();
        // December's own LPP employee amount made tiny: the −22.20 refund no longer fits.
        EmployeeDeductionRate::query()->where('code', 'lpp_employee')->update(['date_to' => '2026-11-30']);
        $this->actAsOrg()->post("/payroll/employees/{$this->david->id}/deduction-rates", ['code' => 'lpp_employee', 'method' => 'amount', 'amount' => '10.00', 'date_from' => '2026-12-01'])->assertSessionHasNoErrors();

        $this->actAsOrg()->postJson('/payroll/run/preview', ['month' => 12, 'year' => 2026, 'employee_ids' => [$this->david->id],
            'adjustments' => [['employee_id' => $this->david->id, 'correct_slip_ids' => [$november->id]]]])->assertStatus(422);
    }

    public function test_the_corrected_statement_is_for_payroll_not_for_a_read_only_user(): void
    {
        $november = $this->wrongNovember();
        $viewer = User::factory()->create(['onboarding_completed_at' => now()]);
        $this->organization->users()->attach($viewer->id, ['role' => 'viewer']);
        $this->assignOrganizationRole($viewer, $this->organization, 'viewer');

        $this->actingAs($viewer)->withSession(['current_organization_id' => $this->organization->id])
            ->get("/payroll/salary-slips/{$november->id}/corrected-pdf")->assertForbidden();
    }
}

<?php

namespace App\Domains\Payroll\Controllers;

use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Services\CurrentOrganization;
use App\Domains\Payroll\Actions\PostPayrollAction;
use App\Domains\Payroll\Actions\UnpostPayrollAction;
use App\Domains\Payroll\Controllers\Concerns\EnsuresPayrollWritable;
use App\Domains\Payroll\Models\Employee;
use App\Domains\Payroll\Models\SalarySlip;
use App\Domains\Payroll\Requests\PayrollAdjustmentRules;
use App\Domains\Payroll\Services\PayrollCalculator;
use App\Domains\Payroll\Services\SalarySlipCorrection;
use App\Http\Controllers\Controller;
use App\Support\FeatureFlag;
use App\Support\Money;
use App\Support\Pdf\PdfLayouts;
use App\Support\PdfExportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Salary slip viewing, posting, and PDF download.
 */
class SalarySlipController extends Controller
{
    use EnsuresPayrollWritable;

    public function index(Request $request, CurrentOrganization $currentOrg): Response
    {
        $this->authorize('viewAny', SalarySlip::class);

        $year = $request->input('year');
        $month = $request->input('month');

        $query = SalarySlip::query()
            ->where('organization_id', $currentOrg->id())
            ->with('employee')
            ->orderByDesc('period_year')
            ->orderByDesc('period_month');

        $ownOnly = $request->user()->hasPermissionTo(Permission::PayrollSalarySlipsViewOwn)
            && ! $request->user()->hasPermissionTo(Permission::PayrollView);

        if ($ownOnly) {
            $query->whereNotNull('posted_at')
                ->whereHas('employee', fn ($employeeQuery) => $employeeQuery->where('user_id', $request->user()->id));
        }

        if ($year) {
            $query->where('period_year', (int) $year);
        }

        if ($month) {
            $query->where('period_month', (int) $month);
        }

        // Default year to the most recent slip's year if no filter provided
        $defaultYear = $year;
        if (! $defaultYear) {
            $latestSlip = SalarySlip::where('organization_id', $currentOrg->id())
                ->when($ownOnly, fn ($latestQuery) => $latestQuery
                    ->whereNotNull('posted_at')
                    ->whereHas('employee', fn ($employeeQuery) => $employeeQuery->where('user_id', $request->user()->id)))
                ->orderByDesc('period_year')
                ->first();
            $defaultYear = $latestSlip ? (string) $latestSlip->period_year : (string) now()->year;
        }

        return Inertia::render('Payroll/SalarySlips/Index', [
            'slips' => $query->paginate(25),
            'query' => [
                'year' => $defaultYear,
                'month' => $month ?? '',
            ],
            'ownOnly' => $ownOnly,
            'payrollWritable' => FeatureFlag::enabledForOrg('payroll', $currentOrg->get()),
        ]);
    }

    public function show(SalarySlip $slip): Response
    {
        $this->authorize('view', $slip);

        $ownOnly = request()->user()->hasPermissionTo(Permission::PayrollSalarySlipsViewOwn)
            && ! request()->user()->hasPermissionTo(Permission::PayrollView);

        return Inertia::render('Payroll/SalarySlips/Show', [
            'slip' => $ownOnly
                ? $slip->load('employee')->makeHidden(['journal_entry_id', 'deduction_snapshot'])
                : $slip->load(['employee', 'journalEntry.lines.account']),
            'canManage' => ! $ownOnly,
            // One row per charge, labelled from the lines the slip was
            // calculated with (works for deleted employees too).
            'deductionRows' => $slip->deductionRows(),
            'postingDate' => $this->postingDate($slip),
        ]);
    }

    /**
     * The date the slip's entry is posted on, or would be if posted now. Read
     * with queries of its own so no relation ends up in the slip's props.
     */
    private function postingDate(SalarySlip $slip): ?string
    {
        if ($slip->journal_entry_id !== null) {
            $date = JournalEntry::query()->whereKey($slip->journal_entry_id)->value('date');
            if ($date !== null) {
                return Carbon::parse($date)->toDateString();
            }
        }

        return rescue(
            fn (): string => PostPayrollAction::postingDate($slip, Organization::query()->find($slip->organization_id)),
            null,
            false,
        );
    }

    public function generate(
        Request $request,
        PayrollCalculator $calculator,
    ): RedirectResponse {
        $this->ensurePayrollWritable(app(CurrentOrganization::class)->get());
        $this->authorize('create', Employee::class);

        $validated = $request->validate([
            'employee_id' => ['required', 'exists:employees,id'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'year' => ['required', 'integer', 'min:2000'],
            'unpaid_leave_days' => PayrollAdjustmentRules::unpaidLeaveDays($request),
            'reimbursement_amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0'],
            'posting_date' => PayrollAdjustmentRules::postingDate($request),
        ]);

        $employee = Employee::query()->whereKey($validated['employee_id'])->firstOrFail();
        $slip = $calculator->calculate(
            $employee,
            (int) $validated['month'],
            (int) $validated['year'],
            (int) ($validated['unpaid_leave_days'] ?? 0),
            (string) ($validated['reimbursement_amount'] ?? '0.00'),
        );
        $slip->posting_date = isset($validated['posting_date']) ? Carbon::parse((string) $validated['posting_date']) : null;
        $slip->save();

        return redirect()->route('payroll.salarySlips.show', $slip)
            ->with('success', __('app.salary_slip_generated'));
    }

    public function post(Request $request, SalarySlip $slip, PostPayrollAction $action): RedirectResponse|JsonResponse
    {
        $this->ensurePayrollWritable($slip->organization);
        $this->authorize('update', $slip);

        if ($slip->isPosted()) {
            if ($request->wantsJson()) {
                return new JsonResponse(['message' => __('app.salary_slip_already_posted')], 422);
            }

            return redirect()->back()->with('error', __('app.salary_slip_already_posted'));
        }

        $validated = $request->validate([
            'posting_date' => PayrollAdjustmentRules::postingDateForSlip($slip),
        ]);
        // The chosen date and the posting together: a refused posting (closed
        // year, unmapped account, ...) leaves the draft's date as it was.
        DB::transaction(function () use ($slip, $validated, $action): void {
            if (array_key_exists('posting_date', $validated)) {
                $slip->forceFill(['posting_date' => $validated['posting_date']])->save();
            }

            $action->execute($slip);
        });

        if ($request->wantsJson()) {
            return new JsonResponse(['message' => __('app.salary_slip_posted'), 'id' => $slip->id]);
        }

        return redirect()->route('payroll.salarySlips.show', $slip)
            ->with('success', __('app.salary_slip_posted'));
    }

    public function unpost(Request $request, SalarySlip $slip, UnpostPayrollAction $action): RedirectResponse|JsonResponse
    {
        $this->ensurePayrollWritable($slip->organization);
        $this->authorize('update', $slip);

        if (! $slip->isPosted()) {
            if ($request->wantsJson()) {
                return new JsonResponse(['message' => __('app.salary_slip_not_posted')], 422);
            }

            return redirect()->back()->with('error', __('app.salary_slip_not_posted'));
        }

        $draftDropped = $slip->journal_entry_id !== null
            && $slip->journalEntry()->where('is_posted', false)->exists();

        try {
            $action->execute($slip);
        } catch (\DomainException $e) {
            if ($request->wantsJson()) {
                return new JsonResponse(['message' => $e->getMessage()], 422);
            }

            return redirect()->back()->with('error', $e->getMessage());
        }

        $message = $draftDropped ? 'app.salary_slip_unposted_draft_deleted' : 'app.salary_slip_unposted';

        if ($request->wantsJson()) {
            return new JsonResponse(['message' => __($message), 'id' => $slip->id]);
        }

        return redirect()->route('payroll.salarySlips.show', $slip)
            ->with('success', __($message));
    }

    public function destroy(SalarySlip $slip): RedirectResponse
    {
        $this->ensurePayrollWritable($slip->organization);
        $this->authorize('delete', $slip);

        if ($slip->isPosted()) {
            return redirect()->back()->with('error', __('app.salary_slip_must_be_unposted_first'));
        }

        $slip->delete();

        return redirect()->route('payroll.salarySlips.index')
            ->with('success', __('app.salary_slip_deleted'));
    }

    public function downloadPdf(SalarySlip $slip, Request $request, PdfExportService $pdf, PdfLayouts $layouts): HttpResponse
    {
        $this->authorize('view', $slip);

        $employeeData = $slip->employeeDocumentData();
        $slip->loadMissing('organization');
        $filename = $slip->documentFilename();
        $disposition = $request->boolean('inline') ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT;

        $layout = $layouts->salarySlip($slip->organization);
        if ($layout !== null) {
            return new HttpResponse($layout->renderSalarySlip($slip, $slip->organization), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => HeaderUtils::makeDisposition($disposition, $filename, Str::ascii($filename)),
            ]);
        }

        $data = ['slip' => $slip, 'employeeData' => $employeeData, 'organization' => $slip->organization];

        return $request->boolean('inline')
            ? $pdf->stream('exports.salary-slip', $data, $filename)
            : $pdf->download('exports.salary-slip', $data, $filename);
    }

    /**
     * What correcting this posted month on a later slip would carry, by line.
     */
    public function correction(SalarySlip $slip, SalarySlipCorrection $corrections): JsonResponse
    {
        $this->authorize('view', $slip);
        $this->authorize('create', SalarySlip::class);

        try {
            return new JsonResponse(['lines' => $corrections->propose($slip)]);
        } catch (\DomainException $e) {
            return new JsonResponse(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * The corrected statement of a posted month (document only, nothing is booked): the month
     * recalculated as it should have been, the difference being settled on a later slip.
     */
    public function corrected(SalarySlip $slip, Request $request, SalarySlipCorrection $corrections, PdfExportService $pdf, PdfLayouts $layouts): HttpResponse|RedirectResponse
    {
        $this->authorize('view', $slip);
        $this->authorize('create', SalarySlip::class); // a document prepared by payroll, not by the employee
        abort_if($slip->posted_at === null, 404);

        $slip->loadMissing('organization');
        try {
            $fresh = $corrections->recalculated($slip);
        } catch (\DomainException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
        // Source tax is not corrected: the statement keeps the one deducted, and its net.
        $sourceTax = (string) ($slip->deductions['source_tax'] ?? $slip->source_tax_amount ?? '0.00'); // migrated slips: in deductions
        $freshTax = (string) ($fresh->source_tax_amount ?? '0.00');
        $deductions = (array) $fresh->deductions;
        $deductions['source_tax'] = $sourceTax;
        $deductions['net_salary'] = Money::subtract(Money::add((string) $deductions['net_salary'], $freshTax), $sourceTax);
        $fresh->forceFill(['deductions' => $deductions, 'net_salary' => $deductions['net_salary'], 'source_tax_amount' => $slip->source_tax_amount, 'source_tax_rate' => $slip->source_tax_rate]);
        $fresh->setRelation('organization', $slip->organization);
        $locale = $slip->organization?->locale ?: app()->getLocale();
        $fresh->setAttribute('correction_note', __('app.payroll_corrected_statement_note', ['date' => $slip->posted_at->format('d.m.Y')], $locale));
        $filename = str_replace('.pdf', '_'.__('app.payroll_corrected_file_word', [], $locale).'.pdf', $slip->documentFilename());
        $disposition = $request->boolean('inline') ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT;

        $layout = $layouts->salarySlip($slip->organization);
        if ($layout !== null) {
            return new HttpResponse($layout->renderSalarySlip($fresh, $slip->organization), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => HeaderUtils::makeDisposition($disposition, $filename, Str::ascii($filename)),
            ]);
        }

        $data = ['slip' => $fresh, 'employeeData' => $fresh->employeeDocumentData(), 'organization' => $slip->organization];

        return $request->boolean('inline')
            ? $pdf->stream('exports.salary-slip', $data, $filename)
            : $pdf->download('exports.salary-slip', $data, $filename);
    }
}

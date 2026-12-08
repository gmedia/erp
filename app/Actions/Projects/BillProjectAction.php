<?php

namespace App\Actions\Projects;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Actions\SalesOrders\Concerns\CreatesSalesOrderDraftInvoice;
use App\Actions\Tax\SyncDocumentTaxLinesAction;
use App\Exceptions\ApiErrorException;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\FiscalYear;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\ProjectTimesheet;
use App\Models\ProjectTimesheetEntry;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Services\Projects\ProjectContractPositionService;
use App\Services\Sales\CustomerInvoiceNumberGenerator;
use App\Services\Tax\TaxRuleLookupService;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Penagihan proyek T&M / milestone menjadi CustomerInvoice draft (T4C-PR3b, #1113).
 *
 * Anti double-billing atomik: proyek dikunci, lalu baris timesheet (`customer_invoice_id IS NULL`, jam
 * penagihan, timesheet `approved`) atau milestone (`achieved`, belum tertaut faktur) dikunci
 * (`lockForUpdate`) dan ditautkan ke faktur dalam transaksi yang sama. Panggilan kedua tidak menemukan
 * baris yang layak -> 422 `projects.nothing_to_bill`.
 *
 * Kontrak PSAK 72: pendapatan HANYA diakui lewat RecognizeProjectRevenueAction, jadi penagihan menutup
 * saldo aset kontrak lebih dulu (kredit 11410) dan sisanya menjadi liabilitas kontrak (kredit 21310);
 * pengakuan berikutnya menguras 21310. Baris faktur dipecah per akun sehingga jurnal AR standar
 * (PostCustomerInvoiceJournalAction) menghasilkan `Dr 11200 / Cr 11410 / Cr 21310 / Cr PPN` tanpa ubahan.
 *
 * Paritas pajak: `tax_percent` baris dan `line_total` diisi dari aturan PPN keluaran aktif SEBELUM
 * SyncDocumentTaxLinesAction, sehingga total baris dan document_tax_lines identik. BCMath murni.
 */
class BillProjectAction
{
    use CreatesSalesOrderDraftInvoice;

    private const SCALE = 2;

    private const MODE_TIME_AND_MATERIAL = 'time_and_material';

    public function __construct(
        private readonly AssertPeriodOpenForPostingAction $periodGuard,
        private readonly ResolveControlAccountAction $controlAccounts,
        private readonly SyncDocumentTaxLinesAction $syncTaxLines,
        private readonly TaxRuleLookupService $taxRules,
        private readonly ProjectContractPositionService $positions,
    ) {}

    /**
     * @param  array{invoice_date?: string|null, tax_group_id?: int|null, date_from?: string|null, date_to?: string|null, entry_ids?: list<int>|null, milestone_ids?: list<int>|null, notes?: string|null}  $options
     */
    public function execute(Project $project, array $options, ?int $createdBy): CustomerInvoice
    {
        return TransactionRetrier::run(function () use ($project, $options, $createdBy): CustomerInvoice {
            /** @var Project $locked */
            $locked = Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();

            $this->assertBillable($locked);

            $invoiceDate = Carbon::parse($options['invoice_date'] ?? Carbon::now()->toDateString());
            $fiscalYear = $this->resolveFiscalYear($locked, $invoiceDate);

            // T&M menagih jam kerja; fixed_price dan milestone menagih termin (milestone `achieved`).
            [$sources, $lines] = $locked->billing_type === self::MODE_TIME_AND_MATERIAL
                ? $this->lockTimeAndMaterial($locked, $options)
                : $this->lockMilestones($locked, $options);

            if ($lines === []) {
                throw ApiErrorException::translated(422, 'projects.nothing_to_bill', 'projects.nothing_to_bill');
            }

            $rules = $this->resolveVatRules($locked, $options['tax_group_id'] ?? null, $invoiceDate);
            $items = $this->allocateToContractAccounts($locked, $lines, $invoiceDate->toDateString());

            $invoice = $this->createDraft($locked, $invoiceDate, $fiscalYear, $options['notes'] ?? null, $createdBy);
            $subtotal = $this->createItems($invoice, $items, $rules['rules']);

            $invoice->forceFill([
                'subtotal' => $subtotal,
                'grand_total' => $subtotal,
                'amount_due' => $subtotal,
            ])->save();

            if ($rules['group_id'] !== null) {
                $this->syncTaxLines->execute($invoice, $rules['group_id'], $invoiceDate->toDateString());
            }

            $this->markBilled($sources, (int) $invoice->id);

            return $invoice->refresh()->load('items');
        }, 'concurrency.conflict');
    }

    private function assertBillable(Project $project): void
    {
        if ($project->status === 'cancelled' || $project->billing_type === 'internal') {
            throw ApiErrorException::translated(422, 'projects.not_billable', 'projects.not_billable');
        }

        if ($project->customer_id === null) {
            throw ApiErrorException::translated(422, 'projects.customer_required', 'projects.customer_required');
        }
    }

    private function resolveFiscalYear(Project $project, Carbon $invoiceDate): FiscalYear
    {
        $fiscalYear = FiscalYear::query()
            ->open()
            ->whereDate('start_date', '<=', $invoiceDate->toDateString())
            ->whereDate('end_date', '>=', $invoiceDate->toDateString())
            ->first();

        if ($fiscalYear === null) {
            throw ApiErrorException::translated(422, 'projects.fiscal_year_missing', 'projects.fiscal_year_missing');
        }

        $this->periodGuard->execute($fiscalYear->id, $invoiceDate->toDateString(), $project->company_id, $project->branch_id);

        return $fiscalYear;
    }

    /**
     * Kunci baris timesheet yang layak tagih; satu baris faktur per (tugas, tarif) agar qty x harga = nilai tagih.
     *
     * @param  array<string, mixed>  $options
     * @return array{0: array{entries: list<int>, milestones: list<int>}, 1: list<array{description: string, quantity: string, unit_price: string, amount: string}>}
     */
    private function lockTimeAndMaterial(Project $project, array $options): array
    {
        $approvedSheets = ProjectTimesheet::query()->select('id')->where('status', ProjectTimesheet::STATUS_APPROVED);

        /** @var Collection<int, ProjectTimesheetEntry> $entries */
        $entries = ProjectTimesheetEntry::query()
            ->where('project_id', $project->id)
            ->where('is_billable', true)
            ->whereNull('customer_invoice_id')
            ->where('billable_amount', '>', 0)
            ->whereIn('project_timesheet_id', $approvedSheets)
            ->when(isset($options['date_from']), fn ($query) => $query->where('work_date', '>=', $options['date_from']))
            ->when(isset($options['date_to']), fn ($query) => $query->where('work_date', '<=', $options['date_to']))
            ->when(! empty($options['entry_ids']), fn ($query) => $query->whereIn('id', $options['entry_ids']))
            ->orderBy('work_date')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $taskNames = $project->tasks()->pluck('name', 'id');
        $groups = [];

        foreach ($entries as $entry) {
            $key = ($entry->project_task_id ?? 0) . '|' . $entry->hourly_bill_rate;
            $taskName = $entry->project_task_id !== null ? ($taskNames[$entry->project_task_id] ?? null) : null;
            $groups[$key] ??= [
                'description' => 'Jam kerja ' . ($taskName ?? 'proyek') . ' - ' . $project->project_number,
                'quantity' => '0.00',
                'unit_price' => (string) $entry->hourly_bill_rate,
                'amount' => '0.00',
            ];
            $groups[$key]['quantity'] = bcadd($groups[$key]['quantity'], (string) $entry->hours, self::SCALE);
            $groups[$key]['amount'] = bcadd($groups[$key]['amount'], (string) $entry->billable_amount, self::SCALE);
        }

        return [['entries' => $entries->pluck('id')->map(fn ($id): int => (int) $id)->all(), 'milestones' => []], array_values($groups)];
    }

    /**
     * Kunci milestone `achieved` yang belum tertaut faktur; satu baris faktur per milestone.
     *
     * @param  array<string, mixed>  $options
     * @return array{0: array{entries: list<int>, milestones: list<int>}, 1: list<array{description: string, quantity: string, unit_price: string, amount: string}>}
     */
    private function lockMilestones(Project $project, array $options): array
    {
        /** @var Collection<int, ProjectMilestone> $milestones */
        $milestones = ProjectMilestone::query()
            ->where('project_id', $project->id)
            ->where('status', 'achieved')
            ->whereNull('customer_invoice_id')
            ->where('amount', '>', 0)
            ->when(! empty($options['milestone_ids']), fn ($query) => $query->whereIn('id', $options['milestone_ids']))
            ->orderBy('sequence')
            ->lockForUpdate()
            ->get();

        $lines = $milestones->map(fn (ProjectMilestone $milestone): array => [
            'description' => 'Termin ' . $milestone->sequence . ': ' . $milestone->name . ' - ' . $project->project_number,
            'quantity' => '1.00',
            'unit_price' => bcadd((string) $milestone->amount, '0', self::SCALE),
            'amount' => bcadd((string) $milestone->amount, '0', self::SCALE),
        ])->values()->all();

        return [['entries' => [], 'milestones' => $milestones->pluck('id')->map(fn ($id): int => (int) $id)->all()], $lines];
    }

    /**
     * Aturan PPN keluaran aktif (non-withholding, bukan ppn_input, eksklusif). Grup pajak eksplisit diutamakan;
     * tanpa grup, dipilih grup aktif perusahaan proyek yang memiliki aturan `ppn_output` berlaku. Tanpa aturan = tanpa PPN.
     *
     * @return array{group_id: int|null, rules: Collection<int, TaxRule>}
     */
    private function resolveVatRules(Project $project, ?int $explicitGroupId, Carbon $date): array
    {
        $groupIds = $explicitGroupId !== null
            ? [$explicitGroupId]
            : TaxGroup::query()
                ->active()
                ->where(fn ($query) => $query->whereNull('company_id')->orWhere('company_id', $project->company_id))
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

        foreach ($groupIds as $groupId) {
            $rules = $this->taxRules->activeRulesFor($groupId, $date)
                ->reject(fn (TaxRule $rule): bool => $rule->is_withholding || $rule->is_inclusive || $rule->tax_type === 'ppn_input')
                ->sortBy(fn (TaxRule $rule): int => $rule->tax_type === 'ppn_output' ? 0 : 1)
                ->values();

            if ($rules->contains(fn (TaxRule $rule): bool => $rule->tax_type === 'ppn_output')) {
                return ['group_id' => $groupId, 'rules' => $rules];
            }
        }

        return ['group_id' => null, 'rules' => new Collection];
    }

    /**
     * Pecah nilai tagih ke akun kontrak: aset kontrak 11410 sebatas saldo, sisanya liabilitas kontrak 21310.
     *
     * @param  list<array{description: string, quantity: string, unit_price: string, amount: string}>  $lines
     * @return list<array{description: string, quantity: string, unit_price: string, amount: string, account_id: int}>
     */
    private function allocateToContractAccounts(Project $project, array $lines, string $date): array
    {
        $coaVersionId = $this->controlAccounts->resolveVersion($date)->id;
        $unbilledAccount = $this->controlAccounts->resolveSettingAccount('project_unbilled_revenue_account_id', '11410', $coaVersionId);
        $deferredAccount = $this->controlAccounts->resolveSettingAccount('subscription_deferred_revenue_account_id', '21310', $coaVersionId);
        $remainingUnbilled = $this->positions->balances((int) $project->id)['unbilled'];
        $items = [];

        foreach ($lines as $line) {
            $fromUnbilled = bccomp($line['amount'], $remainingUnbilled, self::SCALE) < 0 ? $line['amount'] : $remainingUnbilled;
            $remainingUnbilled = bcsub($remainingUnbilled, $fromUnbilled, self::SCALE);
            $fromDeferred = bcsub($line['amount'], $fromUnbilled, self::SCALE);

            if (bccomp($fromUnbilled, '0', self::SCALE) > 0) {
                $items[] = $this->splitItem($line, $fromUnbilled, (int) $unbilledAccount->id);
            }

            if (bccomp($fromDeferred, '0', self::SCALE) > 0) {
                $items[] = $this->splitItem($line, $fromDeferred, (int) $deferredAccount->id);
            }
        }

        return $items;
    }

    /**
     * @param  array{description: string, quantity: string, unit_price: string, amount: string}  $line
     * @return array{description: string, quantity: string, unit_price: string, amount: string, account_id: int}
     */
    private function splitItem(array $line, string $amount, int $accountId): array
    {
        // Pecahan parsial: qty 1 x nilai pecahan; baris utuh mempertahankan qty/harga aslinya.
        $whole = bccomp($amount, $line['amount'], self::SCALE) === 0;

        return [
            'description' => $line['description'],
            'quantity' => $whole ? $line['quantity'] : '1.00',
            'unit_price' => $whole ? $line['unit_price'] : $amount,
            'amount' => $amount,
            'account_id' => $accountId,
        ];
    }

    private function createDraft(Project $project, Carbon $invoiceDate, FiscalYear $fiscalYear, ?string $notes, ?int $createdBy): CustomerInvoice
    {
        $paymentDays = (int) (Customer::query()->whereKey($project->customer_id)->value('payment_terms_days') ?: self::DEFAULT_PAYMENT_TERMS_DAYS);

        return CustomerInvoice::query()->create([
            'invoice_number' => app(CustomerInvoiceNumberGenerator::class)->next($project->company_id !== null ? (int) $project->company_id : null, $invoiceDate),
            'customer_id' => $project->customer_id,
            'branch_id' => $project->branch_id,
            'company_id' => $project->company_id,
            'department_id' => $project->department_id,
            'fiscal_year_id' => $fiscalYear->id,
            'invoice_date' => $invoiceDate->toDateString(),
            'due_date' => $invoiceDate->copy()->addDays($paymentDays)->toDateString(),
            'currency' => 'IDR',
            'subtotal' => '0.00',
            'tax_amount' => '0.00',
            'discount_amount' => '0.00',
            'grand_total' => '0.00',
            'amount_received' => '0.00',
            'credit_note_amount' => '0.00',
            'amount_due' => '0.00',
            'status' => 'draft',
            'notes' => $notes ?? 'Penagihan proyek ' . $project->project_number,
            'created_by' => $createdBy,
        ]);
    }

    /**
     * @param  list<array{description: string, quantity: string, unit_price: string, amount: string, account_id: int}>  $items
     * @param  Collection<int, TaxRule>  $rules
     * @return string subtotal (DPP) faktur
     */
    private function createItems(CustomerInvoice $invoice, array $items, Collection $rules): string
    {
        $subtotal = '0.00';
        $taxPercent = $rules->isEmpty() ? '0' : (string) $rules->first()->rate_percent;

        foreach ($items as $item) {
            $tax = $this->lineTax($item['amount'], $rules);

            CustomerInvoiceItem::query()->create([
                'customer_invoice_id' => $invoice->id,
                'account_id' => $item['account_id'],
                'description' => $item['description'],
                'quantity' => $item['quantity'],
                'unit_price' => $item['unit_price'],
                'discount_percent' => '0.00',
                // Diisi dari tarif aturan SEBELUM sinkron pajak agar SyncDocumentTaxLinesAction membentuk baris pajaknya.
                'tax_percent' => bcadd($taxPercent, '0', self::SCALE),
                'line_total' => bcadd($item['amount'], $tax, self::SCALE),
            ]);

            $subtotal = bcadd($subtotal, $item['amount'], self::SCALE);
        }

        return $subtotal;
    }

    /**
     * PPN per baris: DPP = round2(base x pengali), pajak = round2(DPP x tarif / 100); setengah naik seperti kalkulator pajak.
     *
     * @param  Collection<int, TaxRule>  $rules
     */
    private function lineTax(string $base, Collection $rules): string
    {
        $tax = '0.00';

        foreach ($rules as $rule) {
            $dpp = $this->roundHalfUp(bcmul($base, (string) $rule->dpp_multiplier, 8));
            $tax = bcadd($tax, $this->roundHalfUp(bcdiv(bcmul($dpp, (string) $rule->rate_percent, 8), '100', 8)), self::SCALE);
        }

        return $tax;
    }

    private function roundHalfUp(string $value): string
    {
        return bcadd(bcadd($value, '0.005', 3), '0', self::SCALE);
    }

    /**
     * @param  array{entries: list<int>, milestones: list<int>}  $sources
     */
    private function markBilled(array $sources, int $invoiceId): void
    {
        if ($sources['entries'] !== []) {
            ProjectTimesheetEntry::query()->whereIn('id', $sources['entries'])->update(['customer_invoice_id' => $invoiceId]);
        }

        if ($sources['milestones'] !== []) {
            ProjectMilestone::query()->whereIn('id', $sources['milestones'])->update([
                'customer_invoice_id' => $invoiceId,
                'status' => ProjectMilestone::STATUS_BILLED,
            ]);
        }
    }
}

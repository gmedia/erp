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
use App\Models\TaxDocumentLine;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Services\Projects\ProjectContractPositionService;
use App\Services\Sales\CustomerInvoiceNumberGenerator;
use App\Services\Tax\TaxRuleLookupService;
use App\Services\Webhooks\DomainEventWebhookPublisher;
use App\Support\Database\TransactionRetrier;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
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
 * Paritas pajak: baris faktur memakai basis komersial persis sama dengan nilai tagih (qty x harga = nilai; bila
 * pembulatan per entri membuat qty x harga menyimpang, baris dinormalkan ke qty 1 x nilai). Setelah
 * SyncDocumentTaxLinesAction (sumber tunggal pajak), `line_total` tiap baris direkonsiliasi dari
 * document_tax_lines tersimpan sehingga subtotal + pajak = grand_total = jumlah line_total. Hanya mata uang
 * dasar IDR yang didukung (proyek valuta asing 422); snapshot `base_*` diisi. BCMath murni.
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
        private readonly DomainEventWebhookPublisher $webhooks,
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
            $this->positions->assertBaseCurrency($locked);

            $invoiceDate = Carbon::parse($options['invoice_date'] ?? Carbon::now()->toDateString());
            $fiscalYear = $this->resolveFiscalYear($locked, $invoiceDate);

            // T&M menagih jam kerja; fixed_price dan milestone menagih termin (milestone `achieved`).
            [$sources, $lines] = $locked->billing_type === self::MODE_TIME_AND_MATERIAL
                ? $this->lockTimeAndMaterial($locked, $options)
                : $this->lockMilestones($locked, $options);

            if ($lines === []) {
                throw ApiErrorException::translated(422, 'projects.nothing_to_bill', 'projects.nothing_to_bill');
            }

            $companyId = $locked->resolvedCompanyId();
            $rules = $this->resolveVatRules($companyId, $options['tax_group_id'] ?? null, $invoiceDate);
            $items = $this->allocateToContractAccounts($locked, $lines, $invoiceDate->toDateString());

            $invoice = $this->createDraft($locked, $companyId, $invoiceDate, $fiscalYear, $options['notes'] ?? null, $createdBy);
            $subtotal = $this->createItems($invoice, $items, $rules['rules']);

            $invoice->forceFill([
                'subtotal' => $subtotal,
                'grand_total' => $subtotal,
                'amount_due' => $subtotal,
            ])->save();

            if ($rules['group_id'] !== null) {
                $this->syncTaxLines->execute($invoice, $rules['group_id'], $invoiceDate->toDateString());
            }

            $this->reconcileTotals($invoice->refresh());
            $this->markBilled($sources, (int) $invoice->id);
            $this->publishBilledMilestones($locked, $sources['milestones']);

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

        $this->periodGuard->execute($fiscalYear->id, $invoiceDate->toDateString(), $project->resolvedCompanyId(), $project->branch_id);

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

        // Pembulatan per entri dapat membuat qty x harga != nilai tagih: normalkan ke qty 1 x nilai agar basis
        // komersial pajak (qty x harga) persis sama dengan nilai tagih.
        foreach ($groups as $key => $group) {
            if (bccomp(bcmul($group['quantity'], $group['unit_price'], 6), $group['amount'], 6) !== 0) {
                $groups[$key]['quantity'] = '1.00';
                $groups[$key]['unit_price'] = $group['amount'];
            }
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
     * tanpa grup, dipilih grup aktif perusahaan proyek yang memiliki aturan `ppn_output` berlaku. Filter aktif +
     * perusahaan SELALU berlaku, juga untuk grup eksplisit (grup asing/nonaktif tidak pernah dipakai). Tanpa aturan = tanpa PPN.
     *
     * @return array{group_id: int|null, rules: Collection<int, TaxRule>}
     */
    private function resolveVatRules(?int $companyId, ?int $explicitGroupId, Carbon $date): array
    {
        $groupIds = TaxGroup::query()
            ->active()
            ->where(fn ($query) => $query->whereNull('company_id')->orWhere('company_id', $companyId))
            ->when($explicitGroupId !== null, fn ($query) => $query->whereKey($explicitGroupId))
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        foreach ($groupIds as $groupId) {
            $rules = $this->taxRules->activeRulesFor($groupId, $date)->sortBy(fn (TaxRule $rule): int => $rule->tax_type === 'ppn_output' ? 0 : 1)->values();

            if (! $rules->contains(fn (TaxRule $rule): bool => $rule->tax_type === 'ppn_output')) {
                continue;
            }

            // Pemotongan/inklusif/PPN masukan tidak didukung pada faktur proyek: grup eksplisit -> 422, otomatis -> dilewati.
            if ($rules->contains(fn (TaxRule $rule): bool => $rule->is_withholding || $rule->is_inclusive || $rule->tax_type === 'ppn_input')) {
                if ($explicitGroupId !== null) {
                    throw ApiErrorException::translated(422, 'projects.tax_group_unsupported', 'projects.tax_group_unsupported');
                }

                continue;
            }

            return ['group_id' => $groupId, 'rules' => $rules];
        }

        // Grup eksplisit yang tidak menghasilkan aturan PPN keluaran valid TIDAK boleh jatuh ke faktur tanpa pajak.
        if ($explicitGroupId !== null) {
            throw ApiErrorException::translated(422, 'projects.tax_group_unsupported', 'projects.tax_group_unsupported');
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
        // Draft ikut dihitung agar dua draft berurutan tidak menutup saldo aset kontrak yang sama dua kali.
        $remainingUnbilled = $this->positions->balances((int) $project->id, true)['unbilled'];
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

    private function createDraft(Project $project, ?int $companyId, Carbon $invoiceDate, FiscalYear $fiscalYear, ?string $notes, ?int $createdBy): CustomerInvoice
    {
        $paymentDays = (int) (Customer::query()->whereKey($project->customer_id)->value('payment_terms_days') ?: self::DEFAULT_PAYMENT_TERMS_DAYS);

        return CustomerInvoice::query()->create([
            'invoice_number' => app(CustomerInvoiceNumberGenerator::class)->next($companyId, $invoiceDate),
            'customer_id' => $project->customer_id,
            'branch_id' => $project->branch_id,
            'company_id' => $companyId,
            'department_id' => $project->department_id,
            'fiscal_year_id' => $fiscalYear->id,
            'invoice_date' => $invoiceDate->toDateString(),
            'due_date' => $invoiceDate->copy()->addDays($paymentDays)->toDateString(),
            'currency' => 'IDR',
            'exchange_rate' => '1.000000',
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
     * `line_total` awal = nilai tagih; `tax_percent` diisi dari tarif aturan agar SyncDocumentTaxLinesAction
     * membentuk baris pajaknya. `line_total` final direkonsiliasi di reconcileTotals().
     *
     * @param  list<array{description: string, quantity: string, unit_price: string, amount: string, account_id: int}>  $items
     * @param  Collection<int, TaxRule>  $rules
     * @return string subtotal (DPP) faktur
     */
    private function createItems(CustomerInvoice $invoice, array $items, Collection $rules): string
    {
        $subtotal = '0.00';
        $taxPercent = $rules->isEmpty() ? '0' : (string) $rules->first()->rate_percent;

        foreach ($items as $item) {
            CustomerInvoiceItem::query()->create([
                'customer_invoice_id' => $invoice->id,
                'account_id' => $item['account_id'],
                'description' => $item['description'],
                'quantity' => $item['quantity'],
                'unit_price' => $item['unit_price'],
                'discount_percent' => '0.00',
                'tax_percent' => bcadd($taxPercent, '0', self::SCALE),
                'line_total' => $item['amount'],
            ]);

            $subtotal = bcadd($subtotal, $item['amount'], self::SCALE);
        }

        return $subtotal;
    }

    /**
     * Rekonsiliasi pasca-sinkron pajak: `line_total` = DPP baris + pajak non-withholding baris tersebut (dari
     * document_tax_lines tersimpan), lalu header subtotal + pajak = grand_total = jumlah line_total. Snapshot
     * `base_*` (kurs 1, IDR) diisi. Selisih yang tak dapat direkonsiliasi -> 422 (fail closed).
     */
    private function reconcileTotals(CustomerInvoice $invoice): void
    {
        $invoice->load('items');
        /** @var EloquentCollection<int, TaxDocumentLine> $taxLines */
        $taxLines = $invoice->taxDocumentLines()->get();
        $taxByItem = [];
        $baseByItem = [];

        foreach ($invoice->items as $item) {
            $baseByItem[(int) $item->id] = bcmul((string) $item->quantity, (string) $item->unit_price, self::SCALE);
        }

        foreach ($taxLines as $line) {
            // DPP baris pajak harus persis sama dengan DPP item (GL, subledger, dan TaxDocumentLine tidak boleh selisih 1 sen).
            if ($line->is_withholding
                || ! isset($baseByItem[(int) $line->taxable_item_id])
                || bccomp((string) $line->base_amount, $baseByItem[(int) $line->taxable_item_id], self::SCALE) !== 0) {
                throw ApiErrorException::translated(422, 'projects.tax_group_unsupported', 'projects.tax_group_unsupported');
            }

            $taxByItem[(int) $line->taxable_item_id] = bcadd($taxByItem[(int) $line->taxable_item_id] ?? '0.00', (string) $line->tax_amount, self::SCALE);
        }

        $subtotal = '0.00';
        $lineTotalSum = '0.00';

        foreach ($invoice->items as $item) {
            $base = $baseByItem[(int) $item->id];
            $lineTotal = bcadd($base, $taxByItem[(int) $item->id] ?? '0.00', self::SCALE);
            $item->forceFill(['line_total' => $lineTotal])->save();
            $subtotal = bcadd($subtotal, $base, self::SCALE);
            $lineTotalSum = bcadd($lineTotalSum, $lineTotal, self::SCALE);
        }

        $tax = bcadd((string) $invoice->tax_amount, '0', self::SCALE);
        $grand = bcadd($subtotal, $tax, self::SCALE);

        if (bccomp($subtotal, bcadd((string) $invoice->subtotal, '0', self::SCALE), self::SCALE) !== 0
            || bccomp($lineTotalSum, $grand, self::SCALE) !== 0
            || ($taxLines->isNotEmpty() && bccomp(bcadd((string) $invoice->grand_total, '0', self::SCALE), $grand, self::SCALE) !== 0)) {
            throw ApiErrorException::translated(422, 'projects.tax_group_unsupported', 'projects.tax_group_unsupported');
        }

        $invoice->forceFill([
            'subtotal' => $subtotal,
            'tax_amount' => $tax,
            'grand_total' => $grand,
            'amount_due' => bcsub(bcsub($grand, (string) $invoice->amount_received, self::SCALE), (string) $invoice->credit_note_amount, self::SCALE),
            'exchange_rate' => '1.000000',
            'base_subtotal' => $subtotal,
            'base_tax_amount' => $tax,
            'base_grand_total' => $grand,
        ])->save();
    }

    /**
     * Event webhook `project.milestone_billed` per termin yang baru ditagih (antre afterCommit; bukan HTTP sinkron).
     *
     * @param  list<int>  $milestoneIds
     */
    private function publishBilledMilestones(Project $project, array $milestoneIds): void
    {
        if ($milestoneIds === []) {
            return;
        }

        ProjectMilestone::query()->whereIn('id', $milestoneIds)->orderBy('sequence')->get()
            ->each(fn (ProjectMilestone $milestone) => $this->webhooks->projectMilestoneBilled($project, $milestone));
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

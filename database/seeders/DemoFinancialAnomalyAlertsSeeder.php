<?php

namespace Database\Seeders;

use App\Models\ApPayment;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FinancialAnomalyAlert;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Data demo Proactive Financial Anomaly Guard (T8A-PR5b, #1658).
 *
 * Menyusun empat temuan STATUTORY pada perusahaan utama dan cabang pusat untuk
 * keempat aturan serta seluruh tahap workflow (open, acknowledged, resolved,
 * dismissed). Seeder hanya membaca tagihan pemasok, jurnal, dan pembayaran AP
 * yang sudah ada; tidak ada mutasi ke buku besar maupun subledger.
 */
class DemoFinancialAnomalyAlertsSeeder extends Seeder
{
    /**
     * @var array<string, string>
     */
    private const RESOLUTION_NOTES = [
        FinancialAnomalyAlert::RULE_OFF_HOURS_MANUAL_JOURNAL => 'Sudah dikonfirmasi ke tim akuntansi; jurnal menunggu kelengkapan bukti pendukung sebelum ditutup.',
        FinancialAnomalyAlert::RULE_UNIT_PRICE_SPIKE => 'Selisih harga sudah diverifikasi dengan kontrak pemasok dan koreksi tagihan telah diproses.',
        FinancialAnomalyAlert::RULE_SPLIT_PAYMENT_THRESHOLD => 'Pembayaran dipecah sesuai jadwal termin kontrak yang disetujui direktur keuangan.',
    ];

    public function run(): void
    {
        $company = Company::query()->orderByDesc('is_default')->orderBy('id')->first();
        $branch = $company === null ? null : (Branch::query()
            ->where('company_id', $company->id)
            ->where('name', DemoMasterData::BRANCH_HEAD_OFFICE)
            ->orderBy('id')
            ->first()
            ?? Branch::query()->where('company_id', $company->id)->orderBy('id')->first());

        if ($company === null || $branch === null) {
            return;
        }

        $adminId = User::query()->where('email', config('app.admin'))->value('id')
            ?? User::query()->orderBy('id')->value('id');
        $adminId = $adminId === null ? null : (int) $adminId;

        DB::transaction(function () use ($company, $branch, $adminId): void {
            $this->seedDuplicateBill((int) $company->id, (int) $branch->id);
            $this->seedOffHoursJournal((int) $company->id, (int) $branch->id, $adminId);
            $this->seedUnitPriceSpike((int) $company->id, (int) $branch->id, $adminId);
            $this->seedSplitPayment((int) $company->id, (int) $branch->id, $adminId);
        });
    }

    private function seedDuplicateBill(int $companyId, int $branchId): void
    {
        $bills = SupplierBill::query()
            ->where('company_id', $companyId)
            ->where('branch_id', $branchId)
            ->whereIn('status', ['confirmed', 'partially_paid', 'paid', 'overdue'])
            ->where('is_opening_balance', false)
            ->where('grand_total', '>', 0)
            ->whereDate('bill_date', '<=', now()->toDateString())
            ->orderBy('supplier_id')
            ->orderBy('bill_date')
            ->orderBy('id')
            ->get(['id', 'bill_number', 'supplier_invoice_number', 'supplier_id', 'bill_date', 'grand_total', 'currency']);

        $target = null;
        $original = null;

        foreach ($bills->groupBy('supplier_id') as $supplierBills) {
            $items = $supplierBills->values();

            for ($index = 1; $index < $items->count(); $index++) {
                for ($earlier = $index - 1; $earlier >= 0; $earlier--) {
                    $gap = Carbon::parse($items[$earlier]->bill_date)
                        ->diffInDays(Carbon::parse($items[$index]->bill_date));

                    if ($gap <= 7) {
                        $target = $items[$index];
                        $original = $items[$earlier];

                        break 2;
                    }
                }
            }
        }

        if ($target === null || $original === null) {
            return;
        }

        $supplierName = Supplier::query()->whereKey($target->supplier_id)->value('name');
        $targetNumber = $target->bill_number ?? ('#' . $target->id);
        $originalNumber = $original->bill_number ?? ('#' . $original->id);
        $invoiceA = $this->normalizedReference($target->supplier_invoice_number);
        $invoiceB = $this->normalizedReference($original->supplier_invoice_number);
        $matchBasis = $invoiceA !== '' && $invoiceA === $invoiceB
            ? 'invoice_number_and_amount'
            : 'amount_window';
        $grandTotal = (string) $target->grand_total;

        $this->upsertAlert(
            $companyId,
            $branchId,
            FinancialAnomalyAlert::RULE_DUPLICATE_SUPPLIER_BILL,
            FinancialAnomalyAlert::SEVERITY_HIGH,
            FinancialAnomalyAlert::STATUS_OPEN,
            'supplier_bill',
            (int) $target->id,
            $targetNumber,
            sprintf(
                'Tagihan pemasok %s senilai %s terdeteksi ganda dengan %s dari %s dalam 7 hari.',
                $targetNumber,
                $this->formatIdr($grandTotal),
                $originalNumber,
                $supplierName ?? ('pemasok #' . (int) $target->supplier_id),
            ),
            [
                'supplier_id' => (int) $target->supplier_id,
                'duplicate_of_bill_id' => (int) $original->id,
                'duplicate_of_bill_number' => $original->bill_number,
                'grand_total' => $grandTotal,
                'currency' => (string) $target->currency,
                'bill_date' => $this->dateString($target->bill_date),
                'duplicate_of_bill_date' => $this->dateString($original->bill_date),
                'match_basis' => $matchBasis,
            ],
            now()->subHours(5),
            null,
        );
    }

    private function seedOffHoursJournal(int $companyId, int $branchId, ?int $adminId): void
    {
        $journal = JournalEntry::query()
            ->where('company_id', $companyId)
            ->where('branch_id', $branchId)
            ->where('status', 'posted')
            ->whereNotIn('journal_type', ['opening', 'closing', 'system'])
            ->where(function ($query): void {
                $query->whereNull('source_type')
                    ->orWhere('source_type', '')
                    ->orWhere('source_type', 'manual');
            })
            ->withSum('lines as total_debit', 'debit')
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->first();

        if ($journal === null) {
            return;
        }

        $totalDebit = bcadd('0', (string) ($journal->getAttribute('total_debit') ?? '0'), 2);
        $entryDate = $this->dateString($journal->entry_date);
        $local = Carbon::parse($entryDate . ' 23:15:00', 'Asia/Jakarta');
        $localDay = $local->locale('id')->dayName;
        $description = trim((string) $journal->description) !== ''
            ? (string) $journal->description
            : 'jurnal manual';
        $threshold = config('anomaly_guard.off_hours_threshold_base', '10000000');
        $threshold = is_numeric($threshold) ? (string) $threshold : '10000000';
        $reference = trim((string) $journal->reference) !== ''
            ? (string) $journal->reference
            : 'Jurnal #' . $journal->id;

        $this->upsertAlert(
            $companyId,
            $branchId,
            FinancialAnomalyAlert::RULE_OFF_HOURS_MANUAL_JOURNAL,
            FinancialAnomalyAlert::SEVERITY_MEDIUM,
            FinancialAnomalyAlert::STATUS_ACKNOWLEDGED,
            'journal_entry',
            (int) $journal->id,
            $reference,
            sprintf(
                'Jurnal manual "%s" diposting pada %s, %s WIB dengan total debit %s.',
                $description,
                $localDay,
                $local->format('H:i'),
                $this->formatIdr($totalDebit),
            ),
            [
                'journal_entry_id' => (int) $journal->id,
                'description' => $description,
                'journal_type' => (string) $journal->journal_type,
                'source_type' => $journal->source_type !== null ? (string) $journal->source_type : null,
                'total_debit' => $totalDebit,
                'threshold_base' => $threshold,
                'posted_at_wib' => $local->toIso8601String(),
                'local_day' => $localDay,
                'local_time' => $local->format('H:i'),
                'is_weekend' => $local->isSaturday() || $local->isSunday(),
                'is_off_hours' => true,
            ],
            now()->subDays(2),
            $adminId,
            self::RESOLUTION_NOTES[FinancialAnomalyAlert::RULE_OFF_HOURS_MANUAL_JOURNAL],
            now()->subDay(),
        );
    }

    private function seedUnitPriceSpike(int $companyId, int $branchId, ?int $adminId): void
    {
        /** @var object{item_id: int|string, supplier_bill_id: int|string, product_id: int|string, unit_price: string, bill_number: string|null, exchange_rate: string|float|null}|null $row */
        $row = DB::table('supplier_bill_items as i')
            ->join('supplier_bills as b', 'b.id', '=', 'i.supplier_bill_id')
            ->where('b.company_id', $companyId)
            ->where('b.branch_id', $branchId)
            ->whereIn('b.status', ['confirmed', 'partially_paid', 'paid', 'overdue'])
            ->where('b.is_opening_balance', false)
            ->where('i.is_opening_balance', false)
            ->whereNotNull('i.product_id')
            ->whereDate('b.bill_date', '<=', now()->subDays(5)->toDateString())
            ->orderByDesc('b.bill_date')
            ->orderByDesc('i.id')
            ->select([
                'i.id as item_id',
                'i.supplier_bill_id',
                'i.product_id',
                'i.unit_price',
                'b.bill_number',
                'b.exchange_rate',
            ])
            ->first();

        if ($row === null) {
            return;
        }

        $unitPrice = (string) $row->unit_price;
        $rate = is_numeric($row->exchange_rate) && (float) $row->exchange_rate > 0
            ? (string) $row->exchange_rate
            : '1';
        $basePrice = bcmul($unitPrice, $rate, 6);
        $spikeRatio = '1.85';
        $historicalAverage = bcdiv($basePrice, $spikeRatio, 6);
        $historicalCount = DB::table('supplier_bill_items as i')
            ->join('supplier_bills as b', 'b.id', '=', 'i.supplier_bill_id')
            ->where('b.company_id', $companyId)
            ->where('i.product_id', $row->product_id)
            ->where('i.id', '!=', $row->item_id)
            ->count();
        $historicalCount = max(3, $historicalCount);
        $productName = Product::query()->whereKey($row->product_id)->value('name');
        $ratioDisplay = str_replace('.', ',', bcdiv($basePrice, $historicalAverage, 2));

        $this->upsertAlert(
            $companyId,
            $branchId,
            FinancialAnomalyAlert::RULE_UNIT_PRICE_SPIKE,
            FinancialAnomalyAlert::SEVERITY_HIGH,
            FinancialAnomalyAlert::STATUS_RESOLVED,
            'supplier_bill_item',
            (int) $row->item_id,
            $row->bill_number !== null ? (string) $row->bill_number : null,
            sprintf(
                'Harga satuan item #%d untuk produk %s sebesar %s adalah %sx rata-rata historis %s dari %d baris.',
                (int) $row->item_id,
                $productName ?? ('#' . (int) $row->product_id),
                $this->formatIdr($basePrice),
                $ratioDisplay,
                $this->formatIdr($historicalAverage),
                $historicalCount,
            ),
            [
                'product_id' => (int) $row->product_id,
                'supplier_bill_id' => (int) $row->supplier_bill_id,
                'unit_price' => $unitPrice,
                'exchange_rate' => $rate,
                'base_unit_price' => $basePrice,
                'historical_avg_base_unit_price' => $historicalAverage,
                'historical_count' => $historicalCount,
                'ratio_threshold' => '1.50',
            ],
            now()->subDays(4),
            $adminId,
            self::RESOLUTION_NOTES[FinancialAnomalyAlert::RULE_UNIT_PRICE_SPIKE],
            now()->subDays(3),
        );
    }

    private function seedSplitPayment(int $companyId, int $branchId, ?int $adminId): void
    {
        $threshold = config('anomaly_guard.split_payment_threshold_base', '50000000');
        $threshold = is_numeric($threshold) ? (string) $threshold : '50000000';
        $payment = null;
        $base = '0';

        $candidates = ApPayment::query()
            ->where('company_id', $companyId)
            ->where('branch_id', $branchId)
            ->whereNotIn('status', ['cancelled', 'void'])
            ->whereDate('payment_date', '<=', now()->subDays(3)->toDateString())
            ->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->get(['id', 'payment_number', 'supplier_id', 'payment_date', 'total_amount', 'base_amount', 'exchange_rate']);

        foreach ($candidates as $candidate) {
            $rate = is_numeric($candidate->exchange_rate) && (float) $candidate->exchange_rate > 0
                ? (string) $candidate->exchange_rate
                : '1';
            $candidateBase = $candidate->base_amount !== null
                ? bcadd('0', (string) $candidate->base_amount, 2)
                : bcmul((string) $candidate->total_amount, $rate, 2);

            if (bccomp($candidateBase, '0', 2) <= 0 || bccomp($candidateBase, $threshold, 2) >= 0) {
                continue;
            }

            $payment = $candidate;
            $base = $candidateBase;

            break;
        }

        if ($payment === null) {
            return;
        }

        $paymentCount = max(2, (int) ceil(((float) $threshold) / (float) $base));
        $dailyTotal = bcmul($base, (string) $paymentCount, 2);
        $date = $this->dateString($payment->payment_date);
        $dateLabel = Carbon::parse($date)->locale('id')->translatedFormat('j F Y');
        $supplierName = Supplier::query()->whereKey($payment->supplier_id)->value('name');

        $this->upsertAlert(
            $companyId,
            $branchId,
            FinancialAnomalyAlert::RULE_SPLIT_PAYMENT_THRESHOLD,
            FinancialAnomalyAlert::SEVERITY_CRITICAL,
            FinancialAnomalyAlert::STATUS_DISMISSED,
            'ap_payment',
            (int) $payment->id,
            $payment->payment_number !== null ? (string) $payment->payment_number : ('PAY #' . $payment->id),
            sprintf(
                'Pemasok %s menerima %d pembayaran pada %s di bawah ambang %s dengan total %s.',
                $supplierName ?? ('#' . (int) $payment->supplier_id),
                $paymentCount,
                $dateLabel,
                $this->formatIdr($threshold),
                $this->formatIdr($dailyTotal),
            ),
            [
                'supplier_id' => (int) $payment->supplier_id,
                'payment_date' => $date,
                'payment_count' => $paymentCount,
                'daily_total_base' => $dailyTotal,
                'threshold_base' => $threshold,
                'earliest_payment_id' => (int) $payment->id,
                'latest_payment_id' => (int) $payment->id,
                'branch_id' => $branchId,
            ],
            now()->subDays(2),
            $adminId,
            self::RESOLUTION_NOTES[FinancialAnomalyAlert::RULE_SPLIT_PAYMENT_THRESHOLD],
            now()->subDay(),
        );
    }

    /**
     * @param  array<string, scalar|null>  $evidence
     */
    private function upsertAlert(
        int $companyId,
        ?int $branchId,
        string $ruleCode,
        string $severity,
        string $status,
        string $subjectType,
        int $subjectId,
        ?string $subjectReference,
        string $summary,
        array $evidence,
        Carbon $detectedAt,
        ?int $adminId,
        ?string $resolutionNote = null,
        ?Carbon $resolvedAt = null,
    ): void {
        $closed = in_array($status, FinancialAnomalyAlert::RESOLVABLE_STATUSES, true);

        FinancialAnomalyAlert::query()->updateOrCreate(
            [
                'company_id' => $companyId,
                'rule_code' => $ruleCode,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
            ],
            [
                'branch_id' => $branchId,
                'book_code' => FinancialAnomalyAlert::BOOK_STATUTORY,
                'severity' => $severity,
                'status' => $status,
                'subject_reference' => $subjectReference,
                'summary' => $summary,
                'evidence_json' => $evidence,
                'detected_at' => $detectedAt,
                'resolved_by' => $closed ? $adminId : null,
                'resolved_at' => $closed ? $resolvedAt : null,
                'resolution_note' => $closed ? $resolutionNote : null,
            ],
        );
    }

    private function formatIdr(string $amount): string
    {
        return 'IDR ' . number_format((float) $amount, 0, ',', '.');
    }

    private function dateString(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return substr((string) $value, 0, 10);
    }

    private function normalizedReference(?string $value): string
    {
        return $value === null ? '' : strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $value));
    }
}

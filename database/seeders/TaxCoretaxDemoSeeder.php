<?php

namespace Database\Seeders;

use App\Models\ArReceipt;
use App\Models\Branch;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\CustomerInvoice;
use App\Models\SupplierBill;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\User;
use App\Models\WithholdingTaxSlip;
use App\Services\Tax\CoretaxBatchDatasetResolver;
use App\Services\Tax\CoretaxXmlExporter;
use App\Support\Demo\DemoCalendar;
use App\Support\ExportStorage;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Data demo modul Pajak & Coretax (#1159): Faktur Pajak, Bukti Potong PPh 23, dan batch ekspor Coretax
 * di SEMUA tahap siklus hidupnya.
 *
 * - Faktur Pajak: draft, ready_to_export, exported, reported, replaced (+ Faktur Pengganti), cancelled.
 * - Bukti Potong: draft, issued, allocated, exported, void.
 * - Batch ekspor: queued, processing, completed (berkas XML nyata dari exporter), failed.
 *
 * Idempoten: faktur memakai kunci dokumen sumber + urutan pengganti, bukti potong memakai kunci
 * (cabang, arah, nomor), batch memakai akhiran nomor tetap. Seed ulang tidak menggandakan baris.
 *
 * Hanya MEMBACA faktur penjualan dan tagihan pemasok yang sudah ada sebagai dokumen sumber. Tidak ada
 * jurnal, mutasi stok, saldo GL, status dokumen AR/AP, maupun alokasi pelunasan yang diubah, sehingga
 * rekonsiliasi buku besar demo tetap sama. Persetujuan konsultan (U6) pada templat dan aturan pajak
 * TIDAK dipalsukan: batch yang gagal menunjukkan gerbang tersebut bekerja.
 *
 * Bergantung pada TaxRuleSeeder dan CoretaxExportTemplateSeeder; tanpa keduanya bagian terkait dilewati.
 * Dilewati pada APP_ENV=production karena melengkapi identitas pajak master demo.
 */
class TaxCoretaxDemoSeeder extends Seeder
{
    private const CUSTOMER_NPWP = ['0013891827054000', '0024561893071000', '0031775428092000', '0042268194013000', '0057390816025000'];

    private const SUPPLIER_NPWP = ['0108563247019000', '0213647580036000', '0326195478048000', '0437820916051000', '0548712369063000'];

    private const BRANCH_NPWP = '0961234567012000';

    /** Kode objek pajak DJP untuk jasa konsultan, wajib ada di berkas BPPU. */
    private const WITHHOLDING_OBJECT_CODE = '24-104-03';

    private const INVOICE_STATUSES = ['sent', 'partially_paid', 'paid', 'overdue'];

    private const BILL_STATUSES = ['confirmed', 'partially_paid', 'paid', 'overdue'];

    private const U6_ERROR = 'Templat ekspor belum disetujui konsultan pajak (U6) untuk produksi.';

    /** @var list<array<string, mixed>> */
    private const OUTPUT_PLAN = [
        ['key' => 'out-draft', 'status' => TaxInvoice::STATUS_DRAFT, 'prefix' => '010.000', 'serial' => 10001],
        ['key' => 'out-ready', 'status' => TaxInvoice::STATUS_READY_TO_EXPORT, 'prefix' => '010.000', 'serial' => 10002],
        [
            'key' => 'out-replaced',
            'status' => TaxInvoice::STATUS_REPLACED,
            'prefix' => '010.000',
            'serial' => 10006,
            'replacement' => ['key' => 'out-replacement', 'status' => TaxInvoice::STATUS_READY_TO_EXPORT, 'prefix' => '011.000', 'serial' => 10006],
        ],
        ['key' => 'out-exported', 'status' => TaxInvoice::STATUS_EXPORTED, 'prefix' => '010.000', 'serial' => 10003],
        ['key' => 'out-cancelled', 'status' => TaxInvoice::STATUS_CANCELLED, 'prefix' => '010.000', 'serial' => 10004],
        ['key' => 'out-reported', 'status' => TaxInvoice::STATUS_REPORTED, 'prefix' => '010.000', 'serial' => 10005],
    ];

    /** @var list<array<string, mixed>> */
    private const INPUT_PLAN = [
        ['key' => 'in-ready', 'status' => TaxInvoice::STATUS_READY_TO_EXPORT, 'prefix' => '010.004', 'serial' => 31542],
        ['key' => 'in-draft', 'status' => TaxInvoice::STATUS_DRAFT, 'prefix' => '010.004', 'serial' => 31877],
    ];

    /** @var list<array<string, mixed>> */
    private const SLIP_PLAN = [
        ['key' => 'slip-draft', 'number' => 'BPPU-26-000101', 'status' => WithholdingTaxSlip::STATUS_DRAFT, 'direction' => WithholdingTaxSlip::DIRECTION_PAYABLE_WITHHELD, 'rule' => 'PPH23-JASA-PAYABLE', 'index' => 0],
        ['key' => 'slip-issued', 'number' => 'BPPU-26-000102', 'status' => WithholdingTaxSlip::STATUS_ISSUED, 'direction' => WithholdingTaxSlip::DIRECTION_PAYABLE_WITHHELD, 'rule' => 'PPH23-JASA-PAYABLE', 'index' => 1],
        ['key' => 'slip-exported', 'number' => 'BPPU-26-000103', 'status' => WithholdingTaxSlip::STATUS_EXPORTED, 'direction' => WithholdingTaxSlip::DIRECTION_PAYABLE_WITHHELD, 'rule' => 'PPH23-JASA-PAYABLE', 'index' => 2],
        ['key' => 'slip-allocated', 'number' => '2606A4F7K2', 'status' => WithholdingTaxSlip::STATUS_ALLOCATED, 'direction' => WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT, 'rule' => 'PPH23-JASA-PREPAID', 'index' => 0],
        ['key' => 'slip-void', 'number' => '2606B8M3Q9', 'status' => WithholdingTaxSlip::STATUS_VOID, 'direction' => WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT, 'rule' => 'PPH23-JASA-PREPAID', 'index' => 1],
    ];

    /** @var list<array<string, string>> */
    private const BATCH_PLAN = [
        ['suffix' => 'K7M2Q9XD', 'type' => CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, 'status' => CoretaxExportBatch::STATUS_COMPLETED, 'anchor' => 'out-exported'],
        ['suffix' => 'R4T8W3ZN', 'type' => CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, 'status' => CoretaxExportBatch::STATUS_COMPLETED, 'anchor' => 'out-reported'],
        ['suffix' => 'H5J9C2LP', 'type' => CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_XML, 'status' => CoretaxExportBatch::STATUS_COMPLETED, 'anchor' => 'slip-exported'],
        ['suffix' => 'F3V6B8YA', 'type' => CoretaxExportTemplate::TYPE_VAT_INPUT_CSV, 'status' => CoretaxExportBatch::STATUS_QUEUED, 'anchor' => 'in-ready'],
        ['suffix' => 'M9S2D7QE', 'type' => CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_CSV, 'status' => CoretaxExportBatch::STATUS_PROCESSING, 'anchor' => 'slip-issued'],
        ['suffix' => 'P2X8L5GU', 'type' => CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, 'status' => CoretaxExportBatch::STATUS_FAILED, 'anchor' => 'out-ready'],
    ];

    public function run(): void
    {
        if (app()->environment('production')) {
            return;
        }

        $branch = Branch::query()->orderBy('id')->first();

        if ($branch === null) {
            return;
        }

        $userId = User::query()->where('email', config('app.admin'))->value('id');

        $this->seedBranchIdentity($branch);
        $this->seedPartyIdentities();
        $this->seedTaxObjectCode();

        $records = [
            ...$this->seedInvoices($branch, $userId, CustomerInvoice::class, TaxInvoice::DIRECTION_OUTPUT, self::OUTPUT_PLAN),
            ...$this->seedInvoices($branch, $userId, SupplierBill::class, TaxInvoice::DIRECTION_INPUT, self::INPUT_PLAN),
            ...$this->seedSlips($branch, $userId),
        ];

        $this->seedBatches($branch, $userId, $records);
    }

    private function seedBranchIdentity(Branch $branch): void
    {
        DB::table('branches')
            ->where('id', $branch->id)
            ->whereNull('npwp_16')
            ->update([
                'npwp_16' => self::BRANCH_NPWP,
                'nitku_22' => self::BRANCH_NPWP . '000000',
                'is_pkp' => true,
                'tax_office_code' => '026',
                'tax_address' => 'Jl. Jenderal Sudirman Kav. 52-53, Jakarta Selatan 12190',
            ]);

        $branch->refresh();
    }

    /**
     * Lengkapi identitas pajak pelanggan dan pemasok yang belum punya NPWP (tidak menimpa isian pengguna).
     */
    private function seedPartyIdentities(): void
    {
        foreach (['customers' => self::CUSTOMER_NPWP, 'suppliers' => self::SUPPLIER_NPWP] as $table => $npwps) {
            $parties = DB::table($table)->whereNull('npwp_16')->orderBy('id')->get(['id', 'address']);

            foreach ($parties as $party) {
                $npwp = $npwps[$party->id % count($npwps)];

                DB::table($table)->where('id', $party->id)->update([
                    'npwp_16' => $npwp,
                    'nitku_22' => $npwp . '000000',
                    'is_pkp' => true,
                    'tax_address' => $party->address,
                ]);
            }
        }
    }

    /**
     * TaxRuleSeeder sengaja mengosongkan kode objek pajak karena jenis jasa tiap perusahaan berbeda.
     */
    private function seedTaxObjectCode(): void
    {
        TaxRule::query()
            ->where('code', 'PPH23-JASA-PAYABLE')
            ->whereNull('tax_object_code')
            ->first()
            ?->update(['tax_object_code' => self::WITHHOLDING_OBJECT_CODE]);
    }

    /**
     * @param  class-string<CustomerInvoice|SupplierBill>  $sourceClass
     * @param  list<array<string, mixed>>  $plan
     * @return array<string, TaxInvoice>
     */
    private function seedInvoices(Branch $branch, ?int $userId, string $sourceClass, string $direction, array $plan): array
    {
        $sources = $this->eligibleSources($sourceClass, (int) $branch->id, count($plan));
        $records = [];

        foreach ($plan as $index => $row) {
            $source = $sources->get($index);

            if ($source === null) {
                continue;
            }

            $invoice = $this->persistInvoice($branch, $userId, $direction, $row, $source);
            $records[$row['key']] = $invoice;

            if (isset($row['replacement'])) {
                $records[$row['replacement']['key']] = $this->persistInvoice($branch, $userId, $direction, $row['replacement'], $source, $invoice);
            }
        }

        return $records;
    }

    /**
     * Dokumen sumber: dokumen berpajak pada tahun fiskal terbuka berjalan didahulukan, lalu urut id
     * agar pilihan stabil antar seed. Tahun fiskal lampau ditutup DemoPeriodClosingSeeder sehingga
     * aksi (batalkan/terbitkan/void) pada dokumen di dalamnya akan ditolak 422.
     *
     * @param  class-string<CustomerInvoice|SupplierBill>  $sourceClass
     * @return Collection<int, covariant CustomerInvoice|SupplierBill>
     */
    private function eligibleSources(string $sourceClass, int $branchId, int $limit): Collection
    {
        $isInvoice = $sourceClass === CustomerInvoice::class;
        $dateColumn = $isInvoice ? 'invoice_date' : 'bill_date';
        $openFrom = DemoCalendar::currentFiscalYear()?->start_date->toDateString();

        return $sourceClass::query()
            ->with($isInvoice ? 'customer' : 'supplier')
            ->where('branch_id', $branchId)
            ->where('tax_amount', '>', 0)
            ->whereIn('status', $isInvoice ? self::INVOICE_STATUSES : self::BILL_STATUSES)
            ->when($openFrom !== null, fn ($query) => $query->orderByRaw("CASE WHEN {$dateColumn} >= ? THEN 0 ELSE 1 END", [$openFrom]))
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /**
     * @return array{date: Carbon, party: object, dpp: string, ppn: string}
     */
    private function sourceFacts(CustomerInvoice|SupplierBill $source): array
    {
        $isInvoice = $source instanceof CustomerInvoice;

        return [
            'date' => Carbon::parse($isInvoice ? $source->invoice_date : $source->bill_date),
            'party' => $isInvoice ? $source->customer : $source->supplier,
            'dpp' => bcsub((string) $source->subtotal, (string) $source->discount_amount, 2),
            'ppn' => (string) $source->tax_amount,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function persistInvoice(Branch $branch, ?int $userId, string $direction, array $row, CustomerInvoice|SupplierBill $source, ?TaxInvoice $replaced = null): TaxInvoice
    {
        $facts = $this->sourceFacts($source);
        $date = $facts['date'];
        $party = $facts['party'];
        $isIssued = $row['status'] !== TaxInvoice::STATUS_DRAFT;

        return TaxInvoice::query()->updateOrCreate(
            [
                'source_type' => $source->getMorphClass(),
                'source_id' => $source->getKey(),
                'replacement_sequence' => $replaced === null ? 0 : 1,
            ],
            [
                'branch_id' => $branch->id,
                'company_id' => $branch->company_id,
                'direction' => $direction,
                'document_kind' => $replaced === null ? TaxInvoice::KIND_FAKTUR_PAJAK : TaxInvoice::KIND_FAKTUR_PENGGANTI,
                'replaced_tax_invoice_id' => $replaced?->id,
                'tax_invoice_number' => sprintf('%s-%s.%08d', $row['prefix'], $date->format('y'), $row['serial']),
                'transaction_code' => '01',
                'tax_date' => $date->toDateString(),
                'tax_period_month' => $date->month,
                'tax_period_year' => $date->year,
                'counterparty_name' => $party->name,
                'counterparty_npwp_16' => $party->npwp_16,
                'counterparty_nitku_22' => $party->nitku_22,
                'counterparty_address' => $party->tax_address ?? $party->address,
                'currency' => 'IDR',
                'tax_exchange_rate' => '1.000000',
                'dpp_idr' => $facts['dpp'],
                'ppn_idr' => $facts['ppn'],
                'ppnbm_idr' => '0.00',
                'status' => $row['status'],
                'journal_entry_id' => $source->journal_entry_id,
                'created_by' => $userId,
                'approved_by' => $isIssued ? $userId : null,
                'approved_at' => $isIssued ? $date->copy()->setTime(15, 30) : null,
            ],
        );
    }

    /**
     * @return array<string, WithholdingTaxSlip>
     */
    private function seedSlips(Branch $branch, ?int $userId): array
    {
        $sources = [
            WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT => $this->eligibleSources(CustomerInvoice::class, (int) $branch->id, 2),
            WithholdingTaxSlip::DIRECTION_PAYABLE_WITHHELD => $this->eligibleSources(SupplierBill::class, (int) $branch->id, 3),
        ];
        $records = [];

        foreach (self::SLIP_PLAN as $row) {
            $source = $sources[$row['direction']]->get($row['index']);
            $rule = TaxRule::query()->where('code', $row['rule'])->first();

            if ($source === null || $rule === null) {
                continue;
            }

            $records[$row['key']] = $this->persistSlip($branch, $userId, $row, $source, $rule);
        }

        return $records;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function persistSlip(Branch $branch, ?int $userId, array $row, CustomerInvoice|SupplierBill $source, TaxRule $rule): WithholdingTaxSlip
    {
        $facts = $this->sourceFacts($source);
        $date = $facts['date'];
        $party = $facts['party'];
        $isReceivable = $source instanceof CustomerInvoice;
        $withheld = bcadd(bcdiv(bcmul($facts['dpp'], (string) $rule->rate_percent, 8), '100', 8), '0.005', 2);

        return WithholdingTaxSlip::query()->updateOrCreate(
            ['branch_id' => $branch->id, 'direction' => $row['direction'], 'slip_number' => $row['number']],
            [
                'company_id' => $branch->company_id,
                'slip_date' => $date->toDateString(),
                'tax_period_month' => $date->month,
                'tax_period_year' => $date->year,
                'tax_rule_id' => $rule->id,
                'account_id' => $rule->account_id,
                'customer_invoice_id' => $isReceivable ? $source->getKey() : null,
                'supplier_bill_id' => $isReceivable ? null : $source->getKey(),
                'ar_receipt_id' => $row['status'] === WithholdingTaxSlip::STATUS_ALLOCATED ? $this->receiptIdFor($source) : null,
                'counterparty_name' => $party->name,
                'counterparty_npwp_16' => $party->npwp_16,
                'counterparty_nitku_22' => $party->nitku_22,
                'dpp_amount' => $facts['dpp'],
                'rate_percent_snapshot' => (string) $rule->rate_percent,
                'withholding_amount' => $withheld,
                'currency' => 'IDR',
                'tax_exchange_rate' => '1.000000',
                'withholding_amount_idr' => $withheld,
                'status' => $row['status'],
                'created_by' => $userId,
            ],
        );
    }

    /**
     * Penerimaan terkonfirmasi milik pelanggan faktur (hanya ditautkan, alokasi tidak disentuh).
     */
    private function receiptIdFor(CustomerInvoice|SupplierBill $source): ?int
    {
        if (! $source instanceof CustomerInvoice) {
            return null;
        }

        $id = ArReceipt::query()
            ->where('customer_id', $source->customer_id)
            ->where('branch_id', $source->branch_id)
            ->where('status', 'confirmed')
            ->orderBy('id')
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * @param  array<string, TaxInvoice|WithholdingTaxSlip>  $records
     */
    private function seedBatches(Branch $branch, ?int $userId, array $records): void
    {
        foreach (self::BATCH_PLAN as $plan) {
            $anchor = $records[$plan['anchor']] ?? null;
            $template = CoretaxExportTemplate::query()
                ->where('export_type', $plan['type'])
                ->where('is_active', true)
                ->orderBy('id')
                ->first();

            if ($anchor === null || $template === null) {
                continue;
            }

            $this->persistBatch($branch, $userId, $plan, $template, $anchor);
        }
    }

    /**
     * @param  array<string, string>  $plan
     */
    private function persistBatch(Branch $branch, ?int $userId, array $plan, CoretaxExportTemplate $template, TaxInvoice|WithholdingTaxSlip $anchor): void
    {
        $isCompleted = $plan['status'] === CoretaxExportBatch::STATUS_COMPLETED;
        $month = (int) $anchor->tax_period_month;
        $year = (int) $anchor->tax_period_year;
        $totals = $isCompleted ? $this->totalsFor($anchor) : ['dpp' => '0.00', 'tax' => '0.00'];

        $batch = CoretaxExportBatch::query()->where('batch_number', 'like', 'CTX-%-' . $plan['suffix'])->first() ?? new CoretaxExportBatch;
        $batch->fill([
            'branch_id' => $branch->id,
            'company_id' => $branch->company_id,
            'batch_number' => sprintf('CTX-%04d%02d-%s', $year, $month, $plan['suffix']),
            'export_type' => $plan['type'],
            'coretax_export_template_id' => $template->id,
            'schema_version' => $template->schema_version,
            'tax_period_month' => $month,
            'tax_period_year' => $year,
            'is_simulation' => false,
            'record_count' => $isCompleted ? 1 : 0,
            'total_dpp_idr' => $totals['dpp'],
            'total_tax_idr' => $totals['tax'],
            'status' => $plan['status'],
            'storage_disk' => ExportStorage::privateDiskName(),
            'error_message' => $plan['status'] === CoretaxExportBatch::STATUS_FAILED ? self::U6_ERROR : null,
            'requested_by' => $userId,
            'storage_path' => null,
            'checksum_sha256' => null,
            'completed_at' => null,
        ]);

        if ($isCompleted) {
            $this->completeBatch($batch, $template, $anchor, $branch);
        }

        $batch->save();

        if ($isCompleted) {
            $anchor::query()->whereKey($anchor->getKey())->update(['coretax_export_batch_id' => $batch->id]);
        }
    }

    /**
     * Render berkas ekspor nyata dengan exporter produksi lalu catat lokasi dan checksum-nya.
     */
    private function completeBatch(CoretaxExportBatch $batch, CoretaxExportTemplate $template, TaxInvoice|WithholdingTaxSlip $anchor, Branch $branch): void
    {
        if ($anchor instanceof WithholdingTaxSlip) {
            $anchor->loadMissing('taxRule');
        }

        $rows = app(CoretaxBatchDatasetResolver::class)->exportRows($batch, $template, collect([$anchor]));
        $content = app(CoretaxXmlExporter::class)->render($template, $rows, [
            'schema_version' => $template->schema_version,
            'tax_period_month' => $batch->tax_period_month,
            'tax_period_year' => $batch->tax_period_year,
            'branch_npwp' => $branch->npwp_16,
            'branch_nitku' => $branch->nitku_22,
            'is_simulation' => false,
        ]);

        $path = sprintf('coretax-exports/%04d/%02d/%s.xml', $batch->tax_period_year, $batch->tax_period_month, $batch->batch_number);
        Storage::disk($batch->storage_disk)->put($path, $content);

        $batch->storage_path = $path;
        $batch->checksum_sha256 = hash('sha256', $content);
        $batch->completed_at = Carbon::create((int) $batch->tax_period_year, (int) $batch->tax_period_month, 1)
            ->endOfMonth()
            ->addDays(3)
            ->setTime(9, 15)
            ->min(now());
    }

    /**
     * @return array{dpp: string, tax: string}
     */
    private function totalsFor(TaxInvoice|WithholdingTaxSlip $record): array
    {
        if ($record instanceof TaxInvoice) {
            return [
                'dpp' => (string) $record->dpp_idr,
                'tax' => bcadd((string) $record->ppn_idr, (string) $record->ppnbm_idr, 2),
            ];
        }

        return [
            'dpp' => bcmul((string) $record->dpp_amount, (string) $record->tax_exchange_rate, 2),
            'tax' => (string) $record->withholding_amount_idr,
        ];
    }
}

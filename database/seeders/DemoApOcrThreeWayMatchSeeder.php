<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierBillOcrJob;
use App\Models\ThreeWayMatchPolicy;
use App\Models\User;
use App\Support\Demo\DemoCalendar;
use App\Support\ExportStorage;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Data demo AP OCR dan 3-way match (T8A-PR5a, #1659).
 *
 * - Kebijakan 3-way match di-upsert dalam keadaan nonaktif agar alur E2E/demo lain yang
 *   membuat tagihan ad-hoc tidak berubah; admin dapat mengaktifkannya dari UI.
 * - Pekerjaan OCR berstatus `completed` dengan data pemasok Indonesia realistis. Satu job
 *   belum diterapkan agar dapat diuji "Create Draft Bill", satu job tanpa pemasok cocok
 *   untuk menguji pemilihan pemasok manual, dan satu job sudah diterapkan ke draft bill.
 * - Draft bill demo terhubung ke PO/GR terkonfirmasi, tetap berstatus `draft` dengan
 *   `amount_due = 0` dan tanpa jurnal sehingga invarian GL 21100 = subledger terjaga.
 */
class DemoApOcrThreeWayMatchSeeder extends Seeder
{
    private const DRIVER = SupplierBillOcrJob::DRIVER_DETERMINISTIC_PDF_TEXT;

    private const DRAFT_BILL_SEQUENCE = '700001';

    public function run(): void
    {
        $company = Company::query()->orderByDesc('is_default')->orderBy('id')->first();
        $branch = Branch::query()
            ->where('name', DemoMasterData::BRANCH_HEAD_OFFICE)
            ->orderBy('id')
            ->first()
            ?? Branch::query()->orderBy('id')->first();
        $fiscalYear = DemoCalendar::currentFiscalYear()
            ?? FiscalYear::query()->where('status', 'open')->orderBy('id')->first();
        $adminId = User::query()->where('email', config('app.admin'))->value('id')
            ?? User::query()->orderBy('id')->value('id');
        $coaVersionId = DemoCalendar::currentCoaVersionId();

        if ($company === null || $branch === null || $fiscalYear === null || $adminId === null) {
            return;
        }

        DB::transaction(function () use ($company, $branch, $fiscalYear, $adminId, $coaVersionId): void {
            $this->seedPolicy((int) $company->id);

            $context = $this->selectDraftBillContext((int) $company->id, (int) $branch->id, $coaVersionId);

            if ($context === null) {
                return;
            }

            $draftBill = $this->seedDraftBill(
                $context,
                $branch,
                $fiscalYear,
                (int) $adminId,
            );

            $this->seedOcrJobs($company, $branch, $draftBill, (int) $adminId, $context);
        });
    }

    private function seedPolicy(int $companyId): void
    {
        ThreeWayMatchPolicy::query()->updateOrCreate(
            ['company_id' => $companyId],
            [
                'qty_tolerance_percent' => '0.5000',
                'price_tolerance_percent' => '1.0000',
                'amount_tolerance_base' => '10000.0000',
                'action_on_variance' => ThreeWayMatchPolicy::ACTION_HOLD_FOR_APPROVAL,
                'require_gr_for_stockable_items' => true,
                'is_active' => false,
            ],
        );
    }

    /**
     * @return array{
     *     po: PurchaseOrder,
     *     gr: GoodsReceipt,
     *     gr_item: GoodsReceiptItem,
     *     po_item: PurchaseOrderItem,
     *     supplier: Supplier,
     *     account_id: int,
     *     product_name: string
     * }|null
     */
    private function selectDraftBillContext(int $companyId, int $branchId, ?int $coaVersionId): ?array
    {
        $goodsReceipts = GoodsReceipt::query()
            ->where('status', 'confirmed')
            ->whereHas('items')
            ->whereHas('purchaseOrder', fn ($query) => $query
                ->where('company_id', $companyId)
                ->whereIn('status', ['confirmed', 'partially_received', 'fully_received']))
            ->whereHas('warehouse', fn ($query) => $query->where('branch_id', $branchId))
            ->with(['items', 'purchaseOrder.items'])
            ->orderBy('id')
            ->get();

        foreach ($goodsReceipts as $goodsReceipt) {
            $purchaseOrder = $goodsReceipt->purchaseOrder;
            $grItem = $goodsReceipt->items->first();

            if ($purchaseOrder === null || $grItem === null || $grItem->purchase_order_item_id === null) {
                continue;
            }

            $poItem = $purchaseOrder->items->firstWhere('id', $grItem->purchase_order_item_id);

            if ($poItem === null) {
                continue;
            }

            $supplier = Supplier::query()
                ->whereKey($purchaseOrder->supplier_id)
                ->where('company_id', $companyId)
                ->first();

            if ($supplier === null) {
                continue;
            }

            $accountId = $this->resolveAccountId($coaVersionId);

            if ($accountId === null) {
                continue;
            }

            $productName = Product::query()->whereKey($grItem->product_id)->value('name');

            return [
                'po' => $purchaseOrder,
                'gr' => $goodsReceipt,
                'gr_item' => $grItem,
                'po_item' => $poItem,
                'supplier' => $supplier,
                'account_id' => $accountId,
                'product_name' => is_string($productName) && $productName !== ''
                    ? $productName
                    : 'Barang dari pemasok',
            ];
        }

        return null;
    }

    private function resolveAccountId(?int $coaVersionId): ?int
    {
        if ($coaVersionId === null) {
            return null;
        }

        $inventoryId = Account::query()
            ->where('coa_version_id', $coaVersionId)
            ->where('is_active', true)
            ->where('code', '11300')
            ->value('id');

        if ($inventoryId !== null) {
            return (int) $inventoryId;
        }

        $expenseId = Account::query()
            ->where('coa_version_id', $coaVersionId)
            ->where('is_active', true)
            ->whereDoesntHave('children')
            ->where('type', 'expense')
            ->orderBy('id')
            ->value('id');

        return $expenseId === null ? null : (int) $expenseId;
    }

    /**
     * @param  array{
     *     po: PurchaseOrder,
     *     gr: GoodsReceipt,
     *     gr_item: GoodsReceiptItem,
     *     po_item: PurchaseOrderItem,
     *     supplier: Supplier,
     *     account_id: int,
     *     product_name: string
     * }  $context
     */
    private function seedDraftBill(
        array $context,
        Branch $branch,
        FiscalYear $fiscalYear,
        int $adminId,
    ): SupplierBill {
        $today = now()->startOfDay();
        $quantity = (string) $context['gr_item']->quantity_accepted;
        $unitPrice = (string) $context['po_item']->unit_price;
        $lineTotal = bcmul($quantity, $unitPrice, 2);
        $year = $today->format('Y');

        $bill = SupplierBill::query()->updateOrCreate(
            ['bill_number' => "BILL-{$year}-" . self::DRAFT_BILL_SEQUENCE],
            [
                'supplier_id' => $context['supplier']->id,
                'branch_id' => $branch->id,
                'fiscal_year_id' => $fiscalYear->id,
                'purchase_order_id' => $context['po']->id,
                'goods_receipt_id' => $context['gr']->id,
                'supplier_invoice_number' => "INV/PSM/{$year}/0398",
                'supplier_invoice_date' => $today->toDateString(),
                'bill_date' => $today->toDateString(),
                'due_date' => $today->copy()->addDays(30)->toDateString(),
                'payment_terms' => 'Net 30',
                'currency' => 'IDR',
                'exchange_rate' => '1.000000',
                'subtotal' => $lineTotal,
                'tax_amount' => '0.00',
                'discount_amount' => '0.00',
                'grand_total' => $lineTotal,
                'base_subtotal' => $lineTotal,
                'base_tax_amount' => '0.00',
                'base_grand_total' => $lineTotal,
                'amount_paid' => '0.00',
                'amount_due' => '0.00',
                'status' => 'draft',
                'journal_entry_id' => null,
                'notes' => 'Tagihan pemasok hasil ekstraksi OCR untuk ditinjau sebelum konfirmasi.',
                'created_by' => $adminId,
                'confirmed_by' => null,
                'confirmed_at' => null,
            ],
        );

        $bill->items()->delete();
        $bill->items()->create([
            'purchase_order_item_id' => $context['po_item']->id,
            'goods_receipt_item_id' => $context['gr_item']->id,
            'product_id' => $context['gr_item']->product_id,
            'account_id' => $context['account_id'],
            'description' => Str::limit($context['product_name'], 255, ''),
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'discount_percent' => '0.00',
            'tax_percent' => '0.00',
            'line_total' => $lineTotal,
            'match_status' => 'matched',
            'notes' => 'Baris tagihan sesuai pesanan pembelian dan penerimaan barang',
        ]);

        return $bill;
    }

    /**
     * @param  array{
     *     po: PurchaseOrder,
     *     gr: GoodsReceipt,
     *     gr_item: GoodsReceiptItem,
     *     po_item: PurchaseOrderItem,
     *     supplier: Supplier,
     *     account_id: int,
     *     product_name: string
     * }  $context
     */
    private function seedOcrJobs(
        Company $company,
        Branch $branch,
        SupplierBill $draftBill,
        int $adminId,
        array $context,
    ): void {
        $today = now()->startOfDay();
        $year = $today->format('Y');
        $disk = ExportStorage::privateDiskName();
        $storage = Storage::disk($disk);
        $supplier = $context['supplier'];

        $jobs = [
            [
                'path' => "ap-ocr/documents/demo-ocr-{$year}-0001.pdf",
                'original_name' => "INV-PSM-{$year}-0412.pdf",
                'payload' => [
                    'vendor_name' => $supplier->name,
                    'npwp_hint' => $supplier->npwp_16,
                    'supplier_invoice_number' => "INV/PSM/{$year}/0412",
                    'invoice_date' => $today->toDateString(),
                    'due_date' => $today->copy()->addDays(30)->toDateString(),
                    'currency' => 'IDR',
                    'subtotal' => '18500000.0000',
                    'tax_amount' => '2035000.0000',
                    'total' => '20535000.0000',
                    'matched_purchase_order_id' => $context['po']->id,
                    'po_number' => $context['po']->po_number,
                    'line_items' => [
                        [
                            'description' => 'Kertas HVS A4 80gsm',
                            'quantity' => '25.0000',
                            'unit_price' => '620000.0000',
                            'amount' => '15500000.0000',
                        ],
                        [
                            'description' => 'Tinta Printer Hitam',
                            'quantity' => '10.0000',
                            'unit_price' => '300000.0000',
                            'amount' => '3000000.0000',
                        ],
                    ],
                ],
                'matched_supplier_id' => $supplier->id,
                'applied_supplier_bill_id' => null,
                'confidence_score' => '0.9000',
                'processed_at' => now()->subDays(1),
            ],
            [
                'path' => "ap-ocr/documents/demo-ocr-{$year}-0002.pdf",
                'original_name' => "INV-SAN-{$year}-0287.pdf",
                'payload' => [
                    'vendor_name' => 'PT Sinar Abadi Nusantara',
                    'npwp_hint' => '09.876.543.2-100.000',
                    'supplier_invoice_number' => "INV/SAN/{$year}/0287",
                    'invoice_date' => $today->toDateString(),
                    'due_date' => $today->copy()->addDays(30)->toDateString(),
                    'currency' => 'IDR',
                    'subtotal' => '7400000.0000',
                    'tax_amount' => '814000.0000',
                    'total' => '8214000.0000',
                    'line_items' => [
                        [
                            'description' => 'Jasa Pemeliharaan Perangkat Kantor',
                            'quantity' => '2.0000',
                            'unit_price' => '3700000.0000',
                            'amount' => '7400000.0000',
                        ],
                    ],
                ],
                'matched_supplier_id' => null,
                'applied_supplier_bill_id' => null,
                'confidence_score' => '0.8000',
                'processed_at' => now()->subDays(2),
            ],
            [
                'path' => "ap-ocr/documents/demo-ocr-{$year}-0003.pdf",
                'original_name' => "INV-PSM-{$year}-0398.pdf",
                'payload' => [
                    'vendor_name' => $supplier->name,
                    'npwp_hint' => $supplier->npwp_16,
                    'supplier_invoice_number' => (string) $draftBill->supplier_invoice_number,
                    'invoice_date' => $draftBill->bill_date->toDateString(),
                    'due_date' => $draftBill->due_date->toDateString(),
                    'currency' => 'IDR',
                    'subtotal' => (string) $draftBill->subtotal,
                    'tax_amount' => (string) $draftBill->tax_amount,
                    'total' => (string) $draftBill->grand_total,
                    'matched_purchase_order_id' => $context['po']->id,
                    'po_number' => $context['po']->po_number,
                    'line_items' => [
                        [
                            'description' => $context['product_name'],
                            'quantity' => (string) $context['gr_item']->quantity_accepted,
                            'unit_price' => (string) $context['po_item']->unit_price,
                            'amount' => (string) $draftBill->subtotal,
                        ],
                    ],
                ],
                'matched_supplier_id' => $supplier->id,
                'applied_supplier_bill_id' => $draftBill->id,
                'confidence_score' => '0.9000',
                'processed_at' => now()->subDays(3),
            ],
        ];

        foreach ($jobs as $definition) {
            $pdf = $this->pdfBytes(
                (string) $definition['payload']['supplier_invoice_number'],
                (string) $definition['payload']['vendor_name'],
                (string) $definition['payload']['total'],
            );
            $storage->put($definition['path'], $pdf);

            SupplierBillOcrJob::query()->updateOrCreate(
                [
                    'company_id' => $company->id,
                    'source_path' => $definition['path'],
                ],
                [
                    'branch_id' => $branch->id,
                    'driver' => self::DRIVER,
                    'source_disk' => $disk,
                    'source_original_name' => $definition['original_name'],
                    'source_mime_type' => 'application/pdf',
                    'source_sha256' => hash('sha256', $pdf),
                    'status' => 'completed',
                    'extracted_payload_json' => $definition['payload'],
                    'matched_supplier_id' => $definition['matched_supplier_id'],
                    'applied_supplier_bill_id' => $definition['applied_supplier_bill_id'],
                    'confidence_score' => $definition['confidence_score'],
                    'error_code' => null,
                    'error_message' => null,
                    'created_by' => $adminId,
                    'processed_at' => $definition['processed_at'],
                ],
            );
        }
    }

    private function pdfBytes(string $invoiceNumber, string $vendorName, string $total): string
    {
        $text = "Vendor: {$vendorName}\nInvoice: {$invoiceNumber}\nTotal: Rp {$total}";
        $contentStream = '';

        foreach (preg_split('/\R/', trim($text)) ?: [] as $line) {
            $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line);
            $contentStream .= "({$escaped}) Tj\nT*\n";
        }

        return "%PDF-1.7\n"
            . "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
            . "2 0 obj\n<< /Type /Pages /Kids [] /Count 1 >>\nendobj\n"
            . "3 0 obj\n<< /Type /Page /Parent 2 0 R >>\nendobj\n"
            . '13 0 obj' . "\n<< /Length " . strlen($contentStream) . " >>\nstream\n"
            . $contentStream
            . "\nendstream\nendobj\n%%EOF\n";
    }
}

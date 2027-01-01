<?php

namespace Database\Seeders;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\DocumentSequences\EnsureDefaultDocumentSequenceAction;
use App\Actions\DocumentSequences\SyncYearlyDocumentCounterAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\CustomerInvoice;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\DocumentSequence;
use App\Models\FiscalYear;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\SalesOrder;
use App\Models\SalesOrderBillingMilestone;
use App\Models\SalesOrderItem;
use App\Models\SalesQuotation;
use App\Models\SalesQuotationItem;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\StockReservation;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Demo\DemoCalendar;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Support\ActivityLogStatus;

/**
 * Data demo Sales Order-to-Cash (#1160): daftar harga, penawaran, pesanan, milestone penagihan,
 * surat jalan, retur penjualan, dan reservasi stok di SEMUA tahap siklus hidup.
 *
 * - Idempoten: kunci alami = nomor dokumen (`SQ-/SO-/DO-/SR-{tahun}-{urut}`), baris detail dikunci pada
 *   induk + urutan/baris sumber, daftar harga dikunci pada produk + kategori + tier + tanggal efektif.
 *   Tanggal dokumen relatif terhadap hari ini; kunci TIDAK memuat tanggal relatif sehingga seed ulang
 *   tidak menggandakan baris.
 * - TIDAK membuat `stock_movements` maupun `journal_entries`: HPP, jurnal pengiriman, dan nota kredit
 *   retur dibentuk oleh aksi aplikasi saat dokumen diproses sungguhan. Dengan begitu rekonsiliasi
 *   stok dan GL demo (laporan neraca saldo, ringkasan keuangan) tidak bergeser.
 * - Counter nomor dokumen diselaraskan agar nomor berikutnya yang diterbitkan aplikasi tidak bentrok.
 * - Tanpa brand/tenant: perusahaan, cabang, dan pelanggan diambil dari data master yang sudah ada.
 */
class SalesO2cDemoSeeder extends Seeder
{
    private const PPN_PERCENT = '11';

    private const SEQUENCE_FORMAT = '{PREFIX}-{YYYY}-{SEQ}';

    private const SEQUENCE_PADDING = 6;

    private const MEJA = 'FG-FURN-001';

    private const KURSI = 'FG-FURN-002';

    private const MOUSE = 'EL-PER-001';

    private const KABEL = 'EL-PER-002';

    private const LAYANAN = 'SW-CLD-001';

    private const SERVICE_TYPE = 'service';

    /**
     * Faktor harga daftar per kategori pelanggan terhadap harga jual katalog.
     *
     * @var array<string, string>
     */
    private const CATEGORY_FACTORS = [
        'Eceran' => '1.00',
        'Grosir' => '0.95',
        'Pemerintah' => '0.97',
        'Korporasi' => '0.93',
        'Reseller' => '0.90',
        'VIP' => '0.92',
    ];

    /** Kategori yang mendapat tier harga tambahan untuk pembelian partai besar (min_qty 10). */
    private const BULK_CATEGORIES = ['Grosir', 'Reseller', 'Korporasi'];

    private const BULK_FACTOR = '0.97';

    /**
     * @var array<int, array{status: string, customer: int, days: int, valid: int, terms: string, notes: string, lines: list<array{string, int, string}>}>
     */
    private const QUOTATIONS = [
        1 => ['status' => 'draft', 'customer' => 0, 'days' => 2, 'valid' => 30, 'terms' => 'Net 30', 'notes' => 'Penawaran perabot ruang rapat kantor cabang, masih disusun tim penjualan.', 'lines' => [[self::MEJA, 4, '0'], [self::KURSI, 8, '0']]],
        2 => ['status' => 'pending_approval', 'customer' => 1, 'days' => 5, 'valid' => 30, 'terms' => 'Net 14', 'notes' => 'Menunggu persetujuan diskon volume dari manajer penjualan.', 'lines' => [[self::KURSI, 20, '5'], [self::MOUSE, 20, '0']]],
        3 => ['status' => 'approved', 'customer' => 2, 'days' => 8, 'valid' => 30, 'terms' => 'Net 30', 'notes' => 'Disetujui manajer penjualan, siap dikirim ke pelanggan.', 'lines' => [[self::MEJA, 2, '0'], [self::KABEL, 10, '0']]],
        4 => ['status' => 'sent', 'customer' => 3, 'days' => 12, 'valid' => 30, 'terms' => 'Net 30', 'notes' => 'Penawaran sudah dikirim lewat email, menunggu tanggapan pelanggan.', 'lines' => [[self::KURSI, 12, '3'], [self::MOUSE, 12, '0'], [self::KABEL, 12, '0']]],
        5 => ['status' => 'accepted', 'customer' => 0, 'days' => 20, 'valid' => 30, 'terms' => 'Net 30', 'notes' => 'Pelanggan menyetujui penawaran, menunggu pesanan resmi.', 'lines' => [[self::MEJA, 6, '2.5']]],
        6 => ['status' => 'rejected', 'customer' => 1, 'days' => 35, 'valid' => 30, 'terms' => 'Net 30', 'notes' => 'Ditolak pelanggan: harga di atas anggaran pengadaan.', 'lines' => [[self::MEJA, 10, '0']]],
        7 => ['status' => 'expired', 'customer' => 2, 'days' => 75, 'valid' => 30, 'terms' => 'Net 14', 'notes' => 'Masa berlaku penawaran habis tanpa tanggapan pelanggan.', 'lines' => [[self::KURSI, 5, '0'], [self::LAYANAN, 3, '0']]],
        8 => ['status' => 'converted', 'customer' => 3, 'days' => 45, 'valid' => 30, 'terms' => 'Net 30', 'notes' => 'Sudah dikonversi menjadi pesanan penjualan.', 'lines' => [[self::MEJA, 3, '0'], [self::KURSI, 6, '0']]],
        9 => ['status' => 'cancelled', 'customer' => 0, 'days' => 25, 'valid' => 30, 'terms' => 'Net 30', 'notes' => 'Dibatalkan atas permintaan pelanggan karena proyek ditunda.', 'lines' => [[self::MOUSE, 15, '0']]],
    ];

    /**
     * `reservation` = status reservasi untuk seluruh baris barang; `milestones` = [nama, persen, status, syarat].
     *
     * @var array<int, array{status: string, customer: int, days: int, lead: int, mode: string, terms: string, notes: string, quotation: int|null, lines: list<array{string, int, string}>, reservation: string|null, billed: string, milestones: list<array{string, int, string, string}>}>
     */
    private const ORDERS = [
        1 => ['status' => 'draft', 'customer' => 0, 'days' => 2, 'lead' => 14, 'mode' => 'standard', 'terms' => 'Net 30', 'notes' => 'Draf pesanan pengadaan kursi untuk ruang pelatihan.', 'quotation' => null, 'lines' => [[self::KURSI, 10, '0']], 'reservation' => null, 'billed' => '0', 'milestones' => []],
        2 => ['status' => 'pending_approval', 'customer' => 1, 'days' => 4, 'lead' => 21, 'mode' => 'standard', 'terms' => 'Net 30', 'notes' => 'Menunggu persetujuan batas kredit pelanggan.', 'quotation' => null, 'lines' => [[self::MEJA, 5, '3'], [self::MOUSE, 10, '0']], 'reservation' => null, 'billed' => '0', 'milestones' => []],
        3 => ['status' => 'confirmed', 'customer' => 3, 'days' => 40, 'lead' => 50, 'mode' => 'standard', 'terms' => 'Net 30', 'notes' => 'Pesanan hasil konversi penawaran, pengiriman menunggu jadwal armada.', 'quotation' => 8, 'lines' => [], 'reservation' => 'active', 'billed' => '0', 'milestones' => []],
        4 => ['status' => 'partially_delivered', 'customer' => 0, 'days' => 30, 'lead' => 45, 'mode' => 'standard', 'terms' => 'Net 30', 'notes' => 'Pengiriman bertahap: tahap pertama sudah dalam perjalanan.', 'quotation' => null, 'lines' => [[self::KURSI, 8, '0'], [self::KABEL, 20, '0']], 'reservation' => 'partially_fulfilled', 'billed' => '0', 'milestones' => []],
        5 => ['status' => 'delivered', 'customer' => 1, 'days' => 25, 'lead' => 20, 'mode' => 'standard', 'terms' => 'Net 30', 'notes' => 'Seluruh barang sudah diterima pelanggan, menunggu penagihan.', 'quotation' => null, 'lines' => [[self::MEJA, 2, '0'], [self::MOUSE, 6, '0']], 'reservation' => 'fulfilled', 'billed' => '0', 'milestones' => []],
        6 => ['status' => 'partially_billed', 'customer' => 2, 'days' => 60, 'lead' => 20, 'mode' => 'milestone', 'terms' => 'Termin 3 tahap', 'notes' => 'Pengadaan perabot dengan penagihan termin.', 'quotation' => null, 'lines' => [[self::MEJA, 4, '0'], [self::KURSI, 6, '0']], 'reservation' => 'fulfilled', 'billed' => '0.30', 'milestones' => [['Uang Muka 30%', 30, 'invoiced', 'Saat pesanan dikonfirmasi'], ['Termin Kedua 40%', 40, 'pending', 'Setelah barang diterima'], ['Pelunasan 30%', 30, 'pending', 'Setelah serah terima dan uji fungsi']]],
        7 => ['status' => 'completed', 'customer' => 3, 'days' => 90, 'lead' => 14, 'mode' => 'milestone', 'terms' => 'Termin 2 tahap', 'notes' => 'Pesanan selesai: barang terkirim dan seluruh termin sudah ditagihkan.', 'quotation' => null, 'lines' => [[self::MOUSE, 10, '0'], [self::LAYANAN, 2, '0']], 'reservation' => 'fulfilled', 'billed' => '1', 'milestones' => [['Uang Muka 50%', 50, 'invoiced', 'Saat pesanan dikonfirmasi'], ['Pelunasan 50%', 50, 'invoiced', 'Setelah barang diterima']]],
        8 => ['status' => 'cancelled', 'customer' => 0, 'days' => 50, 'lead' => 14, 'mode' => 'milestone', 'terms' => 'Termin 2 tahap', 'notes' => 'Dibatalkan pelanggan setelah pengiriman pertama ditolak.', 'quotation' => null, 'lines' => [[self::MEJA, 2, '0'], [self::KURSI, 4, '0']], 'reservation' => 'released', 'billed' => '0', 'milestones' => [['Uang Muka 50%', 50, 'cancelled', 'Saat pesanan dikonfirmasi'], ['Pelunasan 50%', 50, 'cancelled', 'Setelah barang diterima']]],
        9 => ['status' => 'confirmed', 'customer' => 1, 'days' => 15, 'lead' => 7, 'mode' => 'standard', 'terms' => 'Net 14', 'notes' => 'Jadwal kirim terlewat, reservasi stok sudah kedaluwarsa dan perlu dijadwalkan ulang.', 'quotation' => null, 'lines' => [[self::KABEL, 30, '0']], 'reservation' => 'expired', 'billed' => '0', 'milestones' => []],
    ];

    /**
     * `mode` = full (seluruh qty pesanan) atau half (separuh, pengiriman bertahap).
     *
     * @var array<int, array{order: int, status: string, days: int, mode: string, driver: string, vehicle: string, tracking: string}>
     */
    private const DELIVERIES = [
        1 => ['order' => 3, 'status' => 'draft', 'days' => 1, 'mode' => 'full', 'driver' => 'Slamet Riyadi', 'vehicle' => 'B 9123 KXT', 'tracking' => ''],
        2 => ['order' => 4, 'status' => 'dispatched', 'days' => 20, 'mode' => 'half', 'driver' => 'Joko Susilo', 'vehicle' => 'B 8745 FRA', 'tracking' => 'RSI-2026-00231'],
        3 => ['order' => 5, 'status' => 'delivered', 'days' => 18, 'mode' => 'full', 'driver' => 'Eko Prasetyo', 'vehicle' => 'D 1456 ABN', 'tracking' => 'RSI-2026-00198'],
        4 => ['order' => 6, 'status' => 'delivered', 'days' => 52, 'mode' => 'full', 'driver' => 'Wahyu Hidayat', 'vehicle' => 'B 7312 UTD', 'tracking' => 'RSI-2026-00104'],
        5 => ['order' => 7, 'status' => 'delivered', 'days' => 80, 'mode' => 'full', 'driver' => 'Agus Setiawan', 'vehicle' => 'L 5521 CK', 'tracking' => 'RSI-2026-00061'],
        6 => ['order' => 8, 'status' => 'cancelled', 'days' => 45, 'mode' => 'full', 'driver' => 'Bambang Hartono', 'vehicle' => 'B 6604 SYK', 'tracking' => ''],
    ];

    /**
     * @var array<int, array{delivery: int, status: string, days: int, reason: string}>
     */
    private const RETURNS = [
        1 => ['delivery' => 3, 'status' => 'draft', 'days' => 10, 'reason' => 'Barang diterima dalam kondisi cacat produksi'],
        2 => ['delivery' => 5, 'status' => 'confirmed', 'days' => 70, 'reason' => 'Spesifikasi barang tidak sesuai pesanan'],
        3 => ['delivery' => 4, 'status' => 'cancelled', 'days' => 40, 'reason' => 'Pelanggan membatalkan retur setelah barang diperbaiki'],
    ];

    private ?int $adminId = null;

    private ?int $companyId = null;

    private ?int $mainWarehouseId = null;

    private ?int $returnWarehouseId = null;

    private ?int $revenueAccountId = null;

    /** @var array<int, int|null> */
    private array $branchCompanies = [];

    /** @var list<Customer> */
    private array $customers = [];

    /** @var array<string, Product> */
    private array $products = [];

    /** @var array<string, list<array{string, string}>> */
    private array $priceMap = [];

    /** @var array<int, SalesQuotation> */
    private array $quotations = [];

    /** @var array<int, SalesOrder> */
    private array $orders = [];

    /** @var array<int, DeliveryOrder> */
    private array $deliveries = [];

    public function run(): void
    {
        if (! $this->loadMasters()) {
            return;
        }

        $logStatus = app(ActivityLogStatus::class);
        $logStatus->disable();

        try {
            $this->seedPriceLists();
            $this->seedQuotations();
            $this->seedOrders();
            $this->seedDeliveries();
            $this->seedReturns();
            $this->seedReservations();
            $this->syncDocumentCounters();
        } finally {
            $logStatus->enable();
        }
    }

    private function loadMasters(): bool
    {
        $this->adminId = User::query()->where('email', config('app.admin'))->value('id') ?? User::query()->value('id');
        $this->mainWarehouseId = Warehouse::query()->where('code', DemoMasterData::WAREHOUSE_MAIN_CODE)->value('id');
        $this->returnWarehouseId = Warehouse::query()->where('code', DemoMasterData::WAREHOUSE_RETURN_CODE)->value('id');
        $this->branchCompanies = Branch::query()->pluck('company_id', 'id')->all();
        $firstCompany = reset($this->branchCompanies);
        $this->companyId = is_numeric($firstCompany) ? (int) $firstCompany : null;
        $this->revenueAccountId = Account::query()
            ->where('coa_version_id', DemoCalendar::currentCoaVersionId())
            ->where('code', '41000')
            ->value('id');
        $this->customers = Customer::query()->where('status', 'active')->orderBy('id')->get()->values()->all();
        $codes = [self::MEJA, self::KURSI, self::MOUSE, self::KABEL, self::LAYANAN];
        $this->products = Product::query()->whereIn('code', $codes)->get()->keyBy('code')->all();

        return $this->adminId !== null
            && $this->mainWarehouseId !== null
            && $this->returnWarehouseId !== null
            && $this->revenueAccountId !== null
            && $this->customers !== []
            && count($this->products) === count($codes)
            && DemoCalendar::currentFiscalYear() !== null;
    }

    private function seedPriceLists(): void
    {
        $categories = CustomerCategory::query()->whereIn('name', array_keys(self::CATEGORY_FACTORS))->pluck('id', 'name');
        $products = Product::query()
            ->where('status', 'active')
            ->where('selling_price', '>', 0)
            ->whereIn('type', ['finished_good', self::SERVICE_TYPE])
            ->orderBy('id')
            ->get();
        $effectiveFrom = now()->startOfYear();

        foreach ($categories as $name => $categoryId) {
            foreach ($products as $product) {
                $this->upsertPrice($product, (int) $categoryId, $effectiveFrom, '1', self::CATEGORY_FACTORS[$name]);

                if (in_array($name, self::BULK_CATEGORIES, true)) {
                    $this->upsertPrice($product, (int) $categoryId, $effectiveFrom, '10', bcmul(self::CATEGORY_FACTORS[$name], self::BULK_FACTOR, 4));
                }
            }
        }

        $this->seedExpiredPriceList($products, (int) ($categories['Eceran'] ?? 0));
        $this->loadPriceMap();
    }

    private function upsertPrice(Product $product, int $categoryId, Carbon $from, string $minQty, string $factor): void
    {
        ProductPrice::query()->updateOrCreate(
            [
                'product_id' => $product->id,
                'customer_category_id' => $categoryId,
                'branch_id' => null,
                'min_qty' => $minQty,
                'effective_from' => $from->toDateString(),
            ],
            [
                'company_id' => $this->companyId,
                'price' => $this->roundedPrice((string) $product->selling_price, $factor),
                'currency' => 'IDR',
                'is_tax_inclusive' => false,
                'priority' => 0,
                'is_active' => true,
                'effective_until' => null,
            ],
        );
    }

    /**
     * Daftar harga tahun lalu: sudah berakhir dan dinonaktifkan, sebagai riwayat perubahan harga.
     *
     * @param  iterable<Product>  $products
     */
    private function seedExpiredPriceList(iterable $products, int $categoryId): void
    {
        if ($categoryId === 0) {
            return;
        }

        $from = now()->subYear()->startOfYear();

        foreach ($products as $product) {
            ProductPrice::query()->updateOrCreate(
                [
                    'product_id' => $product->id,
                    'customer_category_id' => $categoryId,
                    'branch_id' => null,
                    'min_qty' => '1',
                    'effective_from' => $from->toDateString(),
                ],
                [
                    'company_id' => $this->companyId,
                    'price' => $this->roundedPrice((string) $product->selling_price, '0.9500'),
                    'currency' => 'IDR',
                    'is_tax_inclusive' => false,
                    'priority' => 0,
                    'is_active' => false,
                    'effective_until' => $from->copy()->endOfYear()->toDateString(),
                ],
            );
        }
    }

    private function roundedPrice(string $base, string $factor): string
    {
        $scaled = bcmul($base, $factor, 4);
        $steps = bcdiv(bcadd($scaled, '250.0000', 4), '500', 0);

        return bcmul($steps, '500', 2);
    }

    private function loadPriceMap(): void
    {
        $this->priceMap = [];
        $today = now()->toDateString();
        $rows = ProductPrice::query()
            ->where('is_active', true)
            ->whereNull('branch_id')
            ->whereDate('effective_from', '<=', $today)
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $today))
            ->orderByDesc('min_qty')
            ->get();

        foreach ($rows as $row) {
            $this->priceMap[$row->product_id . '|' . $row->customer_category_id][] = [(string) $row->min_qty, (string) $row->price];
        }
    }

    /**
     * @return array{string, string} harga satuan + sumber harga
     */
    private function resolvePrice(Product $product, int $categoryId, string $quantity): array
    {
        foreach ($this->priceMap[$product->id . '|' . $categoryId] ?? [] as [$minQty, $price]) {
            if (bccomp($quantity, $minQty, 2) >= 0) {
                return [$price, SalesOrderItem::PRICE_SOURCE_PRICE_LIST];
            }
        }

        return [(string) $product->selling_price, SalesOrderItem::PRICE_SOURCE_CATALOG_DEFAULT];
    }

    private function customer(int $index): Customer
    {
        return $this->customers[$index % count($this->customers)];
    }

    private function daysAgo(int $days): Carbon
    {
        return now()->startOfDay()->subDays($days);
    }

    private function number(string $prefix, int $sequence): string
    {
        return sprintf('%s-%d-%06d', $prefix, now()->year, $sequence);
    }

    /**
     * @param  list<array{string, int, string}>  $specs
     * @return list<array<string, mixed>>
     */
    private function buildLines(array $specs, Customer $customer, ?Carbon $date = null): array
    {
        $revenueAccountId = $date !== null ? $this->revenueAccountIdForDate($date) : $this->revenueAccountId;
        $lines = [];

        foreach ($specs as $index => [$code, $qty, $discountPercent]) {
            $product = $this->products[$code];
            $quantity = number_format($qty, 2, '.', '');
            [$price, $source] = $this->resolvePrice($product, (int) $customer->category_id, $quantity);
            $gross = bcmul($quantity, $price, 2);
            $discount = bcdiv(bcmul($gross, $discountPercent, 4), '100', 2);
            $base = bcsub($gross, $discount, 2);
            $tax = bcdiv(bcmul($base, self::PPN_PERCENT, 4), '100', 2);
            $isService = $product->type === self::SERVICE_TYPE;

            $lines[] = [
                'product_id' => $product->id,
                'item_type' => $isService ? SalesOrderItem::ITEM_TYPE_SERVICE : SalesOrderItem::ITEM_TYPE_STOCKABLE,
                'unit_id' => $product->unit_id,
                'account_id' => $revenueAccountId,
                'description' => $product->name,
                'quantity' => $quantity,
                'unit_price' => $price,
                'price_source' => $source,
                'discount_percent' => $discountPercent,
                'tax_percent' => bcadd(self::PPN_PERCENT, '0', 4),
                'is_tax_inclusive' => false,
                'tax_amount' => $tax,
                'line_total' => bcadd($base, $tax, 2),
                'sort_order' => $index,
                'gross' => $gross,
                'discount' => $discount,
            ];
        }

        return $lines;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, string>
     */
    private function totals(array $lines): array
    {
        $totals = ['subtotal' => '0', 'discount_amount' => '0', 'tax_amount' => '0', 'grand_total' => '0'];

        foreach ($lines as $line) {
            $totals['subtotal'] = bcadd($totals['subtotal'], (string) $line['gross'], 2);
            $totals['discount_amount'] = bcadd($totals['discount_amount'], (string) $line['discount'], 2);
            $totals['tax_amount'] = bcadd($totals['tax_amount'], (string) $line['tax_amount'], 2);
            $totals['grand_total'] = bcadd($totals['grand_total'], (string) $line['line_total'], 2);
        }

        return $totals + [
            'exchange_rate' => '1.000000',
            'base_subtotal' => $totals['subtotal'],
            'base_tax_amount' => $totals['tax_amount'],
            'base_grand_total' => $totals['grand_total'],
        ];
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function itemAttributes(array $line): array
    {
        return array_diff_key($line, ['gross' => true, 'discount' => true, 'sort_order' => true]);
    }

    private function seedQuotations(): void
    {
        foreach (self::QUOTATIONS as $sequence => $spec) {
            $customer = $this->customer($spec['customer']);
            $date = $this->daysAgo($spec['days']);
            $lines = $this->buildLines($spec['lines'], $customer, $date);

            $quotation = SalesQuotation::query()->updateOrCreate(
                ['quotation_number' => $this->number('SQ', $sequence)],
                [
                    'customer_id' => $customer->id,
                    'branch_id' => $customer->branch_id,
                    'company_id' => $this->branchCompanies[$customer->branch_id] ?? $this->companyId,
                    'quotation_date' => $date->toDateString(),
                    'valid_until' => $date->copy()->addDays($spec['valid'])->toDateString(),
                    'currency' => 'IDR',
                    'status' => $spec['status'],
                    'payment_terms' => $spec['terms'],
                    'notes' => $spec['notes'],
                    'created_by' => $this->adminId,
                ] + $this->totals($lines),
            );

            foreach ($lines as $line) {
                SalesQuotationItem::query()->updateOrCreate(
                    ['sales_quotation_id' => $quotation->id, 'sort_order' => $line['sort_order']],
                    $this->itemAttributes($line),
                );
            }

            $this->quotations[$sequence] = $quotation;
        }
    }

    private function seedOrders(): void
    {
        foreach (self::ORDERS as $sequence => $spec) {
            $customer = $this->customer($spec['customer']);
            $quotation = $spec['quotation'] !== null ? $this->quotations[$spec['quotation']] : null;
            $lineSpecs = $quotation !== null ? self::QUOTATIONS[$spec['quotation']]['lines'] : $spec['lines'];
            $date = $this->daysAgo($spec['days']);
            $lines = $this->buildLines($lineSpecs, $customer, $date);
            $confirmed = ! in_array($spec['status'], [SalesOrder::STATUS_DRAFT, SalesOrder::STATUS_PENDING_APPROVAL], true);

            $order = SalesOrder::query()->updateOrCreate(
                ['order_number' => $this->number('SO', $sequence)],
                [
                    'sales_quotation_id' => $quotation?->id,
                    'customer_id' => $customer->id,
                    'branch_id' => $customer->branch_id,
                    'company_id' => $this->branchCompanies[$customer->branch_id] ?? $this->companyId,
                    'default_warehouse_id' => $this->mainWarehouseId,
                    'order_date' => $date->toDateString(),
                    'expected_delivery_date' => $date->copy()->addDays($spec['lead'])->toDateString(),
                    'billing_mode' => $spec['mode'],
                    'currency' => 'IDR',
                    'status' => $spec['status'],
                    'credit_override_approved' => false,
                    'payment_terms' => $spec['terms'],
                    'notes' => $spec['notes'],
                    'created_by' => $this->adminId,
                    'confirmed_by' => $confirmed ? $this->adminId : null,
                    'confirmed_at' => $confirmed ? $date->copy()->addHours(10) : null,
                ] + $this->totals($lines),
            );

            $this->seedOrderItems($order, $lines, $quotation, $spec['billed']);
            $this->seedMilestones($order, $spec['milestones'], $customer);
            $this->orders[$sequence] = $order;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function seedOrderItems(SalesOrder $order, array $lines, ?SalesQuotation $quotation, string $billedRatio): void
    {
        $quotationItems = $quotation !== null
            ? $quotation->items()->pluck('id', 'sort_order')
            : collect();

        foreach ($lines as $line) {
            $isStockable = $line['item_type'] === SalesOrderItem::ITEM_TYPE_STOCKABLE;

            SalesOrderItem::query()->updateOrCreate(
                ['sales_order_id' => $order->id, 'sort_order' => $line['sort_order']],
                $this->itemAttributes($line) + [
                    'sales_quotation_item_id' => $quotationItems[$line['sort_order']] ?? null,
                    'warehouse_id' => $isStockable ? $this->mainWarehouseId : null,
                    'billed_quantity' => bcmul((string) $line['quantity'], $billedRatio, 2),
                ],
            );
        }
    }

    /**
     * @param  list<array{string, int, string, string}>  $milestones
     */
    private function seedMilestones(SalesOrder $order, array $milestones, Customer $customer): void
    {
        if ($milestones === []) {
            return;
        }

        $invoiceIds = CustomerInvoice::query()
            ->where('customer_id', $customer->id)
            ->whereNotIn('status', ['draft', 'cancelled', 'void'])
            ->orderBy('id')
            ->pluck('id')
            ->all();
        $allocated = '0';
        $billed = '0';
        $lastIndex = count($milestones) - 1;

        foreach ($milestones as $index => [$name, $percent, $status, $condition]) {
            $amount = $index === $lastIndex
                ? bcsub((string) $order->grand_total, $allocated, 2)
                : bcdiv(bcmul((string) $order->grand_total, (string) $percent, 4), '100', 2);
            $allocated = bcadd($allocated, $amount, 2);
            $isInvoiced = $status === SalesOrderBillingMilestone::STATUS_INVOICED;
            $billed = $isInvoiced ? bcadd($billed, $amount, 2) : $billed;

            SalesOrderBillingMilestone::query()->updateOrCreate(
                ['sales_order_id' => $order->id, 'sequence' => $index + 1],
                [
                    'branch_id' => $order->branch_id,
                    'company_id' => $order->company_id,
                    'name' => $name,
                    'percentage' => number_format($percent, 2, '.', ''),
                    'amount' => $amount,
                    'due_condition' => $condition,
                    'customer_invoice_id' => $isInvoiced ? ($invoiceIds[$index] ?? null) : null,
                    'status' => $status,
                ],
            );
        }

        $order->forceFill(['billed_amount' => $billed])->save();
    }

    private function revenueAccountIdForDate(Carbon $date): ?int
    {
        $coaVersionId = app(ResolveControlAccountAction::class)
            ->resolveVersion($date->toDateString())
            ->id;

        return Account::query()
            ->where('coa_version_id', $coaVersionId)
            ->where('code', '41000')
            ->value('id') ?? $this->revenueAccountId;
    }

    private function fiscalYearIdFor(Carbon $date): int
    {
        return (int) (FiscalYear::query()
            ->whereDate('start_date', '<=', $date->toDateString())
            ->whereDate('end_date', '>=', $date->toDateString())
            ->value('id') ?? DemoCalendar::currentFiscalYear()?->id);
    }

    private function seedDeliveries(): void
    {
        foreach (self::DELIVERIES as $sequence => $spec) {
            $order = $this->orders[$spec['order']];
            $date = $this->daysAgo($spec['days']);
            $shipped = in_array($spec['status'], [DeliveryOrder::STATUS_DISPATCHED, DeliveryOrder::STATUS_DELIVERED], true);

            $delivery = DeliveryOrder::query()->updateOrCreate(
                ['delivery_number' => $this->number('DO', $sequence)],
                [
                    'sales_order_id' => $order->id,
                    'customer_id' => $order->customer_id,
                    'branch_id' => $order->branch_id,
                    'warehouse_id' => $this->mainWarehouseId,
                    'company_id' => $order->company_id,
                    'fiscal_year_id' => $this->fiscalYearIdFor($date),
                    'delivery_date' => $date->toDateString(),
                    'shipping_address' => $order->customer->address,
                    'driver_name' => $spec['driver'],
                    'vehicle_number' => $spec['vehicle'],
                    'tracking_number' => $spec['tracking'] !== '' ? $spec['tracking'] : null,
                    'status' => $spec['status'],
                    'notes' => 'Pengiriman untuk pesanan ' . $order->order_number . '.',
                    'created_by' => $this->adminId,
                    'dispatched_by' => $shipped ? $this->adminId : null,
                    'dispatched_at' => $shipped ? $date->copy()->addHours(9) : null,
                ],
            );

            $this->seedDeliveryItems($delivery, $order, $spec['mode']);
            $this->deliveries[$sequence] = $delivery;
        }

        $this->syncDeliveredQuantities();
    }

    private function seedDeliveryItems(DeliveryOrder $delivery, SalesOrder $order, string $mode): void
    {
        foreach ($this->stockableItems($order) as $item) {
            $ordered = (string) $item->quantity;
            $delivered = $mode === 'half'
                ? number_format(max(1, intdiv((int) $ordered, 2)), 2, '.', '')
                : $ordered;
            $unitCost = (string) $this->products[$this->codeOf($item->product_id)]->cost;

            DeliveryOrderItem::query()->updateOrCreate(
                ['delivery_order_id' => $delivery->id, 'sales_order_item_id' => $item->id],
                [
                    'product_id' => $item->product_id,
                    'unit_id' => $item->unit_id,
                    'quantity_ordered' => $ordered,
                    'quantity_delivered' => $delivered,
                    'unit_cost' => $unitCost,
                    'cogs_amount' => bcmul($delivered, $unitCost, 2),
                    'notes' => null,
                ],
            );
        }
    }

    /**
     * @return iterable<SalesOrderItem>
     */
    private function stockableItems(SalesOrder $order): iterable
    {
        return $order->items()
            ->where('item_type', SalesOrderItem::ITEM_TYPE_STOCKABLE)
            ->orderBy('sort_order')
            ->get();
    }

    private function codeOf(?int $productId): string
    {
        foreach ($this->products as $code => $product) {
            if ($product->id === $productId) {
                return $code;
            }
        }

        return self::MEJA;
    }

    private function syncDeliveredQuantities(): void
    {
        $shippedStatuses = [DeliveryOrder::STATUS_DISPATCHED, DeliveryOrder::STATUS_DELIVERED];

        foreach ($this->orders as $order) {
            foreach ($this->stockableItems($order) as $item) {
                $delivered = DeliveryOrderItem::query()
                    ->where('sales_order_item_id', $item->id)
                    ->whereHas('deliveryOrder', fn ($query) => $query->whereIn('status', $shippedStatuses))
                    ->sum('quantity_delivered');

                $item->forceFill(['delivered_quantity' => bcadd((string) $delivered, '0', 2)])->save();
            }
        }
    }

    private function seedReturns(): void
    {
        foreach (self::RETURNS as $sequence => $spec) {
            $delivery = $this->deliveries[$spec['delivery']];
            $order = $this->orders[self::DELIVERIES[$spec['delivery']]['order']];
            $date = $this->daysAgo($spec['days']);
            $confirmed = $spec['status'] === SalesReturn::STATUS_CONFIRMED;
            $cancelled = $spec['status'] === SalesReturn::STATUS_CANCELLED;
            $items = $this->returnItemRows($delivery);

            $return = SalesReturn::query()->updateOrCreate(
                ['return_number' => $this->number('SR', $sequence)],
                [
                    'company_id' => $order->company_id,
                    'branch_id' => $order->branch_id,
                    'fiscal_year_id' => $this->fiscalYearIdFor($date),
                    'sales_order_id' => $order->id,
                    'delivery_order_id' => $delivery->id,
                    'customer_id' => $order->customer_id,
                    'warehouse_id' => $this->returnWarehouseId,
                    'return_date' => $date->toDateString(),
                    'reason' => $spec['reason'],
                    'status' => $spec['status'],
                    'notes' => 'Retur atas pengiriman ' . $delivery->delivery_number . '.',
                    'created_by' => $this->adminId,
                    'confirmed_by' => $confirmed ? $this->adminId : null,
                    'confirmed_at' => $confirmed ? $date->copy()->addHours(14) : null,
                    'cancelled_by' => $cancelled ? $this->adminId : null,
                    'cancelled_at' => $cancelled ? $date->copy()->addHours(16) : null,
                ] + $this->returnTotals($items),
            );

            foreach ($items as $row) {
                SalesReturnItem::query()->updateOrCreate(
                    ['sales_return_id' => $return->id, 'delivery_order_item_id' => $row['delivery_order_item_id']],
                    $row,
                );
            }
        }

        $this->syncReturnedQuantities();
    }

    /**
     * Retur 1 unit untuk baris pertama surat jalan, dihitung dari harga pesanan (net diskon) + PPN.
     *
     * @return list<array<string, mixed>>
     */
    private function returnItemRows(DeliveryOrder $delivery): array
    {
        $item = $delivery->items()->with('salesOrderItem')->orderBy('id')->first();

        if ($item === null) {
            return [];
        }

        $quantity = '1.00';
        $orderItem = $item->salesOrderItem;
        $net = bcsub((string) $orderItem->unit_price, bcdiv(bcmul((string) $orderItem->unit_price, (string) $orderItem->discount_percent, 4), '100', 2), 2);
        $tax = bcdiv(bcmul($net, self::PPN_PERCENT, 4), '100', 2);

        return [[
            'delivery_order_item_id' => $item->id,
            'sales_order_item_id' => $orderItem->id,
            'product_id' => $item->product_id,
            'unit_id' => $item->unit_id,
            'quantity' => $quantity,
            'unit_price' => $orderItem->unit_price,
            'unit_cost' => $item->unit_cost,
            'cogs_amount' => bcmul($quantity, (string) $item->unit_cost, 2),
            'subtotal' => $net,
            'tax_amount' => $tax,
            'line_total' => bcadd($net, $tax, 2),
            'notes' => null,
        ]];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, string>
     */
    private function returnTotals(array $items): array
    {
        $subtotal = '0';
        $tax = '0';

        foreach ($items as $row) {
            $subtotal = bcadd($subtotal, (string) $row['subtotal'], 2);
            $tax = bcadd($tax, (string) $row['tax_amount'], 2);
        }

        $grand = bcadd($subtotal, $tax, 2);

        return [
            'subtotal' => $subtotal,
            'tax_amount' => $tax,
            'grand_total' => $grand,
            'exchange_rate' => '1.000000',
            'base_subtotal' => $subtotal,
            'base_tax_amount' => $tax,
            'base_grand_total' => $grand,
        ];
    }

    private function syncReturnedQuantities(): void
    {
        foreach ($this->orders as $order) {
            foreach ($this->stockableItems($order) as $item) {
                $returned = SalesReturnItem::query()
                    ->where('sales_order_item_id', $item->id)
                    ->whereHas('salesReturn', fn ($query) => $query->where('status', SalesReturn::STATUS_CONFIRMED))
                    ->sum('quantity');

                $item->forceFill(['returned_quantity' => bcadd((string) $returned, '0', 2)])->save();
            }
        }
    }

    private function seedReservations(): void
    {
        foreach (self::ORDERS as $sequence => $spec) {
            if ($spec['reservation'] === null) {
                continue;
            }

            $order = $this->orders[$sequence];

            foreach ($this->stockableItems($order) as $item) {
                StockReservation::query()->updateOrCreate(
                    ['sales_order_item_id' => $item->id],
                    [
                        'company_id' => $order->company_id,
                        'branch_id' => $order->branch_id,
                        'warehouse_id' => $this->mainWarehouseId,
                        'product_id' => $item->product_id,
                        'sales_order_id' => $order->id,
                        'status' => $spec['reservation'],
                        'created_by' => $this->adminId,
                    ] + $this->reservationQuantities($spec['reservation'], $item),
                );
            }
        }
    }

    /**
     * @return array{reserved_qty: string, fulfilled_qty: string, released_qty: string, expires_at: Carbon|null}
     */
    private function reservationQuantities(string $status, SalesOrderItem $item): array
    {
        $reserved = (string) $item->quantity;
        $zero = '0.00';

        return match ($status) {
            StockReservation::STATUS_ACTIVE => ['reserved_qty' => $reserved, 'fulfilled_qty' => $zero, 'released_qty' => $zero, 'expires_at' => now()->addDays(14)],
            StockReservation::STATUS_PARTIALLY_FULFILLED => ['reserved_qty' => $reserved, 'fulfilled_qty' => (string) $item->delivered_quantity, 'released_qty' => $zero, 'expires_at' => now()->addDays(14)],
            StockReservation::STATUS_FULFILLED => ['reserved_qty' => $reserved, 'fulfilled_qty' => $reserved, 'released_qty' => $zero, 'expires_at' => null],
            StockReservation::STATUS_RELEASED => ['reserved_qty' => $reserved, 'fulfilled_qty' => $zero, 'released_qty' => $reserved, 'expires_at' => null],
            default => ['reserved_qty' => $reserved, 'fulfilled_qty' => $zero, 'released_qty' => $zero, 'expires_at' => now()->subDays(5)],
        };
    }

    /**
     * Menyelaraskan counter nomor tahunan dengan nomor demo agar nomor berikutnya dari aplikasi tidak bentrok.
     */
    private function syncDocumentCounters(): void
    {
        $definitions = [
            ['sales_quotation', 'SQ', SalesQuotation::class, 'quotation_number'],
            ['sales_order', 'SO', SalesOrder::class, 'order_number'],
            ['delivery_order', 'DO', DeliveryOrder::class, 'delivery_number'],
            ['sales_return', 'SR', SalesReturn::class, 'return_number'],
        ];

        foreach ($definitions as [$type, $prefix, $model, $column]) {
            $companyId = app(EnsureDefaultDocumentSequenceAction::class)->execute(
                documentType: $type,
                companyId: $this->companyId ?? DocumentSequence::DEFAULT_COMPANY_ID,
                prefix: $prefix,
                formatPattern: self::SEQUENCE_FORMAT,
                padding: self::SEQUENCE_PADDING,
            );

            app(SyncYearlyDocumentCounterAction::class)->execute(
                companyId: $companyId,
                documentType: $type,
                prefix: $prefix,
                formatPattern: self::SEQUENCE_FORMAT,
                padding: self::SEQUENCE_PADDING,
                date: now(),
                modelClass: $model,
                numberColumn: $column,
            );
        }
    }
}

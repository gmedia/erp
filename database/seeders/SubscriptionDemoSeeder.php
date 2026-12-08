<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\CustomerSubscription;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\SubscriptionBillingRecord;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionRevenueSchedule;
use App\Models\TaxGroup;
use App\Models\Unit;
use App\Models\User;
use App\Services\Subscriptions\SubscriptionRevenueScheduleBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Data demo langganan berulang (T4A-PR4, #1112): paket, langganan di setiap tahap siklus hidup, dan catatan penagihan.
 *
 * - Idempoten: kunci alami `plan.code`, `subscription_number`, `idempotency_key`, `product.code`, `customer.email`.
 * - Tanggal relatif terhadap hari ini; kunci alami TIDAK memuat tanggal sehingga seed ulang tidak menggandakan baris.
 * - Hanya menyentuh master + tabel langganan. Tidak membuat faktur/jurnal: rekonsiliasi GL-AR demo tidak berubah.
 *   Faktur dan jurnal langganan terbentuk lewat penagihan nyata (Jalankan Penagihan) pada halaman Penagihan Langganan.
 * - Mencakup tahap: draft, trial, active, paused, past_due, cancelled, expired; catatan paid, pending, overdue, failed, cancelled.
 * - Jadwal pendapatan ditangguhkan (#1163): tagihan tahunan SUB-2026-0003 dipecah 12 bulan (bulan lampau `recognized`,
 *   bulan berjalan dan mendatang `pending`) dan satu tagihan SUB-2026-0009 yang dibatalkan membawa jadwal `cancelled`.
 *   Seperti catatan penagihan, jadwal tidak tertaut faktur/jurnal sehingga GL demo tidak berubah; baris `pending`
 *   dilewati aksi pengakuan sampai faktur terkait diposting.
 * - Tanpa brand/tenant: perusahaan dan cabang diambil dari data yang sudah ada.
 */
class SubscriptionDemoSeeder extends Seeder
{
    private const PRODUCT_CODE = 'SVC-LGN-001';

    /** @var list<array{code: string, name: string, interval: string, count: int, price: string, trial: int}> */
    private const PLANS = [
        ['code' => 'PLN-BSC-01', 'name' => 'Paket Dasar Bulanan', 'interval' => 'monthly', 'count' => 1, 'price' => '750000.00', 'trial' => 14],
        ['code' => 'PLN-PRO-01', 'name' => 'Paket Profesional Bulanan', 'interval' => 'monthly', 'count' => 1, 'price' => '2500000.00', 'trial' => 14],
        ['code' => 'PLN-PRO-03', 'name' => 'Paket Profesional Triwulanan', 'interval' => 'quarterly', 'count' => 1, 'price' => '6750000.00', 'trial' => 0],
        ['code' => 'PLN-ENT-12', 'name' => 'Paket Enterprise Tahunan', 'interval' => 'annual', 'count' => 1, 'price' => '30000000.00', 'trial' => 0],
    ];

    /**
     * @var list<array{number: string, customer: string, email: string, plan: string, status: string, quantity: string, started: int, billed: int}>
     */
    private const SUBSCRIPTIONS = [
        ['number' => 'SUB-2026-0001', 'customer' => 'PT Mitra Logistik Nusantara', 'email' => 'finance@mitralogistik.co.id', 'plan' => 'PLN-PRO-01', 'status' => 'active', 'quantity' => '3.00', 'started' => 240, 'billed' => 1],
        ['number' => 'SUB-2026-0002', 'customer' => 'CV Berkah Tani Makmur', 'email' => 'admin@berkahtani.co.id', 'plan' => 'PLN-BSC-01', 'status' => 'active', 'quantity' => '1.00', 'started' => 180, 'billed' => 1],
        ['number' => 'SUB-2026-0003', 'customer' => 'PT Cahaya Prima Elektrik', 'email' => 'akuntansi@cahayaprima.co.id', 'plan' => 'PLN-ENT-12', 'status' => 'active', 'quantity' => '1.00', 'started' => 300, 'billed' => 2],
        ['number' => 'SUB-2026-0004', 'customer' => 'PT Sinar Mas Konstruksi', 'email' => 'keuangan@sinarkonstruksi.co.id', 'plan' => 'PLN-PRO-03', 'status' => 'past_due', 'quantity' => '2.00', 'started' => 200, 'billed' => 3],
        ['number' => 'SUB-2026-0005', 'customer' => 'UD Rejeki Abadi', 'email' => 'kontak@rejekiabadi.co.id', 'plan' => 'PLN-BSC-01', 'status' => 'trial', 'quantity' => '1.00', 'started' => 5, 'billed' => 0],
        ['number' => 'SUB-2026-0006', 'customer' => 'PT Digital Kreasi Utama', 'email' => 'billing@digitalkreasi.co.id', 'plan' => 'PLN-PRO-01', 'status' => 'trial', 'quantity' => '5.00', 'started' => 9, 'billed' => 0],
        ['number' => 'SUB-2026-0007', 'customer' => 'CV Karya Mandiri Sejahtera', 'email' => 'cs@karyamandiri.co.id', 'plan' => 'PLN-BSC-01', 'status' => 'paused', 'quantity' => '2.00', 'started' => 150, 'billed' => 1],
        ['number' => 'SUB-2026-0008', 'customer' => 'PT Teknik Presisi Indonesia', 'email' => 'purchasing@teknikpresisi.co.id', 'plan' => 'PLN-PRO-01', 'status' => 'cancelled', 'quantity' => '1.00', 'started' => 210, 'billed' => 0],
        ['number' => 'SUB-2026-0009', 'customer' => 'PT Samudra Biru Perkasa', 'email' => 'ap@samudrabiru.co.id', 'plan' => 'PLN-PRO-03', 'status' => 'expired', 'quantity' => '1.00', 'started' => 400, 'billed' => 0],
        ['number' => 'SUB-2026-0010', 'customer' => 'CV Bintang Timur Printing', 'email' => 'admin@bintangtimur.co.id', 'plan' => 'PLN-BSC-01', 'status' => 'draft', 'quantity' => '1.00', 'started' => -7, 'billed' => 0],
    ];

    /** Nomor demo lama yang dibersihkan bila format kode berubah (tidak ada saat ini). */
    private const LEGACY_NUMBERS = [];

    public function run(): void
    {
        $branch = Branch::query()->orderBy('id')->first();

        if ($branch === null) {
            return;
        }

        $companyId = $branch->company_id ?? Company::query()->orderBy('id')->value('id');
        $currencyId = Currency::query()->where('code', Currency::BASE_IDR)->value('id');
        $product = $this->seedProduct();

        if ($product === null) {
            return;
        }

        $taxGroupId = TaxGroup::query()->where('code', 'PPN-STD')->value('id');

        $this->purgeLegacy();
        $plans = $this->seedPlans($product, $companyId, $currencyId, $taxGroupId);
        $pool = $this->activeCustomerPool();

        foreach (self::SUBSCRIPTIONS as $index => $row) {
            $customer = $pool->isNotEmpty()
                ? $pool[$index % $pool->count()]
                : $this->fallbackCustomer($row, $branch);

            $subscription = $this->seedSubscription($row, $plans[$row['plan']], $customer, $branch, $companyId, $currencyId);
            $this->seedBillingRecords($subscription, $row, $plans[$row['plan']]);
            $this->seedRevenueSchedules($subscription, $row);
        }
    }

    /**
     * Pelanggan aktif yang SUDAH ada (mis. dari ArSampleDataSeeder) dipakai ulang agar daftar /customers tidak
     * membengkak dan data demo modul lain (mis. pelanggan nonaktif di halaman 1) tidak bergeser.
     *
     * @return Collection<int, Customer>
     */
    private function activeCustomerPool(): Collection
    {
        return Customer::query()
            ->where('status', 'active')
            ->whereNotIn('email', array_column(self::SUBSCRIPTIONS, 'email'))
            ->orderBy('id')
            ->get();
    }

    /**
     * Cadangan hanya bila DB belum punya pelanggan aktif sama sekali.
     *
     * @param  array{number: string, customer: string, email: string, plan: string, status: string, quantity: string, started: int, billed: int}  $row
     */
    private function fallbackCustomer(array $row, Branch $branch): Customer
    {
        return Customer::query()->firstOrCreate(
            ['email' => $row['email']],
            [
                'name' => $row['customer'],
                'phone' => '021' . str_pad((string) (5000000 + crc32($row['email']) % 4000000), 7, '0', STR_PAD_LEFT),
                'address' => 'Jl. Jenderal Sudirman Kav. ' . (10 + crc32($row['email']) % 80) . ', Jakarta Selatan',
                'branch_id' => $branch->id,
                'category_id' => CustomerCategory::query()->orderBy('id')->value('id'),
                'status' => 'active',
            ],
        );
    }

    private function seedProduct(): ?Product
    {
        $unitId = Unit::query()->where('name', DemoMasterData::UNIT_SERVICE)->value('id')
            ?? Unit::query()->orderBy('id')->value('id');
        $categoryId = ProductCategory::query()->where('name', DemoMasterData::PRODUCT_CATEGORY_SOFTWARE)->value('id')
            ?? ProductCategory::query()->orderBy('id')->value('id');

        if ($unitId === null || $categoryId === null) {
            return null;
        }

        return Product::query()->updateOrCreate(
            ['code' => self::PRODUCT_CODE],
            [
                'name' => 'Langganan Platform Operasional',
                'description' => 'Akses platform operasional berbasis langganan berkala',
                'type' => 'service',
                'product_category_id' => $categoryId,
                'unit_id' => $unitId,
                'cost' => 0,
                'selling_price' => 750000,
                'billing_model' => 'subscription',
                'status' => 'active',
            ],
        );
    }

    /**
     * @return array<string, SubscriptionPlan>
     */
    private function seedPlans(Product $product, ?int $companyId, ?int $currencyId, ?int $taxGroupId): array
    {
        $plans = [];

        foreach (self::PLANS as $row) {
            $plans[$row['code']] = SubscriptionPlan::query()->updateOrCreate(
                ['code' => $row['code'], 'company_id' => $companyId],
                [
                    'product_id' => $product->id,
                    'name' => $row['name'],
                    'billing_interval' => $row['interval'],
                    'billing_interval_count' => $row['count'],
                    'price' => $row['price'],
                    'setup_fee' => '0.00',
                    'trial_days' => $row['trial'],
                    'trial_period_days' => $row['trial'],
                    'currency_id' => $currencyId,
                    'tax_group_id' => $taxGroupId,
                    'is_proratable' => true,
                    'is_active' => true,
                ],
            );
        }

        return $plans;
    }

    /**
     * @param  array{number: string, customer: string, email: string, plan: string, status: string, quantity: string, started: int, billed: int}  $row
     */
    private function seedSubscription(array $row, SubscriptionPlan $plan, Customer $customer, Branch $branch, ?int $companyId, ?int $currencyId): CustomerSubscription
    {
        $today = Carbon::today();
        $start = $today->copy()->subDays($row['started']);
        $next = $this->nextBillingDate($start, $plan, $today);
        $cancelled = $row['status'] === 'cancelled';
        $paused = $row['status'] === 'paused';

        return CustomerSubscription::query()->updateOrCreate(
            ['subscription_number' => $row['number']],
            [
                'company_id' => $companyId,
                'branch_id' => $branch->id,
                'customer_id' => $customer->id,
                'subscription_plan_id' => $plan->id,
                'currency_id' => $currencyId,
                'quantity' => $row['quantity'],
                'unit_price' => $plan->price,
                'start_date' => $start->toDateString(),
                'end_date' => $row['status'] === 'expired' ? $today->copy()->subDays(20)->toDateString() : null,
                'next_billing_date' => $next->toDateString(),
                'status' => $row['status'],
                'paused_at' => $paused ? $today->copy()->subDays(12) : null,
                'cancelled_at' => $cancelled ? $today->copy()->subDays(9) : null,
                'auto_post_invoice' => false,
                'recognize_deferred_revenue' => $plan->billing_interval === 'annual',
                'notes' => match ($row['status']) {
                    'cancelled' => 'Pelanggan beralih ke solusi internal',
                    'paused' => 'Dijeda sementara selama renovasi kantor',
                    'past_due' => 'Menunggu pelunasan faktur periode berjalan',
                    default => null,
                },
            ],
        );
    }

    /**
     * Tanggal tagih berikutnya = awal periode berikutnya yang jatuh pada atau setelah hari ini.
     */
    private function nextBillingDate(Carbon $start, SubscriptionPlan $plan, Carbon $today): Carbon
    {
        $step = match ($plan->billing_interval) {
            'quarterly' => 3,
            'annual' => 12,
            default => 1,
        };
        $next = $start->copy();

        while ($next->lt($today)) {
            $next->addMonthsNoOverflow($step);
        }

        return $next;
    }

    /**
     * Catatan penagihan idempoten berkunci `demo-sub:{nomor}:{urutan}`. Status mengikuti tahap langganan.
     *
     * @param  array{number: string, customer: string, email: string, plan: string, status: string, quantity: string, started: int, billed: int}  $row
     */
    private function seedBillingRecords(CustomerSubscription $subscription, array $row, SubscriptionPlan $plan): void
    {
        $statuses = match (true) {
            $row['status'] === 'past_due' => ['paid', 'paid', 'overdue'],
            $row['number'] === 'SUB-2026-0002' => ['pending'],
            default => array_fill(0, $row['billed'], 'paid'),
        };
        $recurring = bcmul((string) $plan->price, $row['quantity'], 2);
        $tax = $this->roundHalfUp(bcmul($recurring, '0.11', 4));
        $span = $this->spanMonths($plan);

        foreach (array_values($statuses) as $index => $status) {
            $order = count($statuses) - $index;
            $periodStart = Carbon::parse($subscription->next_billing_date)->subMonthsNoOverflow($span * $order);
            $periodEnd = $periodStart->copy()->addMonthsNoOverflow($span)->subDay();

            SubscriptionBillingRecord::query()->updateOrCreate(
                ['idempotency_key' => "demo-sub:{$row['number']}:" . ($index + 1)],
                [
                    'company_id' => $subscription->company_id,
                    'branch_id' => $subscription->branch_id,
                    'customer_subscription_id' => $subscription->id,
                    'billing_period_start' => $periodStart->toDateString(),
                    'billing_period_end' => $periodEnd->toDateString(),
                    'period_start' => $periodStart->toDateString(),
                    'period_end' => $periodEnd->toDateString(),
                    'amount' => $recurring,
                    'tax_amount' => $tax,
                    'discount_amount' => '0.00',
                    'total' => bcadd($recurring, $tax, 2),
                    'status' => $status,
                    'billed_at' => $periodStart->copy()->setTime(1, 0),
                    'paid_at' => $status === 'paid' ? $periodStart->copy()->addDays(6)->setTime(10, 30) : null,
                    'error_message' => null,
                ],
            );
        }

        $this->seedFailedRecord($subscription, $row, $recurring);
    }

    /**
     * Satu catatan gagal pada langganan aktif tertentu (belum ada faktur) agar tab Gagal/aksi coba ulang terisi.
     *
     * @param  array{number: string, customer: string, email: string, plan: string, status: string, quantity: string, started: int, billed: int}  $row
     */
    private function seedFailedRecord(CustomerSubscription $subscription, array $row, string $recurring): void
    {
        if ($row['number'] !== 'SUB-2026-0003') {
            return;
        }

        $periodStart = Carbon::parse($subscription->next_billing_date);

        SubscriptionBillingRecord::query()->updateOrCreate(
            ['idempotency_key' => "demo-sub:{$row['number']}:failed"],
            [
                'company_id' => $subscription->company_id,
                'branch_id' => $subscription->branch_id,
                'customer_subscription_id' => $subscription->id,
                'billing_period_start' => $periodStart->toDateString(),
                'billing_period_end' => $periodStart->copy()->addYear()->subDay()->toDateString(),
                'period_start' => $periodStart->toDateString(),
                'period_end' => $periodStart->copy()->addYear()->subDay()->toDateString(),
                'amount' => $recurring,
                'tax_amount' => '0.00',
                'discount_amount' => '0.00',
                'total' => $recurring,
                'status' => 'pending',
                'billed_at' => null,
                'paid_at' => null,
                'error_message' => 'Tahun fiskal terbuka untuk tanggal penagihan belum tersedia.',
            ],
        );
    }

    /**
     * Jadwal pengakuan pendapatan ditangguhkan, hanya untuk dua langganan demo (lihat docblock kelas).
     *
     * @param  array{number: string, customer: string, email: string, plan: string, status: string, quantity: string, started: int, billed: int}  $row
     */
    private function seedRevenueSchedules(CustomerSubscription $subscription, array $row): void
    {
        $recorder = User::query()->where('email', config('app.admin'))->value('id') ?? User::query()->value('id');

        if ($row['number'] === 'SUB-2026-0003') {
            $record = SubscriptionBillingRecord::query()->where('idempotency_key', "demo-sub:{$row['number']}:2")->first();

            if ($record !== null) {
                $this->writeSchedules($record, 12, $recorder, false);
            }

            return;
        }

        if ($row['number'] === 'SUB-2026-0009') {
            $record = $this->seedCancelledRecord($subscription);
            $this->writeSchedules($record, 3, $recorder, true);
        }
    }

    /**
     * Tagihan kuartal terakhir langganan kedaluwarsa yang fakturnya dibatalkan: rekaman `cancelled` tanpa faktur.
     */
    private function seedCancelledRecord(CustomerSubscription $subscription): SubscriptionBillingRecord
    {
        $plan = $subscription->subscriptionPlan;
        $recurring = bcmul((string) $plan->price, (string) $subscription->quantity, 2);
        $periodEnd = Carbon::parse($subscription->end_date);
        $periodStart = $periodEnd->copy()->subMonthsNoOverflow(3)->addDay();

        return SubscriptionBillingRecord::query()->updateOrCreate(
            ['idempotency_key' => "demo-sub:{$subscription->subscription_number}:cancelled"],
            [
                'company_id' => $subscription->company_id,
                'branch_id' => $subscription->branch_id,
                'customer_subscription_id' => $subscription->id,
                'billing_period_start' => $periodStart->toDateString(),
                'billing_period_end' => $periodEnd->toDateString(),
                'period_start' => $periodStart->toDateString(),
                'period_end' => $periodEnd->toDateString(),
                'amount' => $recurring,
                'tax_amount' => '0.00',
                'discount_amount' => '0.00',
                'total' => $recurring,
                'status' => 'cancelled',
                'billed_at' => $periodStart->copy()->setTime(1, 0),
                'paid_at' => null,
                'error_message' => null,
            ],
        );
    }

    /**
     * Pecah nilai bersih tagihan rata ke `$months` bulan (BCMath; sisa pembulatan di bulan terakhir).
     * Bulan sebelum bulan berjalan berstatus `recognized`, selebihnya `pending`; `$cancelled` menandai semuanya `cancelled`.
     */
    private function writeSchedules(SubscriptionBillingRecord $record, int $months, ?int $recorder, bool $cancelled): void
    {
        $subscription = $record->customerSubscription;
        $amounts = app(SubscriptionRevenueScheduleBuilder::class)->split((string) $record->amount, $months);
        $first = Carbon::parse($record->period_start)->startOfMonth();
        $currentMonth = Carbon::today()->startOfMonth();

        foreach ($amounts as $index => $amount) {
            $month = $first->copy()->addMonthsNoOverflow($index);
            $recognized = ! $cancelled && $month->lt($currentMonth);
            $status = match (true) {
                $cancelled => SubscriptionRevenueSchedule::STATUS_CANCELLED,
                $recognized => SubscriptionRevenueSchedule::STATUS_RECOGNIZED,
                default => SubscriptionRevenueSchedule::STATUS_PENDING,
            };

            SubscriptionRevenueSchedule::query()->updateOrCreate(
                ['subscription_billing_record_id' => $record->id, 'recognition_month' => $month->toDateString()],
                [
                    'company_id' => $record->company_id,
                    'branch_id' => $record->branch_id,
                    'customer_subscription_id' => $record->customer_subscription_id,
                    'amount' => $amount,
                    'currency_id' => $subscription->currency_id,
                    'exchange_rate' => '1.000000',
                    'status' => $status,
                    'journal_entry_id' => null,
                    'recognized_at' => $recognized ? $month->copy()->endOfMonth()->setTime(23, 0) : null,
                    'recognized_by' => $recognized ? $recorder : null,
                ],
            );
        }
    }

    private function spanMonths(SubscriptionPlan $plan): int
    {
        return match ($plan->billing_interval) {
            'quarterly' => 3,
            'annual' => 12,
            default => 1,
        };
    }

    private function roundHalfUp(string $value): string
    {
        return bcadd($value, '0.005', 2);
    }

    /**
     * Bersihkan nomor demo lama bila format kode berubah. Hanya baris tanpa faktur yang dihapus.
     */
    private function purgeLegacy(): void
    {
        if (self::LEGACY_NUMBERS === []) {
            return;
        }

        DB::transaction(function (): void {
            $ids = CustomerSubscription::query()->whereIn('subscription_number', self::LEGACY_NUMBERS)->pluck('id');
            SubscriptionBillingRecord::query()->whereIn('customer_subscription_id', $ids)->whereNull('customer_invoice_id')->delete();
            CustomerSubscription::query()->whereIn('id', $ids)->whereDoesntHave('billingRecords')->delete();
        });
    }
}

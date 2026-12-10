<?php

namespace Database\Seeders;

use App\Models\ArReceipt;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CustomerInvoice;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Models\Setting;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Data demo payment gateway (T5B-PG-PR7, #1223).
 *
 * - Dua konfigurasi realistis untuk perusahaan demo: VA & QRIS utama dan QRIS alternatif. Keduanya
 *   `is_active = false` sesuai keputusan pemilik bahwa konektor eksternal nonaktif bawaan; admin
 *   mengaktifkannya dari halaman Pengaturan Payment Gateway.
 * - Kredensial dan secret webhook diisi bahan acak yang dibuat sekali saat baris baru dibuat dan
 *   langsung dibuang setelahnya: tidak ada rahasia nyata maupun kunci yang dapat dipakai menembus API.
 * - Riwayat instruksi pembayaran mengikuti faktur yang sudah ada: satu `succeeded` pada faktur lunas
 *   (tertaut penerimaan AR bila tersedia) dan satu `awaiting_payment` pada faktur terkirim.
 * - Idempoten: kunci alami `(company_id, driver)` dan `(company_id, idempotency_key)`. Tanpa brand/tenant;
 *   perusahaan, cabang, pelanggan, dan akun diambil dari data yang sudah ada.
 */
class DemoPaymentGatewaySeeder extends Seeder
{
    /**
     * @var list<array{driver: string, label: string, channels: array<string, array<string, array{is_active: bool, flat_fee: string, percent_fee: string}>>}>
     */
    private const GATEWAYS = [
        [
            'driver' => 'duitku',
            'label' => 'Gerbang Pembayaran VA & QRIS Utama',
            'channels' => [
                'virtual_account' => [
                    'bca' => ['is_active' => true, 'flat_fee' => '4000', 'percent_fee' => '0'],
                    'mandiri' => ['is_active' => true, 'flat_fee' => '4000', 'percent_fee' => '0'],
                    'bni' => ['is_active' => true, 'flat_fee' => '4000', 'percent_fee' => '0'],
                ],
                'qris' => [
                    'qris' => ['is_active' => true, 'flat_fee' => '0', 'percent_fee' => '0.7'],
                ],
            ],
        ],
        [
            'driver' => 'xendit',
            'label' => 'Gerbang Pembayaran QRIS Alternatif',
            'channels' => [
                'virtual_account' => [
                    'BCA' => ['is_active' => true, 'flat_fee' => '4000', 'percent_fee' => '0'],
                ],
                'qris' => [
                    'QRIS' => ['is_active' => true, 'flat_fee' => '0', 'percent_fee' => '0.7'],
                ],
            ],
        ],
    ];

    public function run(): void
    {
        $branch = Branch::query()->orderBy('id')->first();

        if ($branch === null) {
            return;
        }

        $companyId = $branch->company_id !== null
            ? (int) $branch->company_id
            : (int) Company::query()->orderByDesc('is_default')->orderBy('id')->value('id');

        if ($companyId === 0) {
            return;
        }

        $accounts = $this->accounts();

        if ($accounts === null) {
            return;
        }

        $primary = null;

        foreach (self::GATEWAYS as $row) {
            $config = $this->seedConfig($row, $companyId, $accounts);

            if ($primary === null) {
                $primary = $config;
            }
        }

        if ($primary === null) {
            return;
        }

        $this->seedIntents($primary, $branch);
    }

    /**
     * @return array{clearing: int, settlement: int, fee: int}|null
     */
    private function accounts(): ?array
    {
        $coaVersionId = DB::table('coa_versions')->where('status', 'active')->orderByDesc('id')->value('id');

        if ($coaVersionId === null) {
            return null;
        }

        $find = function (string $code, string $settingKey) use ($coaVersionId): ?int {
            $configured = Setting::get($settingKey);

            if (is_scalar($configured) && ctype_digit((string) $configured)) {
                $exists = DB::table('accounts')->where('id', (int) $configured)->exists();

                if ($exists) {
                    return (int) $configured;
                }
            }

            $id = DB::table('accounts')
                ->where('coa_version_id', $coaVersionId)
                ->where('code', $code)
                ->value('id');

            return $id === null ? null : (int) $id;
        };

        $clearing = $find('11130', 'payment_gateway_clearing_account_id');
        $fee = $find('52210', 'payment_gateway_fee_expense_account_id');
        $settlement = null;

        foreach (['11110', '11120', '11100'] as $bankCode) {
            $candidate = DB::table('accounts')
                ->where('coa_version_id', $coaVersionId)
                ->where('code', $bankCode)
                ->value('id');

            if ($candidate !== null) {
                $settlement = (int) $candidate;
                break;
            }
        }

        if ($clearing === null || $fee === null || $settlement === null) {
            return null;
        }

        return ['clearing' => $clearing, 'settlement' => (int) $settlement, 'fee' => $fee];
    }

    /**
     * @param  array{driver: string, label: string, channels: array<string, array<string, array{is_active: bool, flat_fee: string, percent_fee: string}>>}  $row
     * @param  array{clearing: int, settlement: int, fee: int}  $accounts
     */
    private function seedConfig(array $row, int $companyId, array $accounts): PaymentGatewayConfig
    {
        $config = PaymentGatewayConfig::query()->firstOrNew([
            'company_id' => $companyId,
            'driver' => $row['driver'],
        ]);

        // Rahasia hanya dibuat sekali; seed ulang tidak merotasi kredensial yang sudah ada.
        if (! $config->exists) {
            $config->credentials_encrypted = $row['driver'] === 'duitku'
                ? ['merchant_code' => 'D9' . strtoupper(Str::random(6)), 'api_key' => Str::random(40)]
                : ['secret_key' => 'xnd_' . Str::random(40)];
            $config->webhook_secret_encrypted = Str::random(40);
        }

        $config->fill([
            'display_label' => $row['label'],
            'is_active' => false,
            'is_sandbox' => true,
            'fee_bearing_mode' => PaymentGatewayConfig::FEE_BEARING_MERCHANT,
            'supported_channels' => $row['channels'],
            'clearing_account_id' => $accounts['clearing'],
            'settlement_bank_account_id' => $accounts['settlement'],
            'fee_expense_account_id' => $accounts['fee'],
        ])->save();

        return $config;
    }

    private function seedIntents(PaymentGatewayConfig $config, Branch $branch): void
    {
        $paidInvoice = CustomerInvoice::query()
            ->where('company_id', $config->company_id)
            ->where('currency', 'IDR')
            ->where('status', 'paid')
            ->where('grand_total', '>', 0)
            ->orderBy('id')
            ->first();

        $openInvoice = CustomerInvoice::query()
            ->where('company_id', $config->company_id)
            ->where('currency', 'IDR')
            ->where('status', 'sent')
            ->where('amount_due', '>', 0)
            ->orderByDesc('id')
            ->first();

        if ($paidInvoice !== null) {
            $this->seedIntent(
                $config,
                $branch,
                $paidInvoice,
                'virtual_account',
                'bca',
                PaymentIntent::STATUS_SUCCEEDED,
                'demo-pg:virtual-account:settled',
                ['va_number' => '8808' . str_pad((string) $paidInvoice->id, 12, '0', STR_PAD_LEFT)],
                receipt: $this->receiptFor($paidInvoice),
            );
        }

        if ($openInvoice !== null) {
            $this->seedIntent(
                $config,
                $branch,
                $openInvoice,
                'qris',
                'qris',
                PaymentIntent::STATUS_AWAITING_PAYMENT,
                'demo-pg:qris:awaiting',
                ['qr_string' => '00020101021226670016COM.NOBUBANK.WWW01189360050300000102031' . strtoupper(Str::random(24)) . '5204599953033605802ID5910PERUSAHAAN6007JAKARTA6304ABCD'],
            );
        }
    }

    /**
     * @param  array<string, mixed>  $presentation
     */
    private function seedIntent(
        PaymentGatewayConfig $config,
        Branch $branch,
        CustomerInvoice $invoice,
        string $category,
        string $channel,
        string $status,
        string $idempotencyKey,
        array $presentation,
        ?ArReceipt $receipt = null,
    ): void {
        $existing = PaymentIntent::query()
            ->where('company_id', $config->company_id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            return;
        }

        // Gate #3 §8.2: mode merchant — biaya gateway ditanggung merchant, bukan pelanggan.
        // Surcharge pelanggan nol agar requested_amount & paid_gross_amount cocok 1:1 dengan
        // grand_total/amount_due faktur dan total penerimaan AR (tanpa underpayment/selisih jurnal).
        $amount = bcadd((string) ($status === PaymentIntent::STATUS_SUCCEEDED ? $invoice->grand_total : $invoice->amount_due), '0', 2);
        $fee = bcmul($amount, '0.007', 2);
        $surcharge = '0.00';
        $paidAt = Carbon::now()->subDays(3)->setTime(10, 15);

        $intent = new PaymentIntent([
            'company_id' => $config->company_id,
            'branch_id' => $invoice->branch_id ?? $branch->id,
            'payment_gateway_config_id' => $config->id,
            'customer_id' => $invoice->customer_id,
            'customer_invoice_id' => $invoice->id,
            'merchant_reference' => 'PI-' . strtoupper((string) Str::ulid()),
            'provider_intent_id' => strtoupper(Str::random(12)),
            'idempotency_key' => $idempotencyKey,
            'channel_category' => $category,
            'channel_code' => $channel,
            'currency' => 'IDR',
            'requested_amount' => $amount,
            'customer_surcharge_amount' => $surcharge,
            'paid_gross_amount' => $status === PaymentIntent::STATUS_SUCCEEDED ? $amount : '0.00',
            'gateway_fee_amount' => $status === PaymentIntent::STATUS_SUCCEEDED ? $fee : '0.00',
            'net_settled_amount' => $status === PaymentIntent::STATUS_SUCCEEDED ? bcsub($amount, $fee, 2) : '0.00',
            'presentation_payload' => $presentation,
            'status' => $status,
            'ar_receipt_id' => $receipt?->id,
            'expires_at' => Carbon::now()->addHours(20),
            'paid_at' => $status === PaymentIntent::STATUS_SUCCEEDED ? $paidAt : null,
        ]);
        $intent->save();
    }

    private function receiptFor(CustomerInvoice $invoice): ?ArReceipt
    {
        return ArReceipt::query()
            ->whereHas('allocations', fn ($query) => $query->where('customer_invoice_id', $invoice->id))
            ->orderBy('id')
            ->first();
    }
}

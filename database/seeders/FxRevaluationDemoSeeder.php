<?php

namespace Database\Seeders;

use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\FxRevaluation;
use App\Models\FxRevaluationLine;
use App\Models\SupplierBill;
use Database\Seeders\Concerns\BuildsFxTreasuryDemoData;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Revaluasi kurs akhir bulan untuk seluruh stage: draf, diposting, dan dibalik (#1161).
 *
 * Baris revaluasi adalah snapshot per dokumen moneter valas terbuka. Kurs historis dan kurs
 * penutup diambil dari seri kurs komersial pada ExchangeRateDemoSeeder. Seeder hanya mencatat
 * dokumen revaluasi: tidak membuat jurnal, sehingga kolom jurnal tetap kosong dan saldo buku
 * besar demo tidak berubah. Idempoten: kunci `revaluation_number`.
 *
 * Draf berada di bulan berjalan (tahun fiskal terbuka) agar dapat diposting. Revaluasi `posted` dan
 * `reversed` hasil seed bersifat riwayat tanpa jurnal, sehingga `ReverseFxRevaluationAction` menolaknya
 * (422 `fx.revaluation_invalid_status`: reversal mensyaratkan `journal_entry_id`). Alur reversal
 * didemonstrasikan dengan mem-posting draf ini terlebih dahulu, lalu membaliknya.
 */
class FxRevaluationDemoSeeder extends Seeder
{
    use BuildsFxTreasuryDemoData;

    private const SCALE = 2;

    /**
     * @var list<array{status: string, month: int, currency: string, items: list<array{0: string, 1: int, 2: string}>, notes: string}>
     */
    private const REVALUATIONS = [
        [
            'status' => FxRevaluation::STATUS_REVERSED,
            'month' => 3,
            'currency' => 'USD',
            'items' => [['ar', 0, '18500.00'], ['ap', 0, '9200.00']],
            'notes' => 'Revaluasi piutang dan utang USD akhir bulan, dibalik otomatis di awal bulan berikutnya',
        ],
        [
            'status' => FxRevaluation::STATUS_POSTED,
            'month' => 5,
            'currency' => 'SGD',
            'items' => [['ar', 1, '26400.00'], ['ap', 1, '14750.00']],
            'notes' => 'Revaluasi saldo SGD akhir kuartal, sudah diposting',
        ],
        [
            'status' => FxRevaluation::STATUS_DRAFT,
            'month' => 12,
            'currency' => 'EUR',
            'items' => [['ar', 2, '12300.00'], ['ap', 2, '8650.00']],
            'notes' => 'Draf revaluasi saldo EUR akhir bulan, menunggu peninjauan akuntansi',
        ],
    ];

    public function run(): void
    {
        $this->resetDocumentCounters();
        $userId = $this->demoAdminUserId();
        $companyId = $this->demoCompanyId();

        foreach (self::REVALUATIONS as $definition) {
            $lines = $this->buildLines($definition);

            if ($lines === []) {
                continue;
            }

            $this->seedRevaluation($definition, $lines, $companyId, $userId);
        }
    }

    /**
     * @param  array{status: string, month: int, currency: string, items: list<array{0: string, 1: int, 2: string}>, notes: string}  $definition
     * @return list<array<string, mixed>>
     */
    private function buildLines(array $definition): array
    {
        $rates = ExchangeRateDemoSeeder::COMMERCIAL_RATES[$definition['currency']];
        $historical = $rates[max($definition['month'] - 2, 0)];
        $closing = $rates[$definition['month']];
        $lines = [];

        foreach ($definition['items'] as [$kind, $offset, $foreignAmount]) {
            $document = $kind === 'ar' ? $this->arDocument($offset) : $this->apDocument($offset);

            if ($document === null) {
                continue;
            }

            $lines[] = $this->lineAttributes($document, $kind, $definition['currency'], $foreignAmount, $historical, $closing);
        }

        return $lines;
    }

    /**
     * @return array{id: int, number: string, partner: string, branch_id: int|null}|null
     */
    private function arDocument(int $offset): ?array
    {
        $invoice = CustomerInvoice::query()->with('customer:id,name')
            ->where('status', '!=', 'draft')->orderBy('id')->skip($offset)->first();

        return $invoice === null ? null : [
            'id' => $invoice->id,
            'number' => (string) $invoice->invoice_number,
            'partner' => (string) $invoice->customer->name,
            'branch_id' => $invoice->branch_id,
        ];
    }

    /**
     * @return array{id: int, number: string, partner: string, branch_id: int|null}|null
     */
    private function apDocument(int $offset): ?array
    {
        $bill = SupplierBill::query()->with('supplier:id,name')
            ->where('status', '!=', 'draft')->orderBy('id')->skip($offset)->first();

        return $bill === null ? null : [
            'id' => $bill->id,
            'number' => (string) $bill->bill_number,
            'partner' => (string) $bill->supplier->name,
            'branch_id' => $bill->branch_id,
        ];
    }

    /**
     * Piutang: kurs naik = laba. Utang: kurs naik = rugi (tanda dibalik).
     *
     * @param  array{id: int, number: string, partner: string, branch_id: int|null}  $document
     * @return array<string, mixed>
     */
    private function lineAttributes(array $document, string $kind, string $currency, string $foreign, string $historicalRate, string $closingRate): array
    {
        $historicalBase = bcmul($foreign, $historicalRate, self::SCALE);
        $revaluedBase = bcmul($foreign, $closingRate, self::SCALE);
        $isReceivable = $kind === 'ar';

        return [
            'branch_id' => $document['branch_id'],
            'source_type' => $isReceivable ? FxRevaluationLine::SOURCE_AR_INVOICE : FxRevaluationLine::SOURCE_AP_BILL,
            'source_id' => $document['id'],
            'document_number' => $document['number'],
            'partner_name' => $document['partner'],
            'currency' => $currency,
            'open_foreign_amount' => $foreign,
            'historical_rate' => $historicalRate,
            'closing_rate' => $closingRate,
            'historical_base_amount' => $historicalBase,
            'revalued_base_amount' => $revaluedBase,
            'unrealized_fx_gain_loss' => $isReceivable
                ? bcsub($revaluedBase, $historicalBase, self::SCALE)
                : bcsub($historicalBase, $revaluedBase, self::SCALE),
        ];
    }

    /**
     * @param  array{status: string, month: int, currency: string, items: list<array{0: string, 1: int, 2: string}>, notes: string}  $definition
     * @param  list<array<string, mixed>>  $lines
     */
    private function seedRevaluation(array $definition, array $lines, ?int $companyId, ?int $userId): void
    {
        $status = $definition['status'];
        // Draf pakai tanggal 30 agar pembalikan otomatis (+1 hari) tetap jatuh di tahun fiskal yang sama.
        $date = $this->demoDate($definition['month'], $status === FxRevaluation::STATUS_DRAFT ? 30 : 31);
        [$gain, $loss] = $this->totals($lines);

        $revaluation = FxRevaluation::query()->updateOrCreate(
            ['revaluation_number' => $this->nextDemoNumber('FXR', $date)],
            [
                'company_id' => $companyId,
                'branch_id' => null,
                'fiscal_year_id' => FiscalYear::query()
                    ->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date)->value('id'),
                'revaluation_date' => $date->toDateString(),
                'reverse_date' => $status === FxRevaluation::STATUS_REVERSED ? $date->copy()->addDay()->toDateString() : null,
                'auto_reverse' => $status === FxRevaluation::STATUS_REVERSED,
                'status' => $status,
                'total_unrealized_gain' => $gain,
                'total_unrealized_loss' => $loss,
                'net_unrealized_fx' => bcsub($gain, $loss, self::SCALE),
                'notes' => $definition['notes'],
                'created_by' => $userId,
                ...$this->lifecycleAttributes($status, $date, $userId),
            ],
        );

        $revaluation->lines()->delete();
        $revaluation->lines()->createMany($lines);
        $this->stampAt($revaluation, $date);
    }

    /**
     * @return array<string, mixed>
     */
    private function lifecycleAttributes(string $status, Carbon $date, ?int $userId): array
    {
        if ($status === FxRevaluation::STATUS_DRAFT) {
            return ['posted_by' => null, 'posted_at' => null, 'reversed_by' => null, 'reversed_at' => null];
        }

        $attributes = ['posted_by' => $userId, 'posted_at' => $date->copy()->setTime(16, 30), 'reversed_by' => null, 'reversed_at' => null];

        if ($status === FxRevaluation::STATUS_REVERSED) {
            $attributes['reversed_by'] = $userId;
            $attributes['reversed_at'] = $date->copy()->addDay()->setTime(8, 15);
        }

        return $attributes;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array{0: string, 1: string}
     */
    private function totals(array $lines): array
    {
        $gain = '0.00';
        $loss = '0.00';

        foreach ($lines as $line) {
            $amount = (string) $line['unrealized_fx_gain_loss'];

            if (bccomp($amount, '0', self::SCALE) >= 0) {
                $gain = bcadd($gain, $amount, self::SCALE);
            } else {
                $loss = bcadd($loss, ltrim($amount, '-'), self::SCALE);
            }
        }

        return [$gain, $loss];
    }
}

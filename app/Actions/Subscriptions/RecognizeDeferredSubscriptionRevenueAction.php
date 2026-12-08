<?php

namespace App\Actions\Subscriptions;

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Exceptions\ApiErrorException;
use App\Models\Currency;
use App\Models\FiscalYear;
use App\Models\SubscriptionBillingRecord;
use App\Models\SubscriptionRevenueSchedule;
use App\Services\Currency\DocumentFxCalculator;
use App\Services\Subscriptions\SubscriptionAccountResolver;
use App\Support\Accounting\DepartmentPostingRule;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Pengakuan pendapatan ditangguhkan bulanan `DR 21310 / CR 41200` (T4A-PR2b, #1090).
 *
 * Memproses baris `pending` dengan `recognition_month <= as_of_date`, masing-masing dalam transaksinya sendiri
 * dengan `lockForUpdate()`; periode tertutup / akun belum dikonfigurasi hanya menggagalkan baris itu (tetap `pending`,
 * dilaporkan di `failed`) dan tidak menghentikan baris lain. Idempoten: baris `recognized` tidak diproses ulang.
 *
 * Tanggal jurnal = akhir bulan pengakuan (dibatasi `as_of_date`). Departemen hanya melekat pada baris pendapatan
 * (`DepartmentPostingRule`). Valas: nominal base IDR dihitung kumulatif per tagihan sehingga jumlah base seluruh
 * jadwal sama persis dengan base faktur (tanpa sisa sen di `21310`).
 */
class RecognizeDeferredSubscriptionRevenueAction
{
    public function __construct(
        private readonly SubscriptionAccountResolver $accounts,
        private readonly CreateJournalEntryAction $createJournal,
        private readonly DocumentFxCalculator $fx,
        private readonly AssertPeriodOpenForPostingAction $assertPeriodOpenForPosting,
    ) {}

    /**
     * @return array{as_of_date: string, recognized: int, skipped: int, failed: list<array{schedule_id: int, ulid: string, message: string}>, total_amount: string}
     */
    public function execute(string $asOfDate, ?int $branchId = null, ?int $userId = null, ?int $companyId = null): array
    {
        $asOf = Carbon::parse($asOfDate)->startOfDay();

        $ids = SubscriptionRevenueSchedule::query()
            ->where('status', SubscriptionRevenueSchedule::STATUS_PENDING)
            ->whereDate('recognition_month', '<=', $asOf->toDateString())
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $companyId))
            ->orderBy('recognition_month')
            ->orderBy('id')
            ->pluck('id');

        $summary = ['as_of_date' => $asOf->toDateString(), 'recognized' => 0, 'skipped' => 0, 'failed' => [], 'total_amount' => '0.00'];

        foreach ($ids as $id) {
            try {
                $amount = DB::transaction(fn (): ?string => $this->recognize((int) $id, $asOf, $userId));
            } catch (ValidationException|ApiErrorException $exception) {
                $schedule = SubscriptionRevenueSchedule::query()->find($id);
                $summary['failed'][] = [
                    'schedule_id' => (int) $id,
                    'ulid' => (string) $schedule?->ulid,
                    'message' => $this->messageOf($exception),
                ];

                continue;
            } catch (Throwable $exception) {
                report($exception);
                $summary['failed'][] = ['schedule_id' => (int) $id, 'ulid' => '', 'message' => $exception->getMessage()];

                continue;
            }

            if ($amount === null) {
                $summary['skipped']++;

                continue;
            }

            $summary['recognized']++;
            $summary['total_amount'] = bcadd($summary['total_amount'], $amount, 2);
        }

        return $summary;
    }

    /**
     * @return string|null nominal yang diakui; null bila baris dilewati (sudah diakui, atau faktur belum diposting)
     */
    private function recognize(int $scheduleId, Carbon $asOf, ?int $userId): ?string
    {
        /** @var SubscriptionRevenueSchedule|null $schedule */
        $schedule = SubscriptionRevenueSchedule::query()->whereKey($scheduleId)->lockForUpdate()->first();

        if ($schedule === null || $schedule->status !== SubscriptionRevenueSchedule::STATUS_PENDING) {
            return null;
        }

        $record = SubscriptionBillingRecord::query()->with('customerInvoice')->find($schedule->subscription_billing_record_id);
        $invoice = $record?->customerInvoice;

        // Saldo 21310 baru ada setelah faktur diposting; sebelum itu tidak ada yang diakui.
        if ($record === null || $invoice === null || $invoice->journal_entry_id === null
            || in_array($invoice->status, ['draft', 'cancelled', 'void'], true) || $record->status === 'cancelled') {
            return null;
        }

        $schedule->loadMissing('customerSubscription.subscriptionPlan');
        $entryDate = $this->entryDate($schedule, $asOf);
        $fiscalYear = FiscalYear::query()->open()->where('start_date', '<=', $entryDate)->where('end_date', '>=', $entryDate)->first();

        if ($fiscalYear === null) {
            throw ApiErrorException::translated(422, 'subscription_billing.fiscal_year_missing', 'subscription_billing.fiscal_year_missing', ['date' => $entryDate]);
        }

        $this->assertPeriodOpenForPosting->execute(
            $fiscalYear->id,
            $entryDate,
            $schedule->company_id !== null ? (int) $schedule->company_id : null,
            $schedule->branch_id !== null ? (int) $schedule->branch_id : null,
        );

        $base = $this->baseAmount($schedule, $record);

        // Nominal nol (pembulatan kurs kumulatif) tidak membentuk jurnal; jadwal tetap ditandai diakui.
        if (bccomp($base, '0', 2) === 0) {
            $schedule->forceFill([
                'status' => SubscriptionRevenueSchedule::STATUS_RECOGNIZED,
                'recognized_at' => now(),
                'recognized_by' => $userId,
            ])->save();

            return $base;
        }

        $deferred = $this->accounts->deferred($entryDate);
        $revenue = $this->accounts->revenue($schedule->customerSubscription->subscriptionPlan, $entryDate);
        $departmentId = DepartmentPostingRule::resolve($invoice->department_id, $revenue->type);
        $memo = sprintf('Pengakuan pendapatan langganan %s (%s)', $schedule->customerSubscription->subscription_number, $schedule->recognition_month->format('Y-m'));

        $journal = $this->createJournal->execute([
            'entry_date' => $entryDate,
            'reference' => $invoice->invoice_number,
            'description' => $memo,
            'status' => 'posted',
            'journal_type' => 'system',
            'source_type' => SubscriptionRevenueSchedule::class,
            'source_id' => $schedule->id,
            'branch_id' => $schedule->branch_id,
            'company_id' => $schedule->company_id,
            'lines' => [
                ['account_id' => $deferred->id, 'debit' => $base, 'credit' => '0.00', 'memo' => $memo],
                ['account_id' => $revenue->id, 'department_id' => $departmentId, 'debit' => '0.00', 'credit' => $base, 'memo' => $memo],
            ],
        ]);

        $schedule->forceFill([
            'status' => SubscriptionRevenueSchedule::STATUS_RECOGNIZED,
            'journal_entry_id' => $journal->id,
            'recognized_at' => now(),
            'recognized_by' => $userId,
        ])->save();

        return $base;
    }

    private function entryDate(SubscriptionRevenueSchedule $schedule, Carbon $asOf): string
    {
        $monthEnd = $schedule->recognition_month->copy()->endOfMonth()->startOfDay();

        return ($monthEnd->greaterThan($asOf) ? $asOf : $monthEnd)->toDateString();
    }

    /**
     * Nominal base IDR baris ini. IDR = nominal. Valas = selisih konversi kumulatif (sampai bulan ini) dikurangi
     * kumulatif sebelumnya, sehingga total base jadwal == base faktur.
     */
    private function baseAmount(SubscriptionRevenueSchedule $schedule, SubscriptionBillingRecord $record): string
    {
        $rate = (string) $schedule->exchange_rate;
        $currency = $schedule->currency_id === null
            ? Currency::BASE_IDR
            : (string) (Currency::query()->whereKey($schedule->currency_id)->value('code') ?? Currency::BASE_IDR);

        if (strtoupper($currency) === Currency::BASE_IDR) {
            return bcadd((string) $schedule->amount, '0', 2);
        }

        $rows = SubscriptionRevenueSchedule::query()
            ->where('subscription_billing_record_id', $record->id)
            ->where('status', '!=', SubscriptionRevenueSchedule::STATUS_CANCELLED)
            ->whereDate('recognition_month', '<=', $schedule->recognition_month->toDateString())
            ->orderBy('recognition_month')
            ->pluck('amount', 'id');

        $cumulativeNow = '0';
        $cumulativeBefore = '0';

        foreach ($rows as $id => $amount) {
            $cumulativeNow = bcadd($cumulativeNow, (string) $amount, 2);

            if ((int) $id !== $schedule->id) {
                $cumulativeBefore = $cumulativeNow;
            }
        }

        return bcsub(
            $this->fx->toBaseAmount($cumulativeNow, $rate),
            $this->fx->toBaseAmount($cumulativeBefore, $rate),
            2,
        );
    }

    private function messageOf(Throwable $exception): string
    {
        if ($exception instanceof ValidationException) {
            return (string) collect($exception->errors())->flatten()->first();
        }

        return $exception->getMessage();
    }
}

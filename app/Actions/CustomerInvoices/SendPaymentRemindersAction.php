<?php

declare(strict_types=1);

namespace App\Actions\CustomerInvoices;

use App\Actions\DocumentEmails\SendBusinessDocumentEmailAction;
use App\Exceptions\ApiErrorException;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceReminder;
use App\Services\Pdf\DocumentValueFormatter;
use App\Support\Mail\OutgoingMailSettings;
use App\Support\PaymentReminders\PaymentReminderSettings;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Mengirim pengingat untuk faktur pelanggan yang lewat jatuh tempo (#2248).
 *
 * Seleksi memakai tanggal jatuh tempo, bukan status `overdue`: tidak ada proses yang mengubah status saat tanggal lewat.
 * Kontrabon menggeser `due_date`, dan giro mundur mengurangi `amount_due`, jadi keduanya sudah ikut terhitung.
 *
 * Hanya jenjang tertinggi yang sudah tercapai yang dikirim, sehingga faktur lama tidak menerima beberapa email sekaligus.
 */
final class SendPaymentRemindersAction
{
    private const OPEN_STATUSES = ['sent', 'partially_paid', 'overdue'];

    private const MAX_ATTEMPTS = 3;

    /** Server email yang mati menunggu sampai batas waktu untuk setiap faktur, jadi sisanya ditunda ke hari berikutnya. */
    private const MAX_CONSECUTIVE_FAILURES = 5;

    private const CHUNK_SIZE = 200;

    public function __construct(
        private readonly SendBusinessDocumentEmailAction $sendEmail,
        private readonly DocumentValueFormatter $format,
    ) {}

    /**
     * @return array{enabled: bool, can_deliver: bool, sent: int, failed: int, stopped: bool}
     */
    public function execute(): array
    {
        $result = ['enabled' => PaymentReminderSettings::enabled(), 'can_deliver' => true, 'sent' => 0, 'failed' => 0, 'stopped' => false];

        if (! $result['enabled']) {
            return $result;
        }

        OutgoingMailSettings::apply();

        if (! OutgoingMailSettings::canDeliver()) {
            Log::warning('payment_reminder.smtp_not_configured');

            return [...$result, 'can_deliver' => false];
        }

        $previousLocale = app()->getLocale();
        app()->setLocale(PaymentReminderSettings::locale());
        $consecutiveFailures = 0;

        try {
            foreach ($this->dueReminders() as [$invoice, $stage, $daysOverdue]) {
                $reminder = $this->claim($invoice, $stage, $daysOverdue);

                if ($reminder === null) {
                    continue;
                }

                if ($this->send($invoice, $reminder)) {
                    $result['sent']++;
                    $consecutiveFailures = 0;

                    continue;
                }

                $result['failed']++;

                if (++$consecutiveFailures >= self::MAX_CONSECUTIVE_FAILURES) {
                    Log::warning('payment_reminder.stopped_after_failures', ['failures' => $consecutiveFailures]);
                    $result['stopped'] = true;

                    break;
                }
            }
        } finally {
            app()->setLocale($previousLocale);
        }

        return $result;
    }

    /**
     * Pengingat yang akan dikirim bila dijalankan sekarang. Tidak menulis dan tidak mengirim apa pun.
     *
     * @return list<array{invoice_number: string, customer: string, email: string, days_overdue: int, stage: int}>
     */
    public function preview(): array
    {
        $rows = [];

        foreach ($this->dueReminders() as [$invoice, $stage, $daysOverdue]) {
            $rows[] = [
                'invoice_number' => (string) $invoice->invoice_number,
                'customer' => $invoice->customer->name,
                'email' => $invoice->customer->email,
                'days_overdue' => $daysOverdue,
                'stage' => $stage,
            ];
        }

        return $rows;
    }

    /**
     * @return Generator<int, array{0: CustomerInvoice, 1: int, 2: int}> faktur, jenjang (mulai 1), dan hari lewat
     */
    private function dueReminders(): Generator
    {
        $days = PaymentReminderSettings::days();
        $today = Carbon::today();
        $cutoff = $today->copy()->subDays($days[0])->toDateString();
        $lastId = 0;

        do {
            $candidates = $this->remindable()
                ->where('due_date', '<=', $cutoff)
                ->where('id', '>', $lastId)
                ->orderBy('id')
                ->limit(self::CHUNK_SIZE)
                ->get(['id', 'customer_id']);

            if ($candidates->isEmpty()) {
                break;
            }

            $lastId = (int) $candidates->max('id');
            $invoiceIds = $candidates->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();
            $customerIds = $candidates->pluck('customer_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->unique()
                ->values()
                ->all();
            $customers = $this->loadCustomers($customerIds);
            $latestReminders = $this->loadLatestReminders($invoiceIds);

            foreach ($invoiceIds as $invoiceId) {
                // Dibaca ulang per faktur: pembayaran bisa masuk selagi email untuk faktur sebelumnya dikirim.
                $invoice = $this->remindable()->find($invoiceId);

                if ($invoice === null) {
                    continue;
                }

                $customer = $customers[(int) $invoice->customer_id] ?? null;

                if ($customer === null) {
                    $invoice->load('customer');
                    $customer = $invoice->customer;
                } else {
                    $invoice->setRelation('customer', $customer);
                }

                if (filter_var($customer->email, FILTER_VALIDATE_EMAIL) === false) {
                    continue;
                }

                $daysOverdue = (int) $invoice->due_date->copy()->startOfDay()->diffInDays($today);
                $stage = count(array_filter($days, static fn (int $day): bool => $day <= $daysOverdue));
                $reminderKey = $invoiceId . '|' . $invoice->due_date->toDateString();

                if ($stage > 0 && $this->isPending($stage, $latestReminders[$reminderKey] ?? null)) {
                    yield [$invoice, $stage, $daysOverdue];
                }
            }
        } while ($candidates->count() === self::CHUNK_SIZE);
    }

    /**
     * @param  list<int>  $customerIds
     * @return array<int, Customer>
     */
    private function loadCustomers(array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }

        return Customer::query()
            ->whereIn('id', $customerIds)
            ->get(['id', 'name', 'email'])
            ->keyBy('id')
            ->all();
    }

    /**
     * @param  list<int>  $invoiceIds
     * @return array<string, CustomerInvoiceReminder>
     */
    private function loadLatestReminders(array $invoiceIds): array
    {
        if ($invoiceIds === []) {
            return [];
        }

        $latest = [];
        $reminders = CustomerInvoiceReminder::query()
            ->whereIn('customer_invoice_id', $invoiceIds)
            ->orderBy('stage')
            ->orderBy('id')
            ->get(['id', 'customer_invoice_id', 'due_date', 'stage', 'status', 'attempts']);

        foreach ($reminders as $reminder) {
            $key = (int) $reminder->customer_invoice_id . '|' . $reminder->due_date->toDateString();
            $latest[$key] = $reminder;
        }

        return $latest;
    }

    /**
     * @return Builder<CustomerInvoice>
     */
    private function remindable(): Builder
    {
        return CustomerInvoice::query()
            ->whereIn('status', self::OPEN_STATUSES)
            ->where('amount_due', '>', 0)
            ->whereHas('customer', fn (Builder $query) => $query->where('payment_reminders_enabled', true))
            ->where(fn (Builder $query) => $query
                ->whereNull('company_id')
                ->orWhereHas('company', fn (Builder $company) => $company->where('is_active', true)));
    }

    private function isPending(int $stage, ?CustomerInvoiceReminder $latest): bool
    {
        // Jenjang lebih tinggi bisa sudah tercatat bila admin mengubah daftar hari.
        if ($latest === null || $latest->stage < $stage) {
            return true;
        }

        return $latest->stage === $stage
            && $latest->status === CustomerInvoiceReminder::STATUS_FAILED
            && $latest->attempts < self::MAX_ATTEMPTS;
    }

    /**
     * Mencatat pengingat sebelum dikirim. Null berarti proses lain sudah mengambilnya.
     */
    private function claim(CustomerInvoice $invoice, int $stage, int $daysOverdue): ?CustomerInvoiceReminder
    {
        $snapshot = [
            'days_overdue' => $daysOverdue,
            'amount_due' => (string) $invoice->amount_due,
            'recipient_email' => $invoice->customer->email,
            'status' => CustomerInvoiceReminder::STATUS_SENDING,
        ];

        $reminder = CustomerInvoiceReminder::query()->createOrFirst([
            'customer_invoice_id' => $invoice->id,
            'due_date' => $invoice->due_date->toDateString(),
            'stage' => $stage,
        ], [...$snapshot, 'attempts' => 1]);

        if ($reminder->wasRecentlyCreated) {
            return $reminder;
        }

        $claimed = CustomerInvoiceReminder::query()
            ->whereKey($reminder->id)
            ->where('status', CustomerInvoiceReminder::STATUS_FAILED)
            ->where('attempts', $reminder->attempts)
            ->update([...$snapshot, 'attempts' => $reminder->attempts + 1]);

        return $claimed === 1 ? $reminder->refresh() : null;
    }

    private function send(CustomerInvoice $invoice, CustomerInvoiceReminder $reminder): bool
    {
        $text = [
            'customer' => $invoice->customer->name,
            'number' => (string) $invoice->invoice_number,
            'due_date' => $this->format->date($reminder->due_date),
            'days' => (string) $reminder->days_overdue,
            'amount' => trim($invoice->currency . ' ' . $this->format->money($reminder->amount_due)),
        ];

        try {
            $this->sendEmail->execute($invoice, [
                'to' => $reminder->recipient_email,
                'subject' => __('payment_reminder.mail.subject', $text),
                'message' => __('payment_reminder.mail.message', $text),
            ], null);
        } catch (Throwable $exception) {
            // Kegagalan SMTP sudah dicatat di log oleh pengirimnya, tanpa jejak yang bisa memuat kredensial.
            if (! $exception instanceof ApiErrorException) {
                report($exception);
            }

            $reminder->update(['status' => CustomerInvoiceReminder::STATUS_FAILED]);

            return false;
        }

        $reminder->update(['status' => CustomerInvoiceReminder::STATUS_SENT, 'sent_at' => now()]);

        return true;
    }
}

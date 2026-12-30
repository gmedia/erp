<?php

namespace App\Console\Commands;

use App\Actions\CustomerInvoices\SendPaymentRemindersAction;
use Illuminate\Console\Command;

class SendPaymentRemindersCommand extends Command
{
    protected $signature = 'payment-reminders:send
        {--dry-run : Hanya tampilkan daftar pengingat tanpa mengirim email}';

    protected $description = 'Kirim pengingat untuk faktur pelanggan yang lewat jatuh tempo';

    public function handle(SendPaymentRemindersAction $action): int
    {
        if ($this->option('dry-run')) {
            $rows = $action->preview();
            $this->table(['Faktur', 'Pelanggan', 'Email', 'Hari lewat', 'Jenjang'], $rows);
            $this->info(sprintf('Dry run: %d pengingat akan dikirim.', count($rows)));

            return self::SUCCESS;
        }

        $result = $action->execute();

        if (! $result['enabled']) {
            $this->info('Pengingat tagihan nonaktif.');

            return self::SUCCESS;
        }

        if (! $result['can_deliver']) {
            $this->error('Email keluar belum diatur; tidak ada pengingat yang dikirim.');

            return self::FAILURE;
        }

        $this->info(sprintf('Pengingat tagihan: %d terkirim, %d gagal.', $result['sent'], $result['failed']));

        if ($result['stopped']) {
            $this->warn('Dihentikan karena pengiriman gagal berturut-turut. Sisanya dicoba lagi pada jadwal berikutnya.');
        }

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}

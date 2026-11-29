<?php

namespace App\Console\Commands;

use App\Health\SystemHealthRunner;
use Illuminate\Console\Command;

class RunSystemHealthChecks extends Command
{
    protected $signature = 'system-health:run';

    protected $description = 'Jalankan semua pemeriksaan kesehatan sistem, kirim notifikasi perubahan status, dan simpan riwayat.';

    public function handle(SystemHealthRunner $runner): int
    {
        $results = $runner->run();

        $failing = $results->filter(
            fn ($result): bool => in_array((string) $result->status, ['warning', 'failed', 'crashed'], true)
        );

        $this->info(sprintf('Pemeriksaan selesai: %d komponen, %d perlu perhatian.', $results->count(), $failing->count()));

        // Status komponen dilaporkan lewat riwayat dan notifikasi SystemHealthRunner. Exit code
        // hanya menyatakan apakah pemeriksaan berhasil dijalankan; bila komponen gagal dianggap
        // kegagalan command, scheduler mencatat exception setiap 5 menit selama komponen itu
        // bermasalah (issue #676).
        return self::SUCCESS;
    }
}

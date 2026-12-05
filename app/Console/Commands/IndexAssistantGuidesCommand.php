<?php

namespace App\Console\Commands;

use App\Services\Assistant\Knowledge\KnowledgeSearch;
use Illuminate\Console\Command;

/**
 * Membangun ulang indeks panduan Asisten ke cache runtime (aman dijalankan berulang).
 */
class IndexAssistantGuidesCommand extends Command
{
    protected $signature = 'assistant:index-guides';

    protected $description = 'Membangun indeks pencarian panduan pengguna untuk Asisten AI';

    public function handle(KnowledgeSearch $search): int
    {
        $result = $search->rebuildIndex();

        $this->info('Indeks panduan Asisten diperbarui.');
        $this->line("File panduan : {$result['file_count']}");
        $this->line("Potongan     : {$result['chunk_count']}");
        $this->line("Hash korpus  : {$result['hash']}");

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Services\Budget\BudgetThresholdAlertService;
use Illuminate\Console\Command;

class CheckBudgetThresholdsCommand extends Command
{
    protected $signature = 'budgets:check-thresholds
        {--company= : Batasi ke ID perusahaan tertentu}
        {--dry-run : Hitung peringatan tanpa menulis ke database}';

    protected $description = 'Evaluasi utilisasi anggaran aktif dan buat peringatan ambang 80/90/100% secara idempoten';

    public function handle(BudgetThresholdAlertService $service): int
    {
        $companyOption = $this->option('company');
        $companyId = null;

        if ($companyOption !== null && $companyOption !== '') {
            $rawCompany = (string) $companyOption;

            if (preg_match('/\A[1-9]\d*\z/', $rawCompany) !== 1) {
                $this->error('Opsi --company harus berupa ID perusahaan positif.');

                return self::FAILURE;
            }

            $companyId = (int) $rawCompany;
        }

        $stats = $service->checkAll($companyId, (bool) $this->option('dry-run'));

        $this->info(sprintf(
            'Budget threshold scan: %d budget(s), %d created, %d existing%s.',
            $stats['budgets'],
            $stats['created'],
            $stats['existing'],
            $this->option('dry-run') ? sprintf(', %d would be created (dry run)', $stats['would_create']) : '',
        ));

        return self::SUCCESS;
    }
}

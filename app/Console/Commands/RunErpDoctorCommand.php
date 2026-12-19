<?php

namespace App\Console\Commands;

use App\Services\Operations\PreFlightDoctorService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

class RunErpDoctorCommand extends Command
{
    protected $signature = 'erp:doctor {--strict : Treat production warnings as failures} {--json : Emit machine-readable JSON report}';

    protected $description = 'Diagnostik pra-terbang produksi (pre-flight) dengan keluaran tersensor.';

    public function handle(PreFlightDoctorService $doctor): int
    {
        $strict = (bool) $this->option('strict');
        $report = $doctor->run($strict);

        if ((bool) $this->option('json')) {
            $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            $this->output->writeln($json, OutputInterface::OUTPUT_RAW);
        } else {
            $this->renderTextReport($report);
        }

        if ($report['status'] === 'failed' || ($strict && $report['status'] === 'warning')) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  array{
     *     status: string,
     *     strict: bool,
     *     summary: array{ok: int, warning: int, failed: int, total: int},
     *     checks: list<array{code: string, category: string, status: string, message: string, hint: string}>
     * }  $report
     */
    private function renderTextReport(array $report): void
    {
        $this->line(sprintf('ERP Doctor (strict: %s)', $report['strict'] ? 'yes' : 'no'));

        foreach ($report['checks'] as $check) {
            $label = match ($check['status']) {
                'ok' => 'OK',
                'warning' => 'WARN',
                default => 'FAIL',
            };

            $this->line(sprintf('[%s] %s (%s): %s', $label, $check['code'], $check['category'], $check['message']));

            if ($check['hint'] !== '') {
                $this->line('  Hint: ' . $check['hint']);
            }
        }

        $this->line(sprintf(
            'Summary: %d ok, %d warning, %d failed, %d total. Status: %s',
            $report['summary']['ok'],
            $report['summary']['warning'],
            $report['summary']['failed'],
            $report['summary']['total'],
            $report['status'],
        ));
    }
}

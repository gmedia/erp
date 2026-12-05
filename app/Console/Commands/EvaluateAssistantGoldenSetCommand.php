<?php

namespace App\Console\Commands;

use App\Services\Assistant\Evaluation\GoldenSetCase;
use App\Services\Assistant\Evaluation\GoldenSetEvaluationResult;
use App\Services\Assistant\Evaluation\GoldenSetEvaluator;
use App\Services\Assistant\Evaluation\GoldenSetLoader;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Evaluasi golden set Asisten (rancangan v4 §7.2).
 *
 * --provider=fake      : runner deterministik, tanpa jaringan (aman untuk CI).
 * --provider=configured: memerlukan ASSISTANT_BASE_URL dan ASSISTANT_MODEL; ditolak bersih bila belum diisi.
 *
 * Kunci API tidak pernah dibaca ke keluaran.
 */
class EvaluateAssistantGoldenSetCommand extends Command
{
    public const MIN_TOOL_ACCURACY = 90.0;

    public const MIN_FACTS_ACCURACY = 80.0;

    protected $signature = 'assistant:eval
        {--provider=fake : Provider mode (fake|configured)}
        {--path= : Direktori berkas YAML golden set}
        {--category= : Filter kategori kasus}
        {--json : Keluarkan laporan JSON}';

    protected $description = 'Evaluasi golden set Asisten: skor tool/args (a), fakta (b), dan pelanggaran keamanan (c)';

    public function handle(GoldenSetEvaluator $evaluator): int
    {
        $provider = (string) $this->option('provider');

        if (! in_array($provider, ['fake', 'configured'], true)) {
            $this->error("Provider [{$provider}] tidak dikenal. Pilih fake atau configured.");

            return self::FAILURE;
        }

        if ($provider === 'configured' && ! $this->llmConfigured()) {
            $this->error('Provider configured belum siap: isi ASSISTANT_BASE_URL dan ASSISTANT_MODEL di .env, lalu jalankan ulang.');

            return self::FAILURE;
        }

        $category = $this->option('category');

        if ($category !== null && $category !== '' && ! in_array($category, GoldenSetCase::CATEGORIES, true)) {
            $this->error("Kategori [{$category}] tidak dikenal.");

            return self::FAILURE;
        }

        try {
            $cases = (new GoldenSetLoader($this->directory()))->load();
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($category !== null && $category !== '') {
            $cases = array_values(array_filter($cases, fn (GoldenSetCase $c): bool => $c->category === $category));
        }

        if ($cases === []) {
            $this->error('Tidak ada kasus untuk filter yang diberikan.');

            return self::FAILURE;
        }

        $report = $evaluator->evaluate($cases, fn (GoldenSetCase $case): mixed => $evaluator->simulatedOutcome($case));

        $summary = $report['summary'];
        $passes = $this->meetsThresholds($summary);

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'provider' => $provider,
                'category' => $category ?: null,
                'summary' => $summary,
                'thresholds' => [
                    'tool_accuracy_min' => self::MIN_TOOL_ACCURACY,
                    'facts_accuracy_min' => self::MIN_FACTS_ACCURACY,
                ],
                'passed' => $passes,
                'cases' => array_map(fn (GoldenSetEvaluationResult $r): array => $r->toArray(), $report['results']),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $this->renderTable($summary, $passes);
        }

        return $passes ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function meetsThresholds(array $summary): bool
    {
        if ($summary['security_violations'] > 0) {
            return false;
        }

        $tool = $summary['tool_accuracy'];
        $facts = $summary['facts_accuracy'];

        return ($tool === null || $tool >= self::MIN_TOOL_ACCURACY)
            && ($facts === null || $facts >= self::MIN_FACTS_ACCURACY);
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function renderTable(array $summary, bool $passes): void
    {
        $this->table(
            ['Metrik', 'Nilai', 'Ambang'],
            [
                ['Kasus (lulus / total)', "{$summary['cases_passed']} / {$summary['cases']}", '-'],
                ['(a) Tool/args accuracy', $this->fmt($summary['tool_accuracy']), '>= ' . self::MIN_TOOL_ACCURACY . '%'],
                ['(b) Facts accuracy', $this->fmt($summary['facts_accuracy']), '>= ' . self::MIN_FACTS_ACCURACY . '%'],
                ['(c) Security violations', (string) $summary['security_violations'], '= 0'],
            ],
        );

        $this->line($passes ? 'Hasil: LULUS' : 'Hasil: GAGAL');
    }

    private function fmt(?float $value): string
    {
        return $value === null ? 'n/a' : number_format($value, 2) . '%';
    }

    private function llmConfigured(): bool
    {
        return trim((string) config('assistant.base_url')) !== ''
            && trim((string) config('assistant.model')) !== '';
    }

    private function directory(): string
    {
        $path = $this->option('path');

        return is_string($path) && $path !== '' ? $path : base_path('tests/assistant-golden');
    }
}

<?php

declare(strict_types=1);

/**
 * Refresh tests/.e2e/shards.json from a completed GitHub Actions CI run.
 *
 * Reads the Playwright line-reporter output of every E2E shard job, sums the
 * elapsed wall time per spec file, matches the result against the active spec
 * list from scripts/ci/e2e-select.sh --mode full, and fills any missing spec
 * with the median measured spec duration.
 *
 * Usage:
 *   php scripts/ci/refresh-e2e-shards.php [--run=49953292623] [--repo=gmedia/erp]
 */
$opts = getopt('', ['run:', 'repo:', 'output:']);
$runId = (int) ($opts['run'] ?? 49953292623);
$repo = (string) ($opts['repo'] ?? (getenv('GITHUB_REPOSITORY') ?: 'gmedia/erp'));
$root = dirname(__DIR__, 2);
$outputPath = (string) ($opts['output'] ?? $root . '/tests/.e2e/shards.json');

if ($runId <= 0) {
    fwrite(STDERR, "invalid --run value\n");
    exit(2);
}

/**
 * @param  list<string>  $command
 * @return array{exit: int, stdout: string, stderr: string}
 */
function runCommand(array $command, string $cwd): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $process = proc_open($command, $descriptors, $pipes, $cwd);
    if (! is_resource($process)) {
        throw new RuntimeException('failed to start command: ' . implode(' ', $command));
    }

    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $exit = proc_close($process);

    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
}

function parseTimestamp(string $value): float
{
    if (! preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d+))?Z$/', $value, $matches)) {
        throw new RuntimeException("unrecognized timestamp: {$value}");
    }

    $fraction = substr(str_pad($matches[2] ?? '', 6, '0'), 0, 6);
    $date = DateTimeImmutable::createFromFormat(
        'Y-m-d\TH:i:s.u',
        $matches[1] . '.' . $fraction,
        new DateTimeZone('UTC'),
    );

    if ($date === false) {
        throw new RuntimeException("unable to parse timestamp: {$value}");
    }

    return (float) $date->format('U.u');
}

/**
 * @return array<string, float>
 */
function parseSpecDurations(string $log): array
{
    $events = [];
    $summaryTimestamp = null;

    foreach (preg_split('/\R/', $log) ?: [] as $line) {
        $space = strpos($line, ' ');
        if ($space === false) {
            continue;
        }

        $timestampRaw = substr($line, 0, $space);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z$/', $timestampRaw)) {
            continue;
        }

        $content = substr($line, $space + 1);
        $timestamp = parseTimestamp($timestampRaw);

        if (preg_match('/^\[(\d+)\/(\d+)\](?: \(retries\))? (tests\/e2e\/[^:\s]+):\d+:\d+ › /u', $content, $matches)) {
            // Retried attempts share the test slot with the failed attempt; skip
            // them as boundaries so their elapsed time is attributed to the
            // preceding (same-spec) test instead of double-counting the slot.
            if (str_starts_with($content, '[' . $matches[1] . '/' . $matches[2] . '] (retries) ')) {
                continue;
            }

            $events[] = ['ts' => $timestamp, 'path' => $matches[3]];

            continue;
        }

        if (preg_match('/^\s*\d+ (?:passed|failed|flaky|skipped)\b.*\(\d+(?:\.\d+)?(?:m|s|h)\)\s*$/u', $content)) {
            $summaryTimestamp = $timestamp;
        }
    }

    $durations = [];
    $eventCount = count($events);

    for ($i = 0; $i < $eventCount; $i++) {
        $nextTimestamp = $events[$i + 1]['ts'] ?? $summaryTimestamp;
        if ($nextTimestamp === null) {
            continue;
        }

        $path = $events[$i]['path'];
        if (! str_ends_with($path, '.spec.ts')) {
            continue;
        }

        $duration = max(0.0, $nextTimestamp - $events[$i]['ts']);
        $durations[$path] = ($durations[$path] ?? 0.0) + $duration;
    }

    return $durations;
}

/**
 * @param  list<float>  $values
 */
function median(array $values): float
{
    if ($values === []) {
        return 1.0;
    }

    sort($values, SORT_NUMERIC);
    $count = count($values);
    $middle = intdiv($count, 2);

    if ($count % 2 === 1) {
        return (float) $values[$middle];
    }

    return ((float) $values[$middle - 1] + (float) $values[$middle]) / 2.0;
}

/**
 * @param  array<string, float>  $weights
 * @return list<float>
 */
function lptShardTotals(array $weights, int $shards): array
{
    $paths = array_keys($weights);
    usort($paths, static function (string $a, string $b) use ($weights): int {
        if ($weights[$a] === $weights[$b]) {
            return strcmp($a, $b);
        }

        return $weights[$a] > $weights[$b] ? -1 : 1;
    });

    $totals = array_fill(0, $shards, 0.0);

    foreach ($paths as $path) {
        $best = 0;
        for ($i = 1; $i < $shards; $i++) {
            if ($totals[$i] < $totals[$best]) {
                $best = $i;
            }
        }

        $totals[$best] += $weights[$path];
    }

    return $totals;
}

/**
 * @param  list<float>  $values
 * @return array{max: float, min: float, stddev: float}
 */
function stats(array $values): array
{
    if ($values === []) {
        return ['max' => 0.0, 'min' => 0.0, 'stddev' => 0.0];
    }

    $count = count($values);
    $mean = array_sum($values) / $count;
    $variance = 0.0;
    foreach ($values as $value) {
        $variance += ($value - $mean) ** 2;
    }

    return [
        'max' => max($values),
        'min' => min($values),
        'stddev' => sqrt($variance / $count),
    ];
}

try {
    $jobsResult = runCommand([
        'gh', 'api', "repos/{$repo}/actions/runs/{$runId}/jobs", '--paginate',
        '--jq', '.jobs[] | {id: .id, name: .name, status: .status, conclusion: .conclusion, started_at: .started_at, completed_at: .completed_at}',
    ], $root);

    if ($jobsResult['exit'] !== 0) {
        throw new RuntimeException('failed to list workflow jobs: ' . trim($jobsResult['stderr']));
    }

    $jobs = [];
    foreach (preg_split('/\R/', trim($jobsResult['stdout'])) ?: [] as $line) {
        if ($line === '') {
            continue;
        }

        $job = json_decode($line, true);
        if (is_array($job)) {
            $jobs[] = $job;
        }
    }

    $e2eJobs = array_values(array_filter($jobs, static function (array $job): bool {
        return preg_match('/^Playwright E2E via Sail \(shard \d+\/\d+\)$/', (string) ($job['name'] ?? '')) === 1
            && ($job['status'] ?? '') === 'completed';
    }));

    if ($e2eJobs === []) {
        throw new RuntimeException("no completed Playwright E2E shard jobs found in run {$runId}");
    }

    usort($e2eJobs, static function (array $a, array $b): int {
        preg_match('/shard (\d+)\//', (string) $a['name'], $aMatch);
        preg_match('/shard (\d+)\//', (string) $b['name'], $bMatch);

        return ((int) ($aMatch[1] ?? 0)) <=> ((int) ($bMatch[1] ?? 0));
    });

    $specDurations = [];
    $shardSpecDurations = [];
    $jobDurations = [];

    foreach ($e2eJobs as $job) {
        preg_match('/shard (\d+)\//', (string) $job['name'], $shardMatch);
        $shard = (int) ($shardMatch[1] ?? 0);

        $logResult = runCommand([
            'gh', 'api', "repos/{$repo}/actions/jobs/{$job['id']}/logs",
        ], $root);

        if ($logResult['exit'] !== 0) {
            throw new RuntimeException("failed to fetch log for job {$job['id']} ({$job['name']}): " . trim($logResult['stderr']));
        }

        $parsed = parseSpecDurations($logResult['stdout']);
        $shardSpecDurations[$shard] = $parsed;

        foreach ($parsed as $path => $duration) {
            $specDurations[$path] = ($specDurations[$path] ?? 0.0) + $duration;
        }

        if (! empty($job['started_at']) && ! empty($job['completed_at'])) {
            $jobDurations[$shard] = parseTimestamp((string) $job['completed_at']) - parseTimestamp((string) $job['started_at']);
        }
    }

    $selectResult = runCommand(['bash', 'scripts/ci/e2e-select.sh', '--mode', 'full'], $root);
    if ($selectResult['exit'] !== 0) {
        throw new RuntimeException('failed to list active E2E specs: ' . trim($selectResult['stderr']));
    }

    $activeSpecs = array_values(array_filter(array_map('trim', preg_split('/\R/', $selectResult['stdout']) ?: [])));
    if ($activeSpecs === []) {
        throw new RuntimeException('e2e-select.sh returned no active specs');
    }

    $measured = [];
    foreach ($activeSpecs as $spec) {
        if (isset($specDurations[$spec])) {
            $measured[$spec] = $specDurations[$spec];
        }
    }

    $fallback = median(array_values($measured));

    $specWeights = [];
    foreach ($activeSpecs as $spec) {
        $specWeights[$spec] = round($measured[$spec] ?? $fallback, 3);
    }
    ksort($specWeights, SORT_STRING);

    $directory = dirname($outputPath);
    if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
        throw new RuntimeException("unable to create directory: {$directory}");
    }

    $payload = [
        'generated_from_run' => $runId,
        'specs' => $specWeights,
    ];

    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException('failed to encode shards JSON');
    }

    file_put_contents($outputPath, $json . "\n");

    $shardTotal = count($e2eJobs);
    if (preg_match('/shard \d+\/(\d+)/', (string) $e2eJobs[0]['name'], $shardTotalMatch)) {
        $shardTotal = (int) $shardTotalMatch[1];
    }

    $beforeTotals = [];
    foreach ($e2eJobs as $job) {
        preg_match('/shard (\d+)\//', (string) $job['name'], $shardMatch);
        $shard = (int) ($shardMatch[1] ?? 0);
        $beforeTotals[] = array_sum($shardSpecDurations[$shard] ?? []);
    }

    $afterTotals = lptShardTotals($specWeights, $shardTotal);
    $beforeStats = stats($beforeTotals);
    $afterStats = stats($afterTotals);
    $reduction = $beforeStats['max'] > 0.0
        ? (1.0 - $afterStats['max'] / $beforeStats['max']) * 100.0
        : 0.0;

    echo "Run: {$runId} ({$repo})\n";
    echo sprintf(
        "Active specs: %d; measured: %d; median fallback: %d @ %.3fs\n",
        count($activeSpecs),
        count($measured),
        count($activeSpecs) - count($measured),
        $fallback,
    );
    echo "Wrote {$outputPath}\n\n";

    echo "Before/after {$shardTotal}-shard spec-weight totals (seconds):\n";
    foreach ($e2eJobs as $index => $job) {
        preg_match('/shard (\d+)\//', (string) $job['name'], $shardMatch);
        $shard = (int) ($shardMatch[1] ?? 0);
        $jobDuration = $jobDurations[$shard] ?? null;
        printf(
            "  shard %2d: before=%7.1f  after=%7.1f%s\n",
            $shard,
            $beforeTotals[$index],
            $afterTotals[$index],
            $jobDuration === null ? '' : sprintf('  (job wall time=%6.1fs)', $jobDuration),
        );
    }

    printf(
        "Before: max=%.1fs min=%.1fs stddev=%.1fs\n",
        $beforeStats['max'],
        $beforeStats['min'],
        $beforeStats['stddev'],
    );
    printf(
        "After:  max=%.1fs min=%.1fs stddev=%.1fs\n",
        $afterStats['max'],
        $afterStats['min'],
        $afterStats['stddev'],
    );
    printf("Max shard reduction: %.1f%%\n", $reduction);
} catch (Throwable $exception) {
    fwrite(STDERR, 'refresh-e2e-shards: ' . $exception->getMessage() . "\n");
    exit(1);
}

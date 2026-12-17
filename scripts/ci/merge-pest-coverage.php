<?php

declare(strict_types=1);

/**
 * Gabungkan coverage Pest per shard (format --coverage-php) menjadi satu coverage.xml (Clover)
 * untuk SonarCloud. Dipakai job `pest-sonar` di .github/workflows/tests.yml.
 *
 * Usage: php scripts/ci/merge-pest-coverage.php <output.xml> <shard1.cov> [shard2.cov ...]
 */

require __DIR__ . '/../../vendor/autoload.php';

use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Report\Clover;

if ($argc < 3) {
    fwrite(STDERR, "usage: php merge-pest-coverage.php <output.xml> <shard.cov> [...]\n");
    exit(2);
}

$output = $argv[1];
$inputs = array_slice($argv, 2);

$merged = null;

foreach ($inputs as $file) {
    if (! is_file($file)) {
        fwrite(STDERR, "missing coverage file: {$file}\n");
        exit(1);
    }

    /** @var CodeCoverage $coverage */
    $coverage = require $file;

    if ($merged === null) {
        $merged = $coverage;

        continue;
    }

    $merged->merge($coverage);
    unset($coverage);
    gc_collect_cycles();
}

if ($merged === null) {
    fwrite(STDERR, "no coverage input\n");
    exit(1);
}

$merged->cacheStaticAnalysis(sys_get_temp_dir() . '/pest-coverage-cache');

(new Clover)->process($merged, $output);

echo 'merged ' . count($inputs) . " shard(s) into {$output}\n";

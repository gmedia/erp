<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects

/**
 * Independent verifier for signed worker test attestations (issue #1580).
 *
 * Standalone PHP 8.4 CLI script with zero Composer dependencies so the `changes`
 * job can run it right after setup-php without `composer install`.
 *
 * Modes:
 *   --verify
 *       Verify attestation.json + attestation.sig + the six main-drift invariants
 *       and coverage sufficiency using $BASE_SHA's affected-tests.php and
 *       e2e-select.sh. Always exits 0 with attested=true|false (graceful fallback).
 *   --sanitize-coverage
 *       Zero-secret coverage.xml.gz verifier for the `pest-sonar` job: caps size,
 *       checks SHA-256, stream-decompresses with a 50 MB cap, rejects DOCTYPE/
 *       ENTITY/xml-stylesheet/xi:include, validates app/*.php paths via XMLReader
 *       (LIBXML_NONET), and checks the project statement count.
 *   --self-test
 *       Comprehensive adversarial test suite in temporary git repositories.
 */
const ATTESTATION_SCHEMA_VERSION = 1;
const ATTESTATION_SCHEMA_VERSION_V2 = 2;
const ATTESTATION_MAX_JSON_BYTES = 65536;
const ATTESTATION_SIG_PATTERN = '/\A[0-9a-f]{64}\z/';
const ATTESTATION_KEY_PATTERN = '/\A[0-9a-f]{64}\z/i';
const ATTESTATION_HMAC_PREFIX = "erp-ci-attestation-v1\n";
const ATTESTATION_HMAC_PREFIX_V1 = "erp-ci-attestation-v1\n";
const ATTESTATION_HMAC_PREFIX_V2 = "erp-ci-attestation-v2\n";
const ATTESTATION_SHARD_RECEIPT_HMAC_PREFIX = "erp-ci-shard-receipt-v2\n";
const ATTESTATION_MAX_GZ_BYTES = 5 * 1024 * 1024;
const ATTESTATION_MAX_XML_BYTES = 50 * 1024 * 1024;
const ATTESTATION_MAX_AGE_PAST = 7200;
const ATTESTATION_MAX_AGE_FUTURE = 300;
const ATTESTATION_MAX_MAIN_DISTANCE = 15;
const ATTESTATION_MAX_MAIN_DISTANCE_V2 = 20;
const ATTESTATION_MAX_MAIN_DISTANCE_CORE_FULL = 5;
const ATTESTATION_GLOBAL_GUARD_GROUPS = [
    'architecture',
    'locale',
    'permissions',
    'route-permission-scan',
    'migrations',
    'demo-integrity',
    'sample-data-seeders',
    'sales-o2c-demo-seeder',
    'ulid',
    'uploads',
    'security',
    'exports',
    'export-number-format',
];
const ATTESTATION_MANDATORY_GROUPS = ATTESTATION_GLOBAL_GUARD_GROUPS;
// Closed allowlist for main-branch drift that may be tolerated when it is
// purely standalone infrastructure and cannot affect the attested PR.
const ATTESTATION_STANDALONE_INFRA_DRIFT_PATTERNS = [
    '#\Atests/performance/#',
    '#\A\.github/workflows/(?:dr-backup-restore|e2e-octane)\.yml\z#',
    '#\Adocker/compose/(?:docker-compose\.(?:prod|octane-ha)\.yml|nginx-prod\.conf|octane-lb\.conf)\z#',
    '#\Adocker-compose\.dist\.yml\z#',
    '#\A\.env\.production\.example\z#',
    '#\Ascripts/ops/#',
];
const ATTESTATION_QUALITY_CHECKS = [
    'duster_lint',
    'date_schemas',
    'composer_validate',
    'blade_formatter',
    'format_check',
    'lint',
    'phpstan',
    'types',
    'check_menu_icons',
    'check_raw_colors',
    'check_formatters',
    'check_backend_lang_keys',
    'check_filter_labels',
    'check_duplication',
    'check_data_migration_wording',
    'frontend_unit',
    'npm_build',
];

/**
 * @param  array<string, mixed>  $env
 * @return list<string> 32-byte binary keys
 */
function attestationValidKeys(array $env): array
{
    $keys = [];
    foreach (['CI_ATTESTATION_HMAC_SECRET', 'CI_ATTESTATION_HMAC_SECRET_PREV'] as $name) {
        $value = $env[$name] ?? null;
        if (! is_string($value) || preg_match(ATTESTATION_KEY_PATTERN, $value) !== 1) {
            continue;
        }
        $binary = hex2bin($value);
        if ($binary !== false && strlen($binary) === 32) {
            $keys[] = $binary;
        }
    }

    return $keys;
}

function attestationFail(string $reason, ?string $attestTier = null, bool $androidNativeNeeded = false): array
{
    return [
        'attested' => false,
        'reason' => $reason,
        'coverage_xml_sha256' => null,
        'coverage_gz_sha256' => null,
        'coverage_statements_total' => null,
        'attest_tier' => $attestTier,
        'attest_android_native_needed' => $androidNativeNeeded,
    ];
}

function attestationOk(string $xmlSha, string $gzSha, ?int $statements, ?string $attestTier = null, bool $androidNativeNeeded = false): array
{
    return [
        'attested' => true,
        'reason' => 'ok',
        'coverage_xml_sha256' => $xmlSha,
        'coverage_gz_sha256' => $gzSha,
        'coverage_statements_total' => $statements,
        'attest_tier' => $attestTier,
        'attest_android_native_needed' => $androidNativeNeeded,
    ];
}

/**
 * @param  list<string>  $command
 * @return array{code:int,out:string,err:string}
 */
function runProcess(array $command, ?string $cwd = null, ?string $stdin = null): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($command, $descriptors, $pipes, $cwd);
    if (! is_resource($process)) {
        return ['code' => -1, 'out' => '', 'err' => 'proc_open failed'];
    }
    if ($stdin !== null && $stdin !== '') {
        fwrite($pipes[0], $stdin);
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = '';
    $err = '';
    while (true) {
        $read = [];
        if (! feof($pipes[1])) {
            $read[] = $pipes[1];
        }
        if (! feof($pipes[2])) {
            $read[] = $pipes[2];
        }
        if ($read === []) {
            break;
        }
        $write = null;
        $except = null;
        $selected = @stream_select($read, $write, $except, 1);
        if ($selected === false) {
            break;
        }
        foreach ($read as $stream) {
            $chunk = fread($stream, 65536);
            if ($chunk === false || $chunk === '') {
                continue;
            }
            if ($stream === $pipes[1]) {
                $out .= $chunk;
            } else {
                $err .= $chunk;
            }
        }
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);

    return ['code' => $code, 'out' => $out, 'err' => $err];
}

/**
 * @param  list<string>  $args
 * @return array{code:int,out:string,err:string}
 */
function gitRun(string $workspace, array $args): array
{
    return runProcess(array_merge(['git', '-C', $workspace], $args));
}

/**
 * @param  list<string>  $args
 */
function gitTrim(string $workspace, array $args): ?string
{
    $result = gitRun($workspace, $args);

    return $result['code'] === 0 ? trim($result['out']) : null;
}

/**
 * @param  list<string>  $args
 */
function gitRaw(string $workspace, array $args): ?string
{
    $result = gitRun($workspace, $args);

    return $result['code'] === 0 ? $result['out'] : null;
}

/**
 * @return list<string>|null
 */
function gitDiffFiles(string $workspace, string $from, string $to, bool $noRenames = true): ?array
{
    $args = ['diff', '--name-only'];
    if ($noRenames) {
        $args[] = '--no-renames';
    }
    $args[] = $from . '..' . $to;
    $result = gitRun($workspace, $args);
    if ($result['code'] !== 0) {
        return null;
    }
    $files = [];
    foreach (preg_split('/\R/', $result['out']) ?: [] as $line) {
        $line = trim($line);
        if ($line !== '') {
            $files[] = $line;
        }
    }

    return array_values(array_unique($files));
}

/**
 * @return array<mixed>
 */
function canonicalJsonSort(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }
    if (array_is_list($value)) {
        return array_map('canonicalJsonSort', $value);
    }
    ksort($value);
    foreach ($value as $key => $item) {
        $value[$key] = canonicalJsonSort($item);
    }

    return $value;
}

function canonicalJsonEncode(mixed $value, bool $unicode = true): string
{
    $flags = JSON_UNESCAPED_SLASHES | ($unicode ? JSON_UNESCAPED_UNICODE : 0);

    return (string) json_encode(canonicalJsonSort($value), $flags);
}

/**
 * @param  list<string>  $keys  binary 32-byte keys
 */
function shardReceiptSignature(array $receipt, array $keys): string
{
    unset($receipt['signature'], $receipt['hmac'], $receipt['sig']);
    $json = canonicalJsonEncode($receipt, true);
    $signature = '';
    foreach ($keys as $key) {
        $signature = hash_hmac('sha256', ATTESTATION_SHARD_RECEIPT_HMAC_PREFIX . $json, $key);
    }

    return $signature;
}

/**
 * @param  list<string>  $keys
 */
function verifyShardReceiptSignature(array $receipt, array $keys): bool
{
    $signature = $receipt['signature'] ?? $receipt['hmac'] ?? $receipt['sig'] ?? null;
    if (! is_string($signature) || preg_match(ATTESTATION_SIG_PATTERN, $signature) !== 1) {
        return false;
    }
    $unsigned = $receipt;
    unset($unsigned['signature'], $unsigned['hmac'], $unsigned['sig']);
    $sorted = canonicalJsonSort($unsigned);
    $candidates = [];
    foreach ([$sorted, $unsigned] as $value) {
        foreach ([JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES, 0] as $flags) {
            $encoded = json_encode($value, $flags);
            if (is_string($encoded)) {
                $candidates[$encoded] = true;
            }
        }
    }
    foreach (array_keys($candidates) as $candidate) {
        foreach ($keys as $key) {
            $expected = hash_hmac('sha256', ATTESTATION_SHARD_RECEIPT_HMAC_PREFIX . $candidate, $key);
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }
    }

    return false;
}

function countTestFiles(string $workspace): int
{
    $count = 0;
    foreach (['tests/Feature', 'tests/Unit'] as $relative) {
        $dir = rtrim($workspace, '/') . '/' . $relative;
        if (! is_dir($dir)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), 'Test.php')) {
                $count++;
            }
        }
    }

    return $count;
}

/**
 * @return array{pest:int,e2e:int}|null
 */
function loadShardConfig(string $workspace): ?array
{
    $path = rtrim($workspace, '/') . '/.github/ci/shards.config.json';
    if (! is_file($path) || is_link($path)) {
        return null;
    }
    $raw = file_get_contents($path);
    if ($raw === false) {
        return null;
    }
    try {
        $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return null;
    }
    if (! is_array($data)) {
        return null;
    }
    $pest = $data['pest'] ?? null;
    $e2e = $data['e2e'] ?? null;
    if (! is_int($pest) || $pest < 1 || ! is_int($e2e) || $e2e < 1) {
        return null;
    }

    return ['pest' => $pest, 'e2e' => $e2e];
}

function isIntList(mixed $value, ?array $expected = null): bool
{
    if (! is_array($value) || ! array_is_list($value)) {
        return false;
    }
    foreach ($value as $item) {
        if (! is_int($item)) {
            return false;
        }
    }

    return $expected === null || $value === $expected;
}

/**
 * @return list<array{status:string,path:string}>|null
 */
function gitDiffNameStatus(string $workspace, string $from, string $to): ?array
{
    $result = gitRun($workspace, ['diff', '--name-status', '--no-renames', '-z', $from . '..' . $to]);
    if ($result['code'] !== 0) {
        return null;
    }
    $parts = explode("\0", $result['out']);
    $entries = [];
    $count = count($parts);
    for ($i = 0; $i + 1 < $count; $i += 2) {
        $status = trim($parts[$i]);
        $path = $parts[$i + 1];
        if ($status === '' || $path === '') {
            continue;
        }
        if (str_starts_with($status, 'R') || str_starts_with($status, 'C')) {
            return null;
        }
        $entries[] = ['status' => $status, 'path' => $path];
    }

    return $entries;
}

/**
 * @return list<array{old:string,new:string,status:string,path:string}>|null
 */
function gitDiffRawModes(string $workspace, string $from, string $to): ?array
{
    $result = gitRun($workspace, ['diff', '--raw', '--no-renames', '-z', $from . '..' . $to]);
    if ($result['code'] !== 0) {
        return null;
    }
    $parts = explode("\0", $result['out']);
    $entries = [];
    $count = count($parts);
    for ($i = 0; $i + 1 < $count; $i += 2) {
        $meta = trim($parts[$i]);
        $path = $parts[$i + 1];
        if (! str_starts_with($meta, ':') || $path === '') {
            continue;
        }
        $fields = preg_split('/\s+/', $meta) ?: [];
        $oldMode = ltrim($fields[0] ?? '', ':');
        $newMode = $fields[1] ?? '';
        $status = $fields[4] ?? '';
        $entries[] = ['old' => $oldMode, 'new' => $newMode, 'status' => $status, 'path' => $path];
    }

    return $entries;
}

function readNoteFile(string $workspace, string $noteDir, string $headSha, string $name): ?string
{
    if ($noteDir !== '') {
        $path = rtrim($noteDir, '/') . '/' . $name;
        if (! is_file($path) || is_link($path)) {
            return null;
        }
        $content = file_get_contents($path);

        return $content === false ? null : $content;
    }
    $ref = 'refs/notes/ci-attest/' . $headSha;

    return gitRaw($workspace, ['show', $ref . ':' . $name]);
}

function makeTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . getmypid() . '-' . bin2hex(random_bytes(4));
    if (! mkdir($dir, 0700, true) && ! is_dir($dir)) {
        throw new RuntimeException('cannot create temp dir: ' . $dir);
    }

    return $dir;
}

function removeDir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $file) {
        $path = $file->getPathname();
        if ($file->isDir() && ! $file->isLink()) {
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

function extractBaseScript(string $workspace, string $baseSha, string $path, string $tmpDir): ?string
{
    $content = gitRaw($workspace, ['show', $baseSha . ':' . $path]);
    if ($content === null || $content === '') {
        return null;
    }
    $target = $tmpDir . '/' . str_replace('/', '_', $path);
    if (file_put_contents($target, $content) === false) {
        return null;
    }
    @chmod($target, 0700);

    return $target;
}

/**
 * @param  list<array{status:string,path:string}>  $entries
 * @return array{full_pest:bool,full_e2e:bool,tier:?string,attest_tier:?string,e2e_mode:?string,attest_e2e_mode:?string,mobile_needed:bool,android_native_needed:bool,pest_groups:list<string>,e2e_dirs:list<string>,e2e_smoke_specs:list<string>}|null
 */
function runAffectedMapper(string $workspace, string $mapperScript, array $entries, string $tmpDir, string $tag, string $gitRef, string $baseRef): ?array
{
    $files = array_map(static fn (array $entry): string => $entry['path'], $entries);
    $listFile = $tmpDir . '/changed-' . $tag . '.txt';
    $statusFile = $tmpDir . '/status-' . $tag . '.txt';
    if (file_put_contents($listFile, $files === [] ? '' : implode("\n", $files) . "\n") === false) {
        return null;
    }
    $statusLines = [];
    foreach ($entries as $entry) {
        $statusLines[] = $entry['status'] . "\t" . $entry['path'];
    }
    if (file_put_contents($statusFile, $statusLines === [] ? '' : implode("\n", $statusLines) . "\n") === false) {
        return null;
    }
    $result = runProcess([
        'php',
        $mapperScript,
        '--files',
        $listFile,
        '--name-status',
        $statusFile,
        '--git-ref',
        $gitRef,
        '--base-ref',
        $baseRef,
        '--repo',
        $workspace,
    ]);
    if ($result['code'] !== 0) {
        return null;
    }
    try {
        $json = json_decode($result['out'], true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return null;
    }
    if (! is_array($json)) {
        return null;
    }
    if ($entries !== [] && (! array_key_exists('full_pest', $json) || ! array_key_exists('full_e2e', $json))) {
        return null;
    }
    $tier = isset($json['tier']) && is_string($json['tier']) ? $json['tier'] : null;
    $attestTier = isset($json['attest_tier']) && is_string($json['attest_tier'])
        ? $json['attest_tier']
        : match ($tier) {
            'module' => 'module',
            'docs' => 'none',
            default => 'core_full',
        };
    $e2eMode = isset($json['e2e_mode']) && is_string($json['e2e_mode']) ? $json['e2e_mode'] : null;
    $attestE2eMode = isset($json['attest_e2e_mode']) && is_string($json['attest_e2e_mode'])
        ? $json['attest_e2e_mode']
        : $e2eMode;

    return [
        'full_pest' => (bool) ($json['full_pest'] ?? false),
        'full_e2e' => (bool) ($json['full_e2e'] ?? false),
        'tier' => $tier,
        'attest_tier' => $attestTier,
        'e2e_mode' => $e2eMode,
        'attest_e2e_mode' => $attestE2eMode,
        'mobile_needed' => (bool) ($json['mobile_needed'] ?? false),
        'android_native_needed' => array_key_exists('android_native_needed', $json) ? (bool) $json['android_native_needed'] : true,
        'pest_groups' => is_array($json['pest_groups'] ?? null) ? array_values(array_map('strval', $json['pest_groups'])) : [],
        'e2e_dirs' => is_array($json['e2e_dirs'] ?? null) ? array_values(array_map('strval', $json['e2e_dirs'])) : [],
        'e2e_smoke_specs' => is_array($json['e2e_smoke_specs'] ?? null) ? array_values(array_map('strval', $json['e2e_smoke_specs'])) : [],
    ];
}

/**
 * @param  list<string>  $patterns
 */
function attestationMatchesAnyPattern(string $path, array $patterns): bool
{
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $path) === 1) {
            return true;
        }
    }

    return false;
}

/**
 * @param  list<array{status:string,path:string}>  $mainDiff
 * @param  array<string, mixed>  $mainMapper
 */
function attestationStandaloneInfraDriftAllowed(
    string $workspace,
    string $mapperScript,
    array $mainDiff,
    array $mainMapper,
    string $baseSha,
    string $mergeBaseSha,
    string $tmpDir,
): bool {
    if ($mainMapper['full_pest'] !== false
        || $mainMapper['full_e2e'] !== false
        || $mainMapper['mobile_needed'] !== false
        || $mainMapper['android_native_needed'] !== false) {
        return false;
    }
    foreach ($mainDiff as $index => $entry) {
        $path = (string) $entry['path'];
        if (attestationMatchesAnyPattern($path, ATTESTATION_STANDALONE_INFRA_DRIFT_PATTERNS)) {
            continue;
        }
        $single = runAffectedMapper(
            $workspace,
            $mapperScript,
            [$entry],
            $tmpDir,
            'main-file-' . $index,
            $baseSha,
            $mergeBaseSha,
        );
        if ($single === null) {
            return false;
        }
        if (! in_array($single['attest_tier'], ['none', 'module', 'core_additive'], true)) {
            return false;
        }
    }

    return true;
}

/**
 * @param  list<string>  $dirs
 * @return list<string>|null
 */
function runE2eSelectMode(string $workspace, string $selectScript, string $mode, array $dirs = []): ?array
{
    if ($mode === 'selective') {
        if ($dirs === []) {
            return null;
        }
        foreach ($dirs as $dir) {
            if (preg_match('/\A[a-z0-9-]+\z/', $dir) !== 1) {
                return null;
            }
        }
        $command = ['bash', $selectScript, '--root', $workspace, '--mode', 'selective', '--dirs', implode(' ', $dirs)];
    } elseif ($mode === 'full') {
        $command = ['bash', $selectScript, '--root', $workspace, '--mode', 'full'];
    } else {
        return null;
    }
    $result = runProcess($command);
    if ($result['code'] !== 0) {
        return null;
    }
    $specs = [];
    foreach (preg_split('/\R/', $result['out']) ?: [] as $line) {
        $line = trim($line);
        if ($line !== '') {
            $specs[] = $line;
        }
    }

    return array_values(array_unique($specs));
}

/**
 * @param  list<string>  $dirs
 * @return list<string>|null
 */
function runE2eSelect(string $workspace, string $selectScript, array $dirs): ?array
{
    return runE2eSelectMode($workspace, $selectScript, 'selective', $dirs);
}

function isStringList(mixed $value): bool
{
    if (! is_array($value) || ! array_is_list($value)) {
        return false;
    }
    foreach ($value as $item) {
        if (! is_string($item) || $item === '') {
            return false;
        }
    }

    return true;
}

/**
 * @param  array<string, mixed>  $payload
 * @param  array<string, mixed>  $gates
 * @return list<array<string, mixed>>
 */
function collectShardReceipts(array $payload, array $gates, string $kind): array
{
    $candidates = [];
    if (is_array($payload['shard_receipts'] ?? null)) {
        $candidates[] = $payload['shard_receipts'];
    }
    if (is_array($gates['pest']['shard_receipts'] ?? null)) {
        $candidates[] = $gates['pest']['shard_receipts'];
    }
    if (is_array($gates['e2e']['shard_receipts'] ?? null)) {
        $candidates[] = $gates['e2e']['shard_receipts'];
    }
    $receipts = [];
    $seen = [];
    foreach ($candidates as $list) {
        foreach ($list as $receipt) {
            if (! is_array($receipt) || ($receipt['kind'] ?? null) !== $kind) {
                continue;
            }
            $key = canonicalJsonEncode($receipt);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $receipts[] = $receipt;
        }
    }

    return $receipts;
}

/**
 * @param  list<array<string, mixed>>  $receipts
 * @param  list<string>  $keys
 * @param  array{repository:string,head_sha:string,tree_sha:string,merge_base_sha:string}  $expected
 * @return array{ok:bool,reason:string,sum_passed:int,union_specs:list<string>}
 */
function validateShardReceipts(array $receipts, string $kind, int $expectedShards, array $expected, array $keys): array
{
    $fail = static fn (string $reason): array => ['ok' => false, 'reason' => $reason, 'sum_passed' => 0, 'union_specs' => []];
    if (count($receipts) !== $expectedShards) {
        return $fail('shard_receipt_count');
    }
    $manifestSha = null;
    $shards = [];
    $sumPassed = 0;
    $unionSpecs = [];
    foreach ($receipts as $receipt) {
        if (($receipt['kind'] ?? null) !== $kind) {
            return $fail('shard_receipt_kind');
        }
        foreach (['repository', 'head_sha', 'tree_sha', 'merge_base_sha'] as $field) {
            if (($receipt[$field] ?? null) !== $expected[$field]) {
                return $fail('shard_receipt_field_mismatch');
            }
        }
        $shard = $receipt['shard'] ?? null;
        if (! is_int($shard) || $shard < 1 || $shard > $expectedShards) {
            return $fail('shard_receipt_shard');
        }
        if (array_key_exists('total_shards', $receipt) && $receipt['total_shards'] !== $expectedShards) {
            return $fail('shard_receipt_total_shards');
        }
        $receiptManifest = $receipt['shard_manifest_sha256'] ?? null;
        if (! is_string($receiptManifest) || preg_match('/\A[0-9a-f]{64}\z/', $receiptManifest) !== 1) {
            return $fail('shard_receipt_manifest');
        }
        if ($manifestSha === null) {
            $manifestSha = $receiptManifest;
        } elseif (! hash_equals($manifestSha, $receiptManifest)) {
            return $fail('shard_receipt_manifest_mismatch');
        }
        $passed = $receipt['tests_passed'] ?? null;
        $failed = $receipt['tests_failed'] ?? null;
        if (! is_int($passed) || $passed < 1 || ! is_int($failed) || $failed !== 0) {
            return $fail('shard_receipt_tests');
        }
        if (! verifyShardReceiptSignature($receipt, $keys)) {
            return $fail('shard_receipt_signature');
        }
        if ($kind === 'e2e') {
            $specs = $receipt['specs_executed'] ?? null;
            if (! isStringList($specs)) {
                return $fail('shard_receipt_specs');
            }
            foreach ($specs as $spec) {
                $unionSpecs[$spec] = true;
            }
        }
        $shards[] = $shard;
        $sumPassed += $passed;
    }
    sort($shards);
    if ($shards !== range(1, $expectedShards)) {
        return $fail('shard_receipt_shards');
    }
    $specsList = array_keys($unionSpecs);
    sort($specsList);

    return ['ok' => true, 'reason' => 'ok', 'sum_passed' => $sumPassed, 'union_specs' => $specsList];
}

function gitShowBlob(string $workspace, string $ref, string $path): ?string
{
    if ($ref === '' || $path === '') {
        return null;
    }

    return gitRaw($workspace, ['show', $ref . ':' . $path]);
}

/**
 * @return array<string, bool>
 */
function extractSchemaCreateTables(string $content): array
{
    $tables = [];
    if (preg_match_all('#Schema::create\s*\(\s*[\'"]([A-Za-z0-9_]+)[\'"]#', $content, $matches)) {
        foreach ($matches[1] as $table) {
            $tables[$table] = true;
        }
    }

    return $tables;
}

/**
 * @param  list<array{status:string,path:string}>  $entries
 * @return array<string, bool>
 */
function migrationTablesForDiff(string $workspace, string $endpointRef, array $entries): array
{
    $tables = [];
    foreach ($entries as $entry) {
        if ($entry['status'] === 'D' || preg_match('#^database/migrations/[^/]+\.php$#', $entry['path']) !== 1) {
            continue;
        }
        $content = gitShowBlob($workspace, $endpointRef, $entry['path']);
        if ($content === null) {
            continue;
        }
        $tables += extractSchemaCreateTables($content);
    }

    return $tables;
}

/**
 * @return list<string>
 */
function flattenLangKeys(mixed $value, string $prefix = ''): array
{
    if (! is_array($value)) {
        return $prefix === '' ? [] : [$prefix];
    }
    if ($value === []) {
        return $prefix === '' ? [] : [$prefix];
    }
    $keys = [];
    foreach ($value as $key => $item) {
        $next = $prefix === '' ? (string) $key : $prefix . '.' . $key;
        if (is_array($item) && $item !== []) {
            foreach (flattenLangKeys($item, $next) as $leaf) {
                $keys[] = $leaf;
            }
        } else {
            $keys[] = $next;
        }
    }

    return $keys;
}

/**
 * @return array<mixed>|null
 */
function decodeJsonBlob(?string $content): ?array
{
    if ($content === null || trim($content) === '') {
        return [];
    }
    try {
        $decoded = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return null;
    }

    return is_array($decoded) ? $decoded : null;
}

/**
 * @param  list<array{status:string,path:string}>  $entries
 * @return array<string, bool>
 */
function translationKeysForDiff(string $workspace, string $mergeBaseRef, string $endpointRef, array $entries): array
{
    $added = [];
    foreach ($entries as $entry) {
        if ($entry['status'] === 'D' || preg_match('#^lang/(?:en|id)(?:\.json|/[A-Za-z0-9_-]+\.json)$#', $entry['path']) !== 1) {
            continue;
        }
        $base = decodeJsonBlob(gitShowBlob($workspace, $mergeBaseRef, $entry['path']));
        $new = decodeJsonBlob(gitShowBlob($workspace, $endpointRef, $entry['path']));
        if ($base === null || $new === null) {
            continue;
        }
        $baseKeys = array_fill_keys(flattenLangKeys($base), true);
        foreach (flattenLangKeys($new) as $key) {
            if (! isset($baseKeys[$key])) {
                $added[$key] = true;
            }
        }
    }

    return $added;
}

/**
 * @param  list<array{status:string,path:string}>  $entries
 * @return array<string, bool>
 */
function spaRoutePathsForDiff(string $workspace, string $endpointRef, array $entries): array
{
    $paths = [];
    foreach ($entries as $entry) {
        if ($entry['status'] === 'D' || preg_match('#^resources/js/route-modules/modules/[a-z0-9-]+\.tsx$#', $entry['path']) !== 1) {
            continue;
        }
        $content = gitShowBlob($workspace, $endpointRef, $entry['path']);
        if ($content === null) {
            continue;
        }
        if (preg_match_all('#\bpath\s*:\s*[\'"]([^\'"]+)[\'"]#', $content, $matches)) {
            foreach ($matches[1] as $path) {
                $paths[$path] = true;
            }
        }
    }

    return $paths;
}

/**
 * @param  list<array{status:string,path:string}>  $entries
 * @return array<string, bool>
 */
function permissionMenuLiteralsForDiff(string $workspace, string $endpointRef, array $entries): array
{
    $literals = [];
    $reserved = ['name' => true, 'url' => true, 'display_name' => true, 'parent_id' => true, 'child' => true, 'children' => true];
    foreach ($entries as $entry) {
        if ($entry['status'] === 'D') {
            continue;
        }
        $isSeeder = preg_match('#^database/seeders/(?:permissions|menus)/[a-z0-9-]+\.php$#', $entry['path']) === 1;
        $isMigration = preg_match('#^database/migrations/[^/]+\.php$#', $entry['path']) === 1;
        if (! $isSeeder && ! $isMigration) {
            continue;
        }
        $content = gitShowBlob($workspace, $endpointRef, $entry['path']);
        if ($content === null) {
            continue;
        }
        if ($isMigration && (! str_contains($content, 'Permission::') || str_contains($content, 'Schema::'))) {
            continue;
        }
        if (preg_match_all('#[\'"]name[\'"]\s*=>\s*[\'"]([^\'"]+)[\'"]#', $content, $matches)) {
            foreach ($matches[1] as $literal) {
                $literals[$literal] = true;
            }
        }
        if (preg_match_all('#[\'"]url[\'"]\s*=>\s*[\'"]([^\'"]+)[\'"]#', $content, $matches)) {
            foreach ($matches[1] as $literal) {
                $literals[$literal] = true;
            }
        }
        if ($isMigration) {
            if (preg_match_all('#[\'"]([a-z][a-z0-9_]*(?:\.[a-z0-9_]+)*)[\'"]#', $content, $matches)) {
                foreach ($matches[1] as $literal) {
                    if (strlen($literal) >= 4 && ! isset($reserved[strtolower($literal)])) {
                        $literals[$literal] = true;
                    }
                }
            }
        }
    }

    return $literals;
}

/**
 * @param  list<array{status:string,path:string}>  $entries
 * @return array<string, bool>
 */
function apiRoutePairsForDiff(string $workspace, string $endpointRef, array $entries): array
{
    $pairs = [];
    $normalize = static fn (string $uri): string => ltrim($uri, '/');
    foreach ($entries as $entry) {
        if ($entry['status'] === 'D' || preg_match('#^routes/api/[a-z0-9-]+\.php$#', $entry['path']) !== 1) {
            continue;
        }
        $content = gitShowBlob($workspace, $endpointRef, $entry['path']);
        if ($content === null) {
            continue;
        }
        if (preg_match_all('#Route::(get|post|put|patch|delete|options|any)\s*\(\s*[\'"]([^\'"]+)[\'"]#i', $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $pairs[strtoupper($match[1]) . "\t" . $normalize($match[2])] = true;
            }
        }
        if (preg_match_all('#Route::match\s*\(\s*\[([^\]]*)\]\s*,\s*[\'"]([^\'"]+)[\'"]#i', $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                if (preg_match_all('#[\'"]([a-z]+)[\'"]#i', $match[1], $verbs)) {
                    foreach ($verbs[1] as $verb) {
                        $pairs[strtoupper($verb) . "\t" . $normalize($match[2])] = true;
                    }
                }
            }
        }
    }

    return $pairs;
}

function parseUtcTimestamp(string $value): ?int
{
    if (preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $value) !== 1) {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));
    if ($date === false || $date->format('Y-m-d\TH:i:s\Z') !== $value) {
        return null;
    }

    return $date->getTimestamp();
}

/**
 * @param  array<string, mixed>  $options
 * @param  array<string, mixed>  $env
 * @return array{attested:bool,reason:string,coverage_xml_sha256:?string,coverage_gz_sha256:?string,coverage_statements_total:?int}
 */
function verifyAttestation(array $options, array $env, ?int $now = null): array
{
    $workspace = rtrim((string) ($options['workspace'] ?? getcwd()), '/');
    $noteDir = (string) ($options['note_dir'] ?? '');
    $baseSha = trim((string) ($options['base_sha'] ?? ''));
    $headSha = trim((string) ($options['head_sha'] ?? ''));
    $baseRefInput = trim((string) ($options['base_ref'] ?? ''));
    $repository = trim((string) ($options['repository'] ?? ''));

    if ($workspace === '' || $baseSha === '' || $headSha === '' || $baseRefInput === '' || $repository === '') {
        return attestationFail('missing_inputs');
    }
    if (preg_match('/\A[0-9a-f]{40}\z/', $baseSha) !== 1 || preg_match('/\A[0-9a-f]{40}\z/', $headSha) !== 1) {
        return attestationFail('invalid_sha');
    }
    $expectedBaseRef = str_starts_with($baseRefInput, 'refs/') ? $baseRefInput : 'refs/heads/' . $baseRefInput;

    $shardConfig = loadShardConfig($workspace);
    if ($shardConfig === null) {
        return attestationFail('shard_config_invalid');
    }
    $pestShards = $shardConfig['pest'];
    $e2eShards = $shardConfig['e2e'];

    $keys = attestationValidKeys($env);
    if ($keys === []) {
        return attestationFail('no_valid_hmac_key');
    }

    $rawJson = readNoteFile($workspace, $noteDir, $headSha, 'attestation.json');
    if ($rawJson === null) {
        return attestationFail('missing_attestation_json');
    }
    if ($rawJson === '' || strlen($rawJson) > ATTESTATION_MAX_JSON_BYTES) {
        return attestationFail('attestation_json_size');
    }
    $signature = readNoteFile($workspace, $noteDir, $headSha, 'attestation.sig');
    if ($signature === null) {
        return attestationFail('missing_attestation_sig');
    }
    if (preg_match(ATTESTATION_SIG_PATTERN, $signature) !== 1) {
        return attestationFail('invalid_signature_format');
    }

    $verifiedSchema = null;
    foreach ([1 => ATTESTATION_HMAC_PREFIX_V1, 2 => ATTESTATION_HMAC_PREFIX_V2] as $schema => $prefix) {
        foreach ($keys as $keyBytes) {
            $expected = hash_hmac('sha256', $prefix . $rawJson, $keyBytes);
            if (hash_equals($expected, $signature)) {
                $verifiedSchema = $schema;

                break 2;
            }
        }
    }
    if ($verifiedSchema === null) {
        return attestationFail('hmac_mismatch');
    }

    try {
        $payload = json_decode($rawJson, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return attestationFail('invalid_json');
    }
    if (! is_array($payload)) {
        return attestationFail('invalid_json');
    }
    $schemaVersion = $payload['schema_version'] ?? null;
    if (! is_int($schemaVersion) || ! in_array($schemaVersion, [1, 2], true) || $schemaVersion !== $verifiedSchema) {
        return attestationFail('schema_version');
    }
    if (($payload['repository'] ?? null) !== $repository) {
        return attestationFail('repository_mismatch');
    }
    if (($payload['base_ref'] ?? null) !== $expectedBaseRef) {
        return attestationFail('base_ref_mismatch');
    }
    if (($payload['head_sha'] ?? null) !== $headSha) {
        return attestationFail('head_sha_mismatch');
    }

    $treeSha = gitTrim($workspace, ['rev-parse', $headSha . '^{tree}']);
    if ($treeSha === null) {
        return attestationFail('tree_sha_lookup_failed');
    }
    if (($payload['tree_sha'] ?? null) !== $treeSha) {
        return attestationFail('tree_sha_mismatch');
    }

    $generatedAt = $payload['generated_at_utc'] ?? null;
    if (! is_string($generatedAt)) {
        return attestationFail('timestamp_missing');
    }
    $generatedTs = parseUtcTimestamp($generatedAt);
    if ($generatedTs === null) {
        return attestationFail('timestamp_invalid');
    }
    $nowTs = $now ?? time();
    $age = $nowTs - $generatedTs;
    if ($age > ATTESTATION_MAX_AGE_PAST) {
        return attestationFail('timestamp_expired');
    }
    if ($age < -ATTESTATION_MAX_AGE_FUTURE) {
        return attestationFail('timestamp_in_future');
    }

    $mergeBaseSha = $payload['merge_base_sha'] ?? null;
    if (! is_string($mergeBaseSha) || preg_match('/\A[0-9a-f]{40}\z/', $mergeBaseSha) !== 1) {
        return attestationFail('merge_base_sha_invalid');
    }
    $actualMergeBase = gitTrim($workspace, ['merge-base', $baseSha, $headSha]);
    if ($actualMergeBase === null) {
        return attestationFail('merge_base_lookup_failed');
    }
    if ($actualMergeBase !== $mergeBaseSha) {
        return attestationFail('merge_base_mismatch');
    }
    if ($schemaVersion === 1 && ($payload['tier'] ?? null) !== 'module') {
        return attestationFail('payload_tier');
    }
    $gates = $payload['gates'] ?? null;
    if (! is_array($gates)) {
        return attestationFail('gates_missing');
    }

    $coverageXmlSha = $payload['coverage_xml_sha256'] ?? null;
    $coverageGzSha = $payload['coverage_gz_sha256'] ?? null;
    if (! is_string($coverageXmlSha) || preg_match('/\A[0-9a-f]{64}\z/', $coverageXmlSha) !== 1
        || ! is_string($coverageGzSha) || preg_match('/\A[0-9a-f]{64}\z/', $coverageGzSha) !== 1) {
        return attestationFail('invalid_coverage_sha');
    }

    $quality = $gates['quality'] ?? null;
    if (! is_array($quality)) {
        return attestationFail('quality_missing');
    }
    foreach (ATTESTATION_QUALITY_CHECKS as $check) {
        if (($quality[$check] ?? null) !== 'pass') {
            return attestationFail('quality_gate_failed:' . $check);
        }
    }

    $tmpDir = makeTempDir('erp-verify');
    try {
        $mapperScript = extractBaseScript($workspace, $baseSha, 'scripts/ci/affected-tests.php', $tmpDir);
        if ($mapperScript === null) {
            return attestationFail('base_mapper_missing');
        }

        $prDiff = gitDiffNameStatus($workspace, $mergeBaseSha, $headSha);
        if ($prDiff === null) {
            return attestationFail('pr_diff_failed');
        }
        $prMapper = runAffectedMapper($workspace, $mapperScript, $prDiff, $tmpDir, 'pr', $headSha, $mergeBaseSha);
        if ($prMapper === null) {
            return attestationFail('pr_mapper_failed');
        }
        $prTier = (string) $prMapper['attest_tier'];
        $prAndroid = (bool) $prMapper['android_native_needed'];
        $fail = static fn (string $reason): array => attestationFail($reason, $prTier, $prAndroid);

        $rawModes = gitDiffRawModes($workspace, $mergeBaseSha, $headSha);
        if ($rawModes === null) {
            return $fail('diff_failed');
        }
        foreach ($rawModes as $rawEntry) {
            if (in_array($rawEntry['old'], ['120000', '160000'], true) || in_array($rawEntry['new'], ['120000', '160000'], true)) {
                return $fail('git_mode_forbidden');
            }
        }
        foreach ($prDiff as $entry) {
            if (! in_array($entry['status'], ['A', 'M'], true) || ! str_ends_with($entry['path'], '.php')) {
                continue;
            }
            $content = gitShowBlob($workspace, $headSha, $entry['path']);
            if ($content === null) {
                return $fail('php_lint_failed');
            }
            $lint = runProcess(['php', '-l'], null, $content);
            if ($lint['code'] !== 0) {
                return $fail('php_lint_failed');
            }
        }

        if ($prTier === 'infra') {
            return $fail('pr_tier_infra');
        }
        if ($prTier === 'none') {
            return $fail('pr_tier_none');
        }
        if ($schemaVersion === 1 && $prTier !== 'module') {
            return $fail('pr_tier_not_module');
        }
        if ($schemaVersion === 2 && ! in_array($prTier, ['module', 'core_additive', 'core_full'], true)) {
            return $fail('pr_tier_invalid');
        }
        if ($schemaVersion === 2) {
            $payloadTier = $payload['attest_tier'] ?? $payload['tier'] ?? null;
            if (! is_string($payloadTier) || $payloadTier !== $prTier) {
                return $fail('payload_tier');
            }
            $mobileSync = $quality['mobile_sync'] ?? null;
            if ($prMapper['mobile_needed'] === true) {
                if ($mobileSync !== 'pass') {
                    return $fail('quality_gate_failed:mobile_sync');
                }
            } elseif (! in_array($mobileSync, ['pass', 'skip'], true)) {
                return $fail('quality_gate_failed:mobile_sync');
            }
            $migrateFresh = $quality['migrate_fresh_seed'] ?? null;
            if ($prTier === 'core_additive') {
                if ($migrateFresh !== 'pass') {
                    return $fail('quality_gate_failed:migrate_fresh_seed');
                }
            } elseif (! in_array($migrateFresh, ['pass', 'skip'], true)) {
                return $fail('quality_gate_failed:migrate_fresh_seed');
            }
        }

        $mainDrift = $mergeBaseSha !== $baseSha;
        $mainMapper = null;
        $mainDiff = null;
        if ($mainDrift) {
            $mergeTree = gitRun($workspace, ['merge-tree', '--write-tree', $baseSha, $headSha]);
            if ($mergeTree['code'] !== 0) {
                return $fail('merge_conflict');
            }
            $distanceRaw = gitTrim($workspace, ['rev-list', '--count', $mergeBaseSha . '..' . $baseSha]);
            if ($distanceRaw === null || ! ctype_digit($distanceRaw)) {
                return $fail('main_distance_failed');
            }
            $distanceLimit = $schemaVersion === 1
                ? ATTESTATION_MAX_MAIN_DISTANCE
                : ($prTier === 'core_full' ? ATTESTATION_MAX_MAIN_DISTANCE_CORE_FULL : ATTESTATION_MAX_MAIN_DISTANCE_V2);
            if ((int) $distanceRaw > $distanceLimit) {
                return $fail('main_too_far');
            }
            $mainFiles = gitDiffFiles($workspace, $mergeBaseSha, $baseSha);
            $prDriftFiles = gitDiffFiles($workspace, $mergeBaseSha, $headSha);
            if ($mainFiles === null || $prDriftFiles === null) {
                return $fail('diff_failed');
            }
            if (array_intersect($mainFiles, $prDriftFiles) !== []) {
                return $fail('file_overlap');
            }
            $mainDiff = gitDiffNameStatus($workspace, $mergeBaseSha, $baseSha);
            if ($mainDiff === null) {
                return $fail('diff_failed');
            }
            $mainRawModes = gitDiffRawModes($workspace, $mergeBaseSha, $baseSha);
            if ($mainRawModes === null) {
                return $fail('diff_failed');
            }
            foreach ($mainRawModes as $rawEntry) {
                if (in_array($rawEntry['old'], ['120000', '160000'], true) || in_array($rawEntry['new'], ['120000', '160000'], true)) {
                    return $fail('main_symlink_or_submodule_drift');
                }
            }
            $mainMapper = runAffectedMapper($workspace, $mapperScript, $mainDiff, $tmpDir, 'main', $baseSha, $mergeBaseSha);
            if ($mainMapper === null) {
                return $fail('main_mapper_failed');
            }
            $mainTier = $mainMapper['attest_tier'];
            if ($mainTier === 'infra') {
                if (! attestationStandaloneInfraDriftAllowed(
                    $workspace,
                    $mapperScript,
                    $mainDiff,
                    $mainMapper,
                    $baseSha,
                    $mergeBaseSha,
                    $tmpDir,
                )) {
                    return $fail('main_core_full_or_infra_drift');
                }
            } elseif (! in_array($mainTier, ['none', 'module', 'core_additive'], true)) {
                return $fail('main_core_full_or_infra_drift');
            }
            $mainGroups = array_values(array_diff($mainMapper['pest_groups'], ATTESTATION_GLOBAL_GUARD_GROUPS));
            $prGroups = array_values(array_diff($prMapper['pest_groups'], ATTESTATION_GLOBAL_GUARD_GROUPS));
            if (array_intersect($mainGroups, $prGroups) !== []) {
                return $fail('module_group_overlap');
            }
            if (array_intersect($mainMapper['e2e_dirs'], $prMapper['e2e_dirs']) !== []) {
                return $fail('module_e2e_overlap');
            }
            $touchesSeeder = static function (array $entries): bool {
                foreach ($entries as $entry) {
                    // Root Demo*Seeder.php and drop-in database/seeders/demo/*.php count as seeder drift.
                    if (preg_match('#^database/seeders/(?!permissions/|menus/)#', $entry['path']) === 1) {
                        return true;
                    }
                }

                return false;
            };
            if ($touchesSeeder($mainDiff) && $touchesSeeder($prDiff)) {
                return $fail('seeder_drift_overlap');
            }
            if (array_intersect_key(
                migrationTablesForDiff($workspace, $baseSha, $mainDiff),
                migrationTablesForDiff($workspace, $headSha, $prDiff),
            ) !== []) {
                return $fail('migration_table_collision');
            }
            if (array_intersect_key(
                translationKeysForDiff($workspace, $mergeBaseSha, $baseSha, $mainDiff),
                translationKeysForDiff($workspace, $mergeBaseSha, $headSha, $prDiff),
            ) !== []) {
                return $fail('translation_key_collision');
            }
            if (array_intersect_key(
                spaRoutePathsForDiff($workspace, $baseSha, $mainDiff),
                spaRoutePathsForDiff($workspace, $headSha, $prDiff),
            ) !== []) {
                return $fail('spa_route_collision');
            }
            if (array_intersect_key(
                permissionMenuLiteralsForDiff($workspace, $baseSha, $mainDiff),
                permissionMenuLiteralsForDiff($workspace, $headSha, $prDiff),
            ) !== []) {
                return $fail('permission_or_menu_collision');
            }
            if (array_intersect_key(
                apiRoutePairsForDiff($workspace, $baseSha, $mainDiff),
                apiRoutePairsForDiff($workspace, $headSha, $prDiff),
            ) !== []) {
                return $fail('api_route_collision');
            }
        }

        $requiredGroups = $prMapper['pest_groups'];
        if ($prTier === 'core_full') {
            $payloadMode = $payload['attest_e2e_mode'] ?? $payload['e2e_mode'] ?? null;
            if ($payloadMode !== null && $payloadMode !== $prMapper['attest_e2e_mode']) {
                return $fail('e2e_mode_mismatch');
            }
            $pestGates = $gates['pest'] ?? null;
            if (! is_array($pestGates)) {
                return $fail('pest_gates_missing');
            }
            $pestMode = $pestGates['mode'] ?? null;
            $expectedFields = [
                'repository' => $repository,
                'head_sha' => $headSha,
                'tree_sha' => $treeSha,
                'merge_base_sha' => $mergeBaseSha,
            ];
            if ($prMapper['full_pest'] === false && $pestMode === 'affected') {
                if ($requiredGroups === []) {
                    return $fail('no_required_pest_groups');
                }
                $executedGroups = $pestGates['groups_executed'] ?? null;
                if (! isStringList($executedGroups)) {
                    return $fail('pest_groups_invalid');
                }
                if (array_diff($requiredGroups, $executedGroups) !== []) {
                    return $fail('missing_pest_groups');
                }
                $testsPassed = $pestGates['tests_passed'] ?? null;
                if (! is_int($testsPassed) || $testsPassed < 1) {
                    return $fail('pest_tests_passed');
                }
                $testsFailed = $pestGates['tests_failed'] ?? null;
                if (! is_int($testsFailed) || $testsFailed !== 0) {
                    return $fail('pest_tests_failed');
                }
                $statements = $pestGates['coverage_statements_total'] ?? null;
                if (! is_int($statements) || $statements < 1) {
                    return $fail('coverage_statements');
                }
            } else {
                if ($pestMode !== 'full') {
                    return $fail('pest_full_mode');
                }
                if (! isIntList($pestGates['shards_executed'] ?? null, range(1, $pestShards))) {
                    return $fail('pest_shards_executed');
                }
                $pestReceiptResult = validateShardReceipts(
                    collectShardReceipts($payload, $gates, 'pest'),
                    'pest',
                    $pestShards,
                    $expectedFields,
                    $keys,
                );
                if (! $pestReceiptResult['ok']) {
                    return $fail($pestReceiptResult['reason']);
                }
                $testsPassed = $pestGates['tests_passed'] ?? null;
                if (! is_int($testsPassed) || $testsPassed < 1) {
                    return $fail('pest_tests_passed');
                }
                if (array_key_exists('tests_failed', $pestGates) && $pestGates['tests_failed'] !== 0) {
                    return $fail('pest_tests_failed');
                }
                if ($pestReceiptResult['sum_passed'] !== $testsPassed) {
                    return $fail('shard_receipt_sum_mismatch');
                }
                if ($testsPassed < max(1, countTestFiles($workspace))) {
                    return $fail('pest_tests_below_test_files');
                }
                $statements = $pestGates['coverage_statements_total'] ?? null;
                if ($statements !== null && (! is_int($statements) || $statements < 1)) {
                    return $fail('coverage_statements');
                }
            }
            if ($prMapper['full_e2e'] === true) {
                $e2eGates = $gates['e2e'] ?? null;
                if (! is_array($e2eGates)) {
                    return $fail('e2e_gates_missing');
                }
                if (($e2eGates['mode'] ?? null) !== 'full') {
                    return $fail('e2e_full_mode');
                }
                if (! isIntList($e2eGates['shards_executed'] ?? null, range(1, $e2eShards))) {
                    return $fail('e2e_shards_executed');
                }
                $e2eReceiptResult = validateShardReceipts(
                    collectShardReceipts($payload, $gates, 'e2e'),
                    'e2e',
                    $e2eShards,
                    $expectedFields,
                    $keys,
                );
                if (! $e2eReceiptResult['ok']) {
                    return $fail($e2eReceiptResult['reason']);
                }
                $e2eTestsPassed = $e2eGates['tests_passed'] ?? null;
                if (! is_int($e2eTestsPassed) || $e2eTestsPassed < 1) {
                    return $fail('e2e_tests_passed');
                }
                if (array_key_exists('tests_failed', $e2eGates) && $e2eGates['tests_failed'] !== 0) {
                    return $fail('e2e_tests_failed');
                }
                $selectScript = extractBaseScript($workspace, $baseSha, 'scripts/ci/e2e-select.sh', $tmpDir);
                if ($selectScript === null) {
                    return $fail('base_e2e_select_missing');
                }
                $requiredFullSpecs = runE2eSelectMode($workspace, $selectScript, 'full');
                if ($requiredFullSpecs === null) {
                    return $fail('e2e_select_failed');
                }
                if (array_diff($requiredFullSpecs, $e2eReceiptResult['union_specs']) !== []) {
                    return $fail('e2e_full_specs_missing');
                }
            }

            return attestationOk($coverageXmlSha, $coverageGzSha, $statements, $prTier, $prAndroid);
        }

        if ($requiredGroups === []) {
            return $fail('no_required_pest_groups');
        }
        $requiredE2eMode = $schemaVersion === 1 ? $prMapper['e2e_mode'] : $prMapper['attest_e2e_mode'];
        if (! is_string($requiredE2eMode) || ! in_array($requiredE2eMode, ['none', 'selective'], true)) {
            $requiredE2eMode = $prMapper['e2e_dirs'] === [] && $prMapper['e2e_smoke_specs'] === [] ? 'none' : 'selective';
        }
        $payloadE2eMode = $schemaVersion === 1
            ? ($payload['e2e_mode'] ?? null)
            : ($payload['attest_e2e_mode'] ?? $payload['e2e_mode'] ?? null);
        if (! is_string($payloadE2eMode) || ! in_array($payloadE2eMode, ['none', 'selective'], true)) {
            return $fail('payload_e2e_mode');
        }
        if ($payloadE2eMode !== $requiredE2eMode) {
            return $fail('e2e_mode_mismatch');
        }

        $pestGates = $gates['pest'] ?? null;
        if (! is_array($pestGates)) {
            return $fail('pest_gates_missing');
        }
        $executedGroups = $pestGates['groups_executed'] ?? null;
        if (! isStringList($executedGroups)) {
            return $fail('pest_groups_invalid');
        }
        if (array_diff($requiredGroups, $executedGroups) !== []) {
            return $fail('missing_pest_groups');
        }
        $testsPassed = $pestGates['tests_passed'] ?? null;
        if (! is_int($testsPassed) || $testsPassed < 1) {
            return $fail('pest_tests_passed');
        }
        if ($schemaVersion === 2) {
            $testsFailed = $pestGates['tests_failed'] ?? null;
            if (! is_int($testsFailed) || $testsFailed !== 0) {
                return $fail('pest_tests_failed');
            }
        }
        $statements = $pestGates['coverage_statements_total'] ?? null;
        if (! is_int($statements) || $statements < 1) {
            return $fail('coverage_statements');
        }

        if ($requiredE2eMode === 'selective') {
            $e2eDirs = $prMapper['e2e_dirs'];
            if ($schemaVersion === 1 && $e2eDirs === []) {
                return $fail('no_required_e2e_dirs');
            }
            $selectScript = extractBaseScript($workspace, $baseSha, 'scripts/ci/e2e-select.sh', $tmpDir);
            if ($selectScript === null) {
                return $fail('base_e2e_select_missing');
            }
            $requiredSpecs = [];
            if ($e2eDirs !== []) {
                $selected = runE2eSelect($workspace, $selectScript, $e2eDirs);
                if ($selected === null) {
                    return $fail('e2e_select_failed');
                }
                $requiredSpecs = $selected;
            }
            if ($schemaVersion === 2 && $prTier === 'core_additive') {
                $requiredSpecs = array_values(array_unique(array_merge($requiredSpecs, $prMapper['e2e_smoke_specs'])));
            }
            if ($requiredSpecs === []) {
                return $fail('no_required_e2e_specs');
            }
            $e2eGates = $gates['e2e'] ?? null;
            if (! is_array($e2eGates)) {
                return $fail('e2e_gates_missing');
            }
            $executedSpecs = $e2eGates['specs_executed'] ?? null;
            if (! isStringList($executedSpecs)) {
                return $fail('e2e_specs_invalid');
            }
            if (array_diff($requiredSpecs, $executedSpecs) !== []) {
                return $fail('missing_e2e_specs');
            }
            $e2eTestsPassed = $e2eGates['tests_passed'] ?? null;
            if (! is_int($e2eTestsPassed) || $e2eTestsPassed < 1) {
                return $fail('e2e_tests_passed');
            }
            $e2eTestsFailed = $e2eGates['tests_failed'] ?? null;
            if (! is_int($e2eTestsFailed) || $e2eTestsFailed !== 0) {
                return $fail('e2e_tests_failed');
            }
        }

        return attestationOk($coverageXmlSha, $coverageGzSha, $statements, $prTier, $prAndroid);
    } finally {
        removeDir($tmpDir);
    }
}

function scanForbiddenXmlFile(string $path): bool
{
    $forbidden = '/<!(DOCTYPE|ENTITY)|<\?xml-stylesheet|<xi:include/i';
    $fh = @fopen($path, 'rb');
    if ($fh === false) {
        return false;
    }
    $carry = '';
    $bad = false;
    while (! feof($fh)) {
        $chunk = fread($fh, 65536);
        if ($chunk === false) {
            $bad = true;

            break;
        }
        $window = $carry . $chunk;
        if (preg_match($forbidden, $window) === 1) {
            $bad = true;

            break;
        }
        $carry = substr($window, -64);
    }
    fclose($fh);

    return $bad;
}

function fileHasExecutablePhpStatements(string $code): bool
{
    $tokens = [];
    foreach (token_get_all($code) as $token) {
        if (is_array($token)) {
            if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $tokens[] = ['id' => $token[0], 'text' => $token[1]];
        } else {
            $tokens[] = ['id' => null, 'text' => $token];
        }
    }
    $count = count($tokens);
    $hasTypeDeclaration = false;
    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if (in_array($token['id'], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
            $hasTypeDeclaration = true;
        }
        if ($token['id'] !== T_FUNCTION) {
            continue;
        }
        $j = $i + 1;
        if (($tokens[$j]['text'] ?? '') === '&') {
            $j++;
        }
        if (($tokens[$j]['id'] ?? null) === T_STRING) {
            $j++;
        }
        if (($tokens[$j]['text'] ?? '') !== '(') {
            continue;
        }
        $j++;
        $parenDepth = 1;
        $promoted = false;
        for (; $j < $count && $parenDepth > 0; $j++) {
            $paramToken = $tokens[$j];
            if ($paramToken['text'] === '(') {
                $parenDepth++;
            } elseif ($paramToken['text'] === ')') {
                $parenDepth--;
            } elseif ($parenDepth > 0 && in_array($paramToken['id'], [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_READONLY], true)) {
                $promoted = true;
            }
        }
        if ($promoted) {
            return true;
        }
        while ($j < $count && $tokens[$j]['text'] !== '{' && $tokens[$j]['text'] !== ';') {
            $j++;
        }
        if ($j >= $count || $tokens[$j]['text'] === ';') {
            $i = max($i, $j - 1);

            continue;
        }
        $j++;
        $braceDepth = 1;
        $bodyTokens = [];
        for (; $j < $count && $braceDepth > 0; $j++) {
            if ($tokens[$j]['text'] === '{') {
                $braceDepth++;
            } elseif ($tokens[$j]['text'] === '}') {
                $braceDepth--;
                if ($braceDepth === 0) {
                    break;
                }
            }
            if ($braceDepth > 0) {
                $bodyTokens[] = $tokens[$j];
            }
        }
        foreach ($bodyTokens as $bodyToken) {
            if ($bodyToken['text'] !== ';') {
                return true;
            }
        }
        $i = $j;
    }
    if ($hasTypeDeclaration) {
        return false;
    }
    foreach ($tokens as $token) {
        if (in_array($token['id'], [T_RETURN, T_ECHO, T_IF, T_FOREACH, T_FOR, T_WHILE, T_SWITCH, T_TRY, T_THROW, T_NEW], true)) {
            return true;
        }
    }

    return false;
}

/**
 * @return array<string, bool>
 */
function phpunitExcludedFiles(string $workspace): array
{
    $excluded = [];
    $file = rtrim($workspace, '/') . '/phpunit.xml';
    if (! is_file($file)) {
        return $excluded;
    }
    $content = (string) file_get_contents($file);
    if (preg_match_all('#<exclude[^>]*>(.*?)</exclude>#s', $content, $blocks)) {
        foreach ($blocks[1] as $block) {
            if (preg_match_all('#<file>\s*([^<]+?)\s*</file>#', $block, $matches)) {
                foreach ($matches[1] as $path) {
                    $excluded[ltrim(trim($path), './')] = true;
                }
            }
            if (preg_match_all('#<directory>\s*([^<]+?)\s*</directory>#', $block, $matches)) {
                foreach ($matches[1] as $path) {
                    $excluded[rtrim(ltrim(trim($path), './'), '/') . '/'] = true;
                }
            }
        }
    }

    return $excluded;
}

/**
 * @return array{ok:bool,reason:string,files:list<array{path:string,status:string,lines:int}>}
 */
function changedExecutableAppFiles(string $workspace, string $baseSha, string $headSha): array
{
    $fail = static fn (string $reason): array => ['ok' => false, 'reason' => $reason, 'files' => []];
    if (preg_match('/\A[0-9a-f]{40}\z/', $baseSha) !== 1 || preg_match('/\A[0-9a-f]{40}\z/', $headSha) !== 1) {
        return $fail('invalid_sha');
    }
    $mergeBase = gitTrim($workspace, ['merge-base', $baseSha, $headSha]);
    if ($mergeBase === null || preg_match('/\A[0-9a-f]{40}\z/', $mergeBase) !== 1) {
        return $fail('merge_base_lookup_failed');
    }
    $result = gitRun($workspace, [
        'diff',
        '--name-status',
        '--no-renames',
        '--diff-filter=AM',
        $mergeBase . '..' . $headSha,
        '--',
        'app/*.php',
        'app/**/*.php',
    ]);
    if ($result['code'] !== 0) {
        return $fail('diff_failed');
    }
    $excluded = phpunitExcludedFiles($workspace);
    $excluded['app/Providers/FortifyServiceProvider.php'] = true;
    $files = [];
    foreach (preg_split('/\R/', $result['out']) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $parts = explode("\t", $line, 2);
        if (count($parts) !== 2) {
            return $fail('diff_parse_failed');
        }
        $status = trim($parts[0]);
        $path = ltrim(trim($parts[1]), './');
        if (! in_array($status, ['A', 'M'], true) || preg_match('#\Aapp/.+\.php\z#', $path) !== 1) {
            continue;
        }
        if (isset($excluded[$path])) {
            continue;
        }
        $excludedByDirectory = false;
        foreach ($excluded as $excludedPath => $_) {
            if (str_ends_with((string) $excludedPath, '/') && str_starts_with($path, (string) $excludedPath)) {
                $excludedByDirectory = true;

                break;
            }
        }
        if ($excludedByDirectory) {
            continue;
        }
        $full = rtrim($workspace, '/') . '/' . $path;
        if (is_link($full)) {
            return $fail('symlink_file');
        }
        if (! is_file($full)) {
            return $fail('missing_file');
        }
        $content = file_get_contents($full);
        if ($content === false) {
            return $fail('missing_file');
        }
        if (! fileHasExecutablePhpStatements($content)) {
            continue;
        }
        $lineCount = count(file($full) ?: []);
        $files[] = ['path' => $path, 'status' => $status, 'lines' => max(1, $lineCount)];
    }

    return ['ok' => true, 'reason' => 'ok', 'files' => $files];
}

/**
 * @param  list<string>  $inputs
 * @return array{ok:bool,reason:string,statements:?int,files:int}
 */
function mergeCloverXmlFiles(array $inputs, string $outPath, string $workspace = ''): array
{
    $fail = static fn (string $reason): array => ['ok' => false, 'reason' => $reason, 'statements' => null, 'files' => 0];
    if ($inputs === []) {
        return $fail('inputs_missing');
    }
    $outDir = dirname($outPath);
    if (! is_dir($outDir)) {
        return $fail('out_dir_missing');
    }
    $files = [];
    foreach ($inputs as $input) {
        if (! is_file($input) || is_link($input)) {
            return $fail('input_missing');
        }
        if (scanForbiddenXmlFile($input)) {
            return $fail('forbidden_xml_construct');
        }
        libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new XMLReader;
        if (! $reader->open($input, null, LIBXML_NONET)) {
            libxml_clear_errors();
            libxml_use_internal_errors(false);

            return $fail('xml_open_failed');
        }
        $currentFile = null;
        $fileDepth = null;
        $parseError = null;
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                if ($reader->name === 'file') {
                    $fileName = $reader->getAttribute('name');
                    if (! is_string($fileName)
                        || preg_match('#\Aapp/[A-Za-z0-9_./-]+\.php\z#', $fileName) !== 1
                        || str_contains($fileName, '..')
                        || str_contains($fileName, '//')) {
                        $parseError = 'invalid_file_path';

                        break;
                    }
                    if ($workspace !== '') {
                        $root = rtrim($workspace, '/');
                        $full = $root . '/' . $fileName;
                        $rootReal = realpath($root);
                        if (is_link($full)) {
                            $parseError = 'symlink_file';

                            break;
                        }
                        if (! is_file($full)) {
                            $parseError = 'missing_file';

                            break;
                        }
                        $fullReal = realpath($full);
                        if ($rootReal === false || $fullReal === false
                            || ! str_starts_with($fullReal, rtrim($rootReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
                            $parseError = 'file_escape';

                            break;
                        }
                    }
                    $currentFile = $fileName;
                    $fileDepth = $reader->depth;
                    if (! isset($files[$currentFile])) {
                        $files[$currentFile] = [];
                    }

                    continue;
                }
                if ($currentFile !== null && $fileDepth !== null && $reader->name === 'line' && $reader->depth > $fileDepth) {
                    $num = $reader->getAttribute('num');
                    $type = $reader->getAttribute('type');
                    $count = $reader->getAttribute('count');
                    if ($num === null || ! ctype_digit($num) || $type === null || $type === '' || $count === null || ! ctype_digit($count)) {
                        $parseError = 'invalid_xml';

                        break;
                    }
                    $key = $num . ':' . $type;
                    $nameAttr = $reader->getAttribute('name');
                    if (! isset($files[$currentFile][$key])) {
                        $files[$currentFile][$key] = [
                            'num' => (int) $num,
                            'type' => $type,
                            'count' => (int) $count,
                            'name' => $nameAttr,
                        ];
                    } else {
                        $files[$currentFile][$key]['count'] += (int) $count;
                    }
                }
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->name === 'file') {
                $currentFile = null;
                $fileDepth = null;
            }
        }
        $reader->close();
        $xmlErrors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors(false);
        if ($parseError !== null) {
            return $fail($parseError);
        }
        if ($xmlErrors !== []) {
            return $fail('invalid_xml');
        }
    }

    $fileOutputs = [];
    $totalStatements = 0;
    $totalCovered = 0;
    foreach ($files as $name => $lineMap) {
        $lines = array_values($lineMap);
        usort($lines, static function (array $a, array $b): int {
            if ($a['num'] === $b['num']) {
                return strcmp($a['type'], $b['type']);
            }

            return $a['num'] <=> $b['num'];
        });
        $statements = 0;
        $covered = 0;
        foreach ($lines as $line) {
            if ($line['type'] === 'stmt') {
                $statements++;
                if ($line['count'] >= 1) {
                    $covered++;
                }
            }
        }
        $fileOutputs[$name] = ['lines' => $lines, 'statements' => $statements, 'coveredstatements' => $covered];
        $totalStatements += $statements;
        $totalCovered += $covered;
    }
    ksort($fileOutputs);

    $tmp = tempnam($outDir, '.erp-clover-');
    if ($tmp === false) {
        return $fail('out_write_failed');
    }
    $writer = new XMLWriter;
    if (! @$writer->openUri($tmp)) {
        @unlink($tmp);

        return $fail('out_write_failed');
    }
    $writer->startDocument('1.0', 'UTF-8');
    $writer->startElement('coverage');
    $writer->writeAttribute('generated', (string) time());
    $writer->startElement('project');
    $writer->writeAttribute('timestamp', (string) time());
    $writer->startElement('package');
    $writer->writeAttribute('name', 'App');
    foreach ($fileOutputs as $name => $info) {
        $writer->startElement('file');
        $writer->writeAttribute('name', $name);
        foreach ($info['lines'] as $line) {
            $writer->startElement('line');
            $writer->writeAttribute('num', (string) $line['num']);
            $writer->writeAttribute('type', $line['type']);
            if (is_string($line['name']) && $line['name'] !== '') {
                $writer->writeAttribute('name', $line['name']);
            }
            $writer->writeAttribute('count', (string) $line['count']);
            $writer->endElement();
        }
        $writer->startElement('metrics');
        $writer->writeAttribute('statements', (string) $info['statements']);
        $writer->writeAttribute('coveredstatements', (string) $info['coveredstatements']);
        $writer->endElement();
        $writer->endElement();
    }
    $writer->endElement();
    $writer->startElement('metrics');
    $writer->writeAttribute('statements', (string) $totalStatements);
    $writer->writeAttribute('coveredstatements', (string) $totalCovered);
    $writer->endElement();
    $writer->endElement();
    $writer->endElement();
    $writer->endDocument();
    $writer->flush();
    if (! @rename($tmp, $outPath)) {
        if (! @copy($tmp, $outPath)) {
            @unlink($tmp);

            return $fail('out_write_failed');
        }
        @unlink($tmp);
    }

    return ['ok' => true, 'reason' => 'ok', 'statements' => $totalStatements, 'files' => count($fileOutputs)];
}

/**
 * @return array{ok:bool,reason:string,statements:?int,files:int}
 */
function sanitizeCoverage(string $gzPath, string $outPath, string $expectedGzSha, string $expectedXmlSha, ?int $expectedStatements, string $workspace, array $changeOptions = []): array
{
    $fail = static function (string $reason): array {
        return ['ok' => false, 'reason' => $reason, 'statements' => null, 'files' => 0];
    };

    if (preg_match('/\A[0-9a-f]{64}\z/', $expectedGzSha) !== 1 || preg_match('/\A[0-9a-f]{64}\z/', $expectedXmlSha) !== 1) {
        return $fail('invalid_expected_sha');
    }
    if (! is_file($gzPath) || is_link($gzPath)) {
        return $fail('gz_missing');
    }
    $size = filesize($gzPath);
    if ($size === false) {
        return $fail('gz_stat_failed');
    }
    if ($size > ATTESTATION_MAX_GZ_BYTES) {
        return $fail('gz_too_large');
    }
    $actualGz = hash_file('sha256', $gzPath);
    if (! is_string($actualGz) || ! hash_equals($expectedGzSha, $actualGz)) {
        return $fail('gz_sha_mismatch');
    }

    $outDir = dirname($outPath);
    if (! is_dir($outDir)) {
        return $fail('out_dir_missing');
    }
    $tmp = tempnam($outDir, '.erp-coverage-');
    if ($tmp === false) {
        return $fail('temp_create_failed');
    }
    $gzHandle = @gzopen($gzPath, 'rb');
    if ($gzHandle === false) {
        @unlink($tmp);

        return $fail('gz_open_failed');
    }
    $outHandle = @fopen($tmp, 'wb');
    if ($outHandle === false) {
        gzclose($gzHandle);
        @unlink($tmp);

        return $fail('temp_open_failed');
    }
    $hash = hash_init('sha256');
    $total = 0;
    $streamError = null;
    while (! gzeof($gzHandle)) {
        $chunk = @gzread($gzHandle, 65536);
        if ($chunk === false) {
            $streamError = 'decompress_failed';

            break;
        }
        if ($chunk === '') {
            continue;
        }
        $total += strlen($chunk);
        if ($total > ATTESTATION_MAX_XML_BYTES) {
            $streamError = 'xml_too_large';

            break;
        }
        hash_update($hash, $chunk);
        if (fwrite($outHandle, $chunk) === false) {
            $streamError = 'decompress_failed';

            break;
        }
    }
    gzclose($gzHandle);
    fclose($outHandle);
    if ($streamError !== null) {
        @unlink($tmp);

        return $fail($streamError);
    }
    $actualXml = hash_final($hash);
    if (! hash_equals($expectedXmlSha, $actualXml)) {
        @unlink($tmp);

        return $fail('xml_sha_mismatch');
    }

    if (scanForbiddenXmlFile($tmp)) {
        @unlink($tmp);

        return $fail('forbidden_xml_construct');
    }

    libxml_use_internal_errors(true);
    libxml_clear_errors();
    $reader = new XMLReader;
    $opened = $reader->open($tmp, null, LIBXML_NONET);
    if (! $opened) {
        libxml_clear_errors();
        libxml_use_internal_errors(false);
        @unlink($tmp);

        return $fail('xml_open_failed');
    }
    $workspaceRoot = rtrim($workspace, '/');
    $workspaceReal = realpath($workspaceRoot);
    $projectDepth = null;
    $projectStatements = null;
    $fileCount = 0;
    $pathError = null;
    $currentFile = null;
    $currentFileDepth = null;
    $fileInfos = [];
    while ($reader->read()) {
        if ($reader->nodeType === XMLReader::END_ELEMENT) {
            if ($reader->name === 'file') {
                $currentFile = null;
                $currentFileDepth = null;
            }

            continue;
        }
        if ($reader->nodeType !== XMLReader::ELEMENT) {
            continue;
        }
        $name = $reader->name;
        if ($name === 'project') {
            $projectDepth = $reader->depth;

            continue;
        }
        if ($name === 'metrics' && $projectDepth !== null && $reader->depth === $projectDepth + 1) {
            $rawStatements = $reader->getAttribute('statements');
            if ($rawStatements === null || ! ctype_digit($rawStatements) || (int) $rawStatements < 1) {
                $pathError = 'statements_invalid';

                break;
            }
            $projectStatements = (int) $rawStatements;

            continue;
        }
        if ($name === 'metrics' && $currentFile !== null && $currentFileDepth !== null && $reader->depth === $currentFileDepth + 1) {
            $rawStatements = $reader->getAttribute('statements');
            $rawCovered = $reader->getAttribute('coveredstatements');
            if ($rawStatements !== null && ctype_digit($rawStatements)) {
                $fileInfos[$currentFile]['metrics_statements'] = (int) $rawStatements;
            }
            if ($rawCovered !== null && ctype_digit($rawCovered)) {
                $fileInfos[$currentFile]['metrics_coveredstatements'] = (int) $rawCovered;
            }

            continue;
        }
        if ($name === 'line' && $currentFile !== null && $currentFileDepth !== null && $reader->depth > $currentFileDepth) {
            $num = $reader->getAttribute('num');
            $type = $reader->getAttribute('type');
            $count = $reader->getAttribute('count');
            if ($num !== null && ctype_digit($num)) {
                $fileInfos[$currentFile]['max_line_num'] = max($fileInfos[$currentFile]['max_line_num'], (int) $num);
                if ($type === 'stmt') {
                    $fileInfos[$currentFile]['stmt_lines']++;
                    if ($count !== null && ctype_digit($count) && (int) $count >= 1) {
                        $fileInfos[$currentFile]['covered_stmt_lines']++;
                    }
                }
            }

            continue;
        }
        if ($name === 'file') {
            $fileCount++;
            $fileName = $reader->getAttribute('name');
            if (! is_string($fileName)
                || preg_match('#\Aapp/[A-Za-z0-9_./-]+\.php\z#', $fileName) !== 1
                || str_contains($fileName, '..')
                || str_contains($fileName, '//')) {
                $pathError = 'invalid_file_path';

                break;
            }
            $full = $workspaceRoot . '/' . $fileName;
            if (is_link($full)) {
                $pathError = 'symlink_file';

                break;
            }
            if (! is_file($full)) {
                $pathError = 'missing_file';

                break;
            }
            if ($workspaceReal === false) {
                $pathError = 'workspace_missing';

                break;
            }
            $fullReal = realpath($full);
            if ($fullReal === false
                || ! str_starts_with($fullReal, rtrim($workspaceReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
                $pathError = 'file_escape';

                break;
            }
            $currentFile = $fileName;
            $currentFileDepth = $reader->depth;
            $fileInfos[$currentFile] = [
                'metrics_statements' => null,
                'metrics_coveredstatements' => null,
                'stmt_lines' => 0,
                'covered_stmt_lines' => 0,
                'max_line_num' => 0,
            ];
        }
    }
    $reader->close();
    $xmlErrors = libxml_get_errors();
    libxml_clear_errors();
    libxml_use_internal_errors(false);
    if ($pathError !== null) {
        @unlink($tmp);

        return $fail($pathError);
    }
    if ($xmlErrors !== []) {
        @unlink($tmp);

        return $fail('invalid_xml');
    }
    if ($projectStatements === null) {
        @unlink($tmp);

        return $fail('statements_missing');
    }
    if ($expectedStatements !== null && $expectedStatements !== $projectStatements) {
        @unlink($tmp);

        return $fail('statements_mismatch');
    }
    if (! empty($changeOptions['require_changed_app_files'])) {
        $changed = changedExecutableAppFiles(
            $workspace,
            (string) ($changeOptions['base_sha'] ?? ''),
            (string) ($changeOptions['head_sha'] ?? ''),
        );
        if (! $changed['ok']) {
            @unlink($tmp);

            return $fail($changed['reason']);
        }
        foreach ($changed['files'] as $changedFile) {
            $path = $changedFile['path'];
            if (! isset($fileInfos[$path])) {
                @unlink($tmp);

                return $fail('changed_app_file_missing_coverage');
            }
            $info = $fileInfos[$path];
            $statements = $info['metrics_statements'] ?? $info['stmt_lines'];
            if ($statements < 1) {
                @unlink($tmp);

                return $fail('changed_app_file_no_statements');
            }
            if ($info['max_line_num'] > $changedFile['lines']) {
                @unlink($tmp);

                return $fail('stale_coverage_line');
            }
            $covered = $info['metrics_coveredstatements'] ?? $info['covered_stmt_lines'];
            if ($changedFile['status'] === 'A' && ! str_starts_with($path, 'app/Models/') && $covered < 1) {
                @unlink($tmp);

                return $fail('changed_app_file_uncovered');
            }
        }
    }
    if (! @rename($tmp, $outPath)) {
        if (! @copy($tmp, $outPath)) {
            @unlink($tmp);

            return $fail('out_write_failed');
        }
        @unlink($tmp);
    }

    return ['ok' => true, 'reason' => 'ok', 'statements' => $projectStatements, 'files' => $fileCount];
}

/**
 * @return array{0:array<string,string>,1:array<string,bool>}
 */
function parseCliArgs(array $argv): array
{
    $options = [];
    $flags = [];
    $count = count($argv);
    for ($i = 1; $i < $count; $i++) {
        $arg = (string) $argv[$i];
        if (! str_starts_with($arg, '--')) {
            $options['_positional'][] = $arg;

            continue;
        }
        $eq = strpos($arg, '=');
        if ($eq !== false) {
            $options[substr($arg, 2, $eq - 2)] = substr($arg, $eq + 1);

            continue;
        }
        $name = substr($arg, 2);
        if (in_array($name, ['self-test', 'verify', 'sanitize-coverage', 'merge-clover', 'require-changed-app-files', 'help'], true)) {
            $flags[$name] = true;

            continue;
        }
        $options[$name] = (string) ($argv[$i + 1] ?? '');
        $i++;
    }

    return [$options, $flags];
}

function emitVerifyResult(array $result, ?string $githubOutputPath): int
{
    $reason = preg_replace('/[^A-Za-z0-9_.:-]/', '_', (string) $result['reason']) ?? 'error';
    $attested = $result['attested'] === true;
    $androidNativeNeeded = $result['attest_android_native_needed'] ?? null;
    $emitAttestMeta = $attested && $androidNativeNeeded !== null;
    $lines = [
        'attested=' . ($attested ? 'true' : 'false'),
        'attest_coverage_xml_sha256=' . (string) ($result['coverage_xml_sha256'] ?? ''),
        'attest_coverage_gz_sha256=' . (string) ($result['coverage_gz_sha256'] ?? ''),
        'attest_coverage_statements=' . ($result['coverage_statements_total'] !== null ? (string) $result['coverage_statements_total'] : ''),
        'attest_reason=' . $reason,
        'attest_tier=' . ($emitAttestMeta ? (string) ($result['attest_tier'] ?? '') : ''),
        'attest_android_native_needed=' . ($emitAttestMeta ? ((bool) $androidNativeNeeded ? 'true' : 'false') : ''),
    ];
    foreach ($lines as $line) {
        echo $line . "\n";
    }
    if (! $result['attested']) {
        fwrite(STDERR, 'verify-attestation: attested=false (' . $result['reason'] . ")\n");
    }
    if ($githubOutputPath !== null && $githubOutputPath !== '') {
        $written = @file_put_contents($githubOutputPath, implode("\n", $lines) . "\n", FILE_APPEND | LOCK_EX);
        if ($written === false) {
            fwrite(STDERR, "verify-attestation: cannot write GITHUB_OUTPUT\n");

            return 1;
        }
    }

    return 0;
}

function verifySelfTestCreateRepo(string $dir, array $prChanges = [], array $mainChanges = [], int $mainExtraCommits = 0, array $mainSymlinks = []): array
{
    $git = static function (array $args) use ($dir): string {
        $result = gitRun($dir, $args);
        if ($result['code'] !== 0) {
            throw new RuntimeException('git ' . implode(' ', $args) . ': ' . trim($result['err']));
        }

        return trim($result['out']);
    };
    $writeFiles = static function (array $files) use ($dir): void {
        foreach ($files as $path => $content) {
            $full = $dir . '/' . $path;
            if ($content === null) {
                @unlink($full);

                continue;
            }
            $parent = dirname($full);
            if (! is_dir($parent)) {
                mkdir($parent, 0700, true);
            }
            if (file_put_contents($full, $content) === false) {
                throw new RuntimeException('cannot write ' . $full);
            }
        }
    };

    if (! mkdir($dir, 0700, true) && ! is_dir($dir)) {
        throw new RuntimeException('cannot create repo dir ' . $dir);
    }
    $git(['init', '-q', '-b', 'main']);
    $git(['config', 'user.name', 'Verifier Self Test']);
    $git(['config', 'user.email', 'verifier-selftest@example.com']);

    $baseFile = "<?php\n\n// marker a\n// filler 1\n// filler 2\n// filler 3\n// marker b\n";
    $baseFiles = [
        'scripts/ci/affected-tests.php' => (string) file_get_contents(__DIR__ . '/affected-tests.php'),
        'scripts/ci/e2e-select.sh' => (string) file_get_contents(__DIR__ . '/e2e-select.sh'),
        '.github/ci/shards.config.json' => (string) file_get_contents(__DIR__ . '/../../.github/ci/shards.config.json'),
        '.github/ci/e2e-excluded.txt' => "visual-audit\n",
        '.github/ci/e2e-quarantine.txt' => '',
        '.sonarcloud.properties' => "sonar.projectKey=example\n",
        'phpstan.neon' => "parameters:\n    level: 1\n",
        'app/Actions/Accounts/CreateAccount.php' => $baseFile,
        'app/Actions/BusinessHealthCheck/GenerateBusinessHealthCheckAction.php' => "<?php\n\ndeclare(strict_types=1);\n",
        'app/Models/Account.php' => "<?php\n\ndeclare(strict_types=1);\n",
        'tests/Feature/Accounts/AccountTest.php' => "<?php\nit('accounts', fn () => expect(true)->toBeTrue())->group('accounts');\n",
        'tests/Feature/BusinessHealthCheck/BhcTest.php' => "<?php\nit('bhc', fn () => expect(true)->toBeTrue())->group('business-health-check');\n",
        'tests/Feature/Architecture/ArchTest.php' => "<?php\nit('arch', fn () => expect(true)->toBeTrue())->group('architecture');\n",
        'tests/Feature/Locale/LocaleTest.php' => "<?php\nit('locale', fn () => expect(true)->toBeTrue())->group('locale');\n",
        'tests/Feature/Permissions/PermissionsTest.php' => "<?php\nit('permissions', fn () => expect(true)->toBeTrue())->group('permissions');\n",
        'tests/Feature/Operations/OperationsTest.php' => "<?php\nit('operations', fn () => expect(true)->toBeTrue())->group('operations');\n",
        'tests/Feature/SelfTest/GroupsTest.php' => "<?php\n"
            . "it('migrations', fn () => expect(true)->toBeTrue())->group('migrations');\n"
            . "it('ulid', fn () => expect(true)->toBeTrue())->group('ulid');\n"
            . "it('demo', fn () => expect(true)->toBeTrue())->group('demo-integrity');\n"
            . "it('sample', fn () => expect(true)->toBeTrue())->group('sample-data-seeders');\n"
            . "it('uploads', fn () => expect(true)->toBeTrue())->group('uploads');\n"
            . "it('security', fn () => expect(true)->toBeTrue())->group('security');\n"
            . "it('exports', fn () => expect(true)->toBeTrue())->group('exports');\n"
            . "it('export-number-format', fn () => expect(true)->toBeTrue())->group('export-number-format');\n",
        'tests/e2e/accounts/account.spec.ts' => "test('account', async () => {});\n",
        'tests/e2e/ui-only/ui.spec.ts' => "test('ui-only', async () => {});\n",
        'tests/e2e/misc/login-dashboard.spec.ts' => "test('login', async () => {});\n",
        'tests/e2e/misc/i18n-shell-id.spec.ts' => "test('i18n', async () => {});\n",
        'database/migrations/2027_04_10_000600_create_existing_widgets_table.php' => "<?php\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\Schema;\nreturn new class extends Migration {\n    public function up(): void { Schema::create('existing_widgets', function (Blueprint \$table): void { \$table->id(); }); }\n    public function down(): void { Schema::dropIfExists('existing_widgets'); }\n};\n",
        'database/seeders/PermissionSeeder.php' => "<?php\n\$permissions = [['name' => 'existing_perm', 'display_name' => 'Existing', 'child' => []]];\n",
        'database/seeders/permissions/three-way-match.php' => "<?php\nreturn [['name' => 'existing_perm', 'display_name' => 'Existing', 'child' => []]];\n",
        'database/seeders/DatabaseSeeder.php' => "<?php\n\$this->call([\n    CoaSeeder::class,\n]);\n",
        'config/uploads.php' => "<?php\nreturn [\n    'disk' => env('UPLOADS_DISK', 'local'),\n    'purposes' => [\n        'test' => ['folder' => 'test-uploads', 'max_kb' => 1024],\n    ],\n];\n",
        'routes/console.php' => "<?php\nArtisan::command('existing:run', function () {\n    return 0;\n});\n",
        'lang/en.json' => "{\n    \"existing.key\": \"Existing\"\n}\n",
        'lang/id.json' => "{\n    \"existing.key\": \"Existing\"\n}\n",
    ];
    for ($i = 1; $i <= 12; $i++) {
        $baseFiles[sprintf('tests/Unit/SelfTest/Extra%02dTest.php', $i)] = "<?php\nit('extra', fn () => expect(true)->toBeTrue());\n";
    }
    $writeFiles($baseFiles);
    $git(['add', '-A']);
    $git(['commit', '-q', '-m', 'base']);
    $baseSha = $git(['rev-parse', 'HEAD']);

    $git(['checkout', '-q', '-b', 'feature']);
    $writeFiles($prChanges);
    $git(['add', '-A']);
    $git(['commit', '-q', '--allow-empty', '-m', 'pr']);
    $headSha = $git(['rev-parse', 'HEAD']);

    $git(['checkout', '-q', 'main']);
    if ($mainChanges !== [] || $mainSymlinks !== []) {
        $writeFiles($mainChanges);
        foreach ($mainSymlinks as $linkPath => $target) {
            $full = $dir . '/' . $linkPath;
            $parent = dirname($full);
            if (! is_dir($parent)) {
                mkdir($parent, 0700, true);
            }
            if (! symlink((string) $target, $full)) {
                throw new RuntimeException('cannot create symlink ' . $full);
            }
        }
        $git(['add', '-A']);
        $git(['commit', '-q', '-m', 'main drift']);
    }
    for ($i = 1; $i <= $mainExtraCommits; $i++) {
        $writeFiles(['docs/main-drift-' . $i . '.md' => "# drift {$i}\n"]);
        $git(['add', '-A']);
        $git(['commit', '-q', '-m', 'docs drift ' . $i]);
    }
    $baseTip = $git(['rev-parse', 'HEAD']);

    return [
        'workspace' => $dir,
        'base_sha' => $baseTip,
        'head_sha' => $headSha,
        'merge_base_sha' => $baseSha,
        'tree_sha' => $git(['rev-parse', $headSha . '^{tree}']),
    ];
}

function verifySelfTestPayload(array $repo, array $overrides = []): array
{
    $payload = [
        'schema_version' => ATTESTATION_SCHEMA_VERSION,
        'repository' => 'example/erp',
        'base_ref' => 'refs/heads/main',
        'merge_base_sha' => $repo['merge_base_sha'],
        'head_sha' => $repo['head_sha'],
        'tree_sha' => $repo['tree_sha'],
        'generated_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
        'tier' => 'module',
        'e2e_mode' => 'selective',
        'pest_groups' => ['accounts', 'architecture', 'locale', 'permissions'],
        'e2e_dirs' => ['accounts'],
        'coverage_xml_sha256' => hash('sha256', 'xml-fixture'),
        'coverage_gz_sha256' => hash('sha256', 'gz-fixture'),
        'gates' => [
            'quality' => array_fill_keys(ATTESTATION_QUALITY_CHECKS, 'pass'),
            'pest' => [
                'groups_executed' => ['accounts', 'architecture', 'locale', 'permissions'],
                'tests_passed' => 12,
                'coverage_statements_total' => 345,
            ],
            'e2e' => [
                'specs_executed' => ['tests/e2e/accounts/account.spec.ts'],
                'tests_passed' => 3,
                'tests_failed' => 0,
                'tests_flaky' => 0,
            ],
        ],
    ];
    foreach ($overrides as $key => $value) {
        $payload[$key] = $value;
    }

    return $payload;
}

function verifySelfTestSign(string $rawJson, string $keyHex): string
{
    $keyBytes = $keyHex === '' ? '' : hex2bin($keyHex);
    if ($keyBytes === false) {
        throw new RuntimeException('invalid test key');
    }

    return hash_hmac('sha256', ATTESTATION_HMAC_PREFIX . $rawJson, $keyBytes);
}

function verifySelfTestSignV2(string $rawJson, string $keyHex): string
{
    $keyBytes = $keyHex === '' ? '' : hex2bin($keyHex);
    if ($keyBytes === false) {
        throw new RuntimeException('invalid test key');
    }

    return hash_hmac('sha256', ATTESTATION_HMAC_PREFIX_V2 . $rawJson, $keyBytes);
}

function verifySelfTestReceipt(array $receipt, string $keyHex): array
{
    unset($receipt['signature'], $receipt['hmac'], $receipt['sig']);
    $keyBytes = hex2bin($keyHex);
    if ($keyBytes === false) {
        throw new RuntimeException('invalid test key');
    }
    $receipt['signature'] = hash_hmac(
        'sha256',
        ATTESTATION_SHARD_RECEIPT_HMAC_PREFIX . canonicalJsonEncode($receipt, true),
        $keyBytes,
    );

    return $receipt;
}

function verifySelfTestPayloadV2(array $repo, array $options = []): array
{
    $tier = (string) ($options['tier'] ?? 'module');
    $e2eMode = (string) ($options['e2e_mode'] ?? 'selective');
    $pestGroups = $options['pest_groups'] ?? ['accounts', 'architecture', 'locale', 'permissions'];
    $e2eDirs = $options['e2e_dirs'] ?? ['accounts'];
    $quality = array_fill_keys(ATTESTATION_QUALITY_CHECKS, 'pass');
    $quality['mobile_sync'] = 'skip';
    $quality['migrate_fresh_seed'] = 'skip';
    if (is_array($options['quality_overrides'] ?? null)) {
        $quality = array_merge($quality, $options['quality_overrides']);
    }
    $pest = [
        'groups_executed' => $options['groups_executed'] ?? $pestGroups,
        'tests_passed' => $options['pest_tests_passed'] ?? 5,
        'tests_failed' => $options['pest_tests_failed'] ?? 0,
        'coverage_statements_total' => $options['coverage_statements_total'] ?? 100,
    ];
    if (is_array($options['pest_overrides'] ?? null)) {
        $pest = array_merge($pest, $options['pest_overrides']);
    }
    $e2e = [
        'specs_executed' => $options['specs_executed'] ?? ['tests/e2e/accounts/account.spec.ts'],
        'tests_passed' => $options['e2e_tests_passed'] ?? 2,
        'tests_failed' => $options['e2e_tests_failed'] ?? 0,
        'tests_flaky' => 0,
    ];
    if (is_array($options['e2e_overrides'] ?? null)) {
        $e2e = array_merge($e2e, $options['e2e_overrides']);
    }
    $payload = [
        'schema_version' => 2,
        'repository' => 'example/erp',
        'base_ref' => 'refs/heads/main',
        'merge_base_sha' => $repo['merge_base_sha'],
        'head_sha' => $repo['head_sha'],
        'tree_sha' => $repo['tree_sha'],
        'generated_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
        'tier' => $tier,
        'attest_tier' => $tier,
        'e2e_mode' => $e2eMode,
        'attest_e2e_mode' => $e2eMode,
        'pest_groups' => $pestGroups,
        'e2e_dirs' => $e2eDirs,
        'e2e_smoke_specs' => $options['e2e_smoke_specs'] ?? [],
        'coverage_xml_sha256' => hash('sha256', 'xml-fixture'),
        'coverage_gz_sha256' => hash('sha256', 'gz-fixture'),
        'gates' => [
            'quality' => $quality,
            'pest' => $pest,
            'e2e' => $e2e,
        ],
    ];
    foreach ($options['payload_overrides'] ?? [] as $key => $value) {
        $payload[$key] = $value;
    }

    return $payload;
}

function verifySelfTestCoreFullPayload(array $repo, string $keyHex, bool $fullE2e = true, array $overrides = []): array
{
    $repository = 'example/erp';
    $shardConfig = loadShardConfig($repo['workspace']);
    if ($shardConfig === null) {
        throw new RuntimeException('self-test shard config missing');
    }
    $pestShards = $shardConfig['pest'];
    $e2eShards = $shardConfig['e2e'];
    $minTests = max(1, countTestFiles($repo['workspace']));
    $perShard = max(1, (int) ceil($minTests / $pestShards));
    $common = [
        'repository' => $repository,
        'head_sha' => $repo['head_sha'],
        'tree_sha' => $repo['tree_sha'],
        'merge_base_sha' => $repo['merge_base_sha'],
    ];
    $pestReceipts = [];
    for ($i = 1; $i <= $pestShards; $i++) {
        $pestReceipts[] = verifySelfTestReceipt($common + [
            'kind' => 'pest',
            'shard' => $i,
            'total_shards' => $pestShards,
            'shard_manifest_sha256' => str_repeat('a', 64),
            'tests_passed' => $perShard,
            'tests_failed' => 0,
        ], $keyHex);
    }
    $fullSpecs = [
        'tests/e2e/accounts/account.spec.ts',
        'tests/e2e/ui-only/ui.spec.ts',
        'tests/e2e/misc/login-dashboard.spec.ts',
        'tests/e2e/misc/i18n-shell-id.spec.ts',
    ];
    $e2eReceipts = [];
    for ($i = 1; $i <= $e2eShards; $i++) {
        $e2eReceipts[] = verifySelfTestReceipt($common + [
            'kind' => 'e2e',
            'shard' => $i,
            'total_shards' => $e2eShards,
            'shard_manifest_sha256' => str_repeat('b', 64),
            'tests_passed' => 1,
            'tests_failed' => 0,
            'specs_executed' => $fullSpecs,
        ], $keyHex);
    }
    $quality = array_fill_keys(ATTESTATION_QUALITY_CHECKS, 'pass');
    $quality['mobile_sync'] = 'skip';
    $quality['migrate_fresh_seed'] = $fullE2e ? 'pass' : 'skip';
    $payload = [
        'schema_version' => 2,
        'repository' => $repository,
        'base_ref' => 'refs/heads/main',
        'merge_base_sha' => $repo['merge_base_sha'],
        'head_sha' => $repo['head_sha'],
        'tree_sha' => $repo['tree_sha'],
        'generated_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
        'tier' => 'core_full',
        'attest_tier' => 'core_full',
        'e2e_mode' => $fullE2e ? 'full' : 'none',
        'attest_e2e_mode' => $fullE2e ? 'full' : 'none',
        'pest_groups' => ['architecture', 'locale', 'permissions'],
        'e2e_dirs' => [],
        'e2e_smoke_specs' => [],
        'coverage_xml_sha256' => hash('sha256', 'xml-fixture'),
        'coverage_gz_sha256' => hash('sha256', 'gz-fixture'),
        'shard_receipts' => array_merge($pestReceipts, $fullE2e ? $e2eReceipts : []),
        'gates' => [
            'quality' => $quality,
            'pest' => [
                'mode' => 'full',
                'shards_executed' => range(1, $pestShards),
                'groups_executed' => ['architecture', 'locale', 'permissions'],
                'tests_passed' => $perShard * $pestShards,
                'tests_failed' => 0,
                'coverage_statements_total' => 100,
            ],
            'e2e' => [
                'mode' => $fullE2e ? 'full' : 'none',
                'shards_executed' => $fullE2e ? range(1, $e2eShards) : [],
                'specs_executed' => $fullE2e ? $fullSpecs : [],
                'tests_passed' => $fullE2e ? $e2eShards : 0,
                'tests_failed' => 0,
            ],
        ],
    ];
    foreach ($overrides as $key => $value) {
        $payload[$key] = $value;
    }

    return $payload;
}

function verifySelfTestCoreFullAffectedPayload(array $repo, string $keyHex, bool $fullE2e = true): array
{
    $payload = verifySelfTestCoreFullPayload($repo, $keyHex, $fullE2e);
    $payload['gates']['pest'] = [
        'mode' => 'affected',
        'groups_executed' => $payload['pest_groups'],
        'tests_passed' => 1,
        'tests_failed' => 0,
        'coverage_statements_total' => 1,
    ];
    $payload['shard_receipts'] = array_values(array_filter(
        $payload['shard_receipts'],
        static fn (array $receipt): bool => ($receipt['kind'] ?? null) !== 'pest',
    ));

    return $payload;
}

function verifySelfTestCreateFeatureRepo(string $dir, array $baseFiles, array $prChanges): array
{
    if (! mkdir($dir, 0700, true) && ! is_dir($dir)) {
        throw new RuntimeException('cannot create repo dir ' . $dir);
    }
    $git = static function (array $args) use ($dir): string {
        $result = gitRun($dir, $args);
        if ($result['code'] !== 0) {
            throw new RuntimeException('git ' . implode(' ', $args) . ': ' . trim($result['err']));
        }

        return trim($result['out']);
    };
    $write = static function (array $files) use ($dir): void {
        foreach ($files as $path => $content) {
            $full = $dir . '/' . $path;
            $parent = dirname($full);
            if (! is_dir($parent)) {
                mkdir($parent, 0700, true);
            }
            if (file_put_contents($full, $content) === false) {
                throw new RuntimeException('cannot write ' . $full);
            }
        }
    };
    $git(['init', '-q', '-b', 'main']);
    $git(['config', 'user.name', 'Verifier Self Test']);
    $git(['config', 'user.email', 'verifier-selftest@example.com']);
    $write($baseFiles);
    $git(['add', '-A']);
    $git(['commit', '-q', '-m', 'base']);
    $baseSha = $git(['rev-parse', 'HEAD']);
    $git(['checkout', '-q', '-b', 'feature']);
    $write($prChanges);
    $git(['add', '-A']);
    $git(['commit', '-q', '-m', 'pr']);
    $headSha = $git(['rev-parse', 'HEAD']);

    return [
        'workspace' => $dir,
        'base_sha' => $baseSha,
        'head_sha' => $headSha,
        'merge_base_sha' => $baseSha,
        'tree_sha' => $git(['rev-parse', $headSha . '^{tree}']),
    ];
}

function verifySelfTestCreateSymlinkRepo(string $dir): array
{
    if (! mkdir($dir, 0700, true) && ! is_dir($dir)) {
        throw new RuntimeException('cannot create repo dir ' . $dir);
    }
    $git = static function (array $args) use ($dir): string {
        $result = gitRun($dir, $args);
        if ($result['code'] !== 0) {
            throw new RuntimeException('git ' . implode(' ', $args) . ': ' . trim($result['err']));
        }

        return trim($result['out']);
    };
    $git(['init', '-q', '-b', 'main']);
    $git(['config', 'user.name', 'Verifier Self Test']);
    $git(['config', 'user.email', 'verifier-selftest@example.com']);
    mkdir($dir . '/app/Actions/Accounts', 0700, true);
    mkdir($dir . '/scripts/ci', 0700, true);
    mkdir($dir . '/tests/Feature/Accounts', 0700, true);
    mkdir($dir . '/.github/ci', 0700, true);
    file_put_contents($dir . '/app/Actions/Accounts/CreateAccount.php', "<?php\n// base\n");
    file_put_contents($dir . '/scripts/ci/affected-tests.php', (string) file_get_contents(__DIR__ . '/affected-tests.php'));
    file_put_contents($dir . '/scripts/ci/e2e-select.sh', (string) file_get_contents(__DIR__ . '/e2e-select.sh'));
    file_put_contents($dir . '/.github/ci/shards.config.json', (string) file_get_contents(__DIR__ . '/../../.github/ci/shards.config.json'));
    file_put_contents($dir . '/.github/ci/e2e-excluded.txt', "visual-audit\n");
    file_put_contents($dir . '/.github/ci/e2e-quarantine.txt', '');
    file_put_contents($dir . '/tests/Feature/Accounts/AccountTest.php', "<?php\nit('accounts', fn () => expect(true)->toBeTrue())->group('accounts');\n");
    $git(['add', '-A']);
    $git(['commit', '-q', '-m', 'base']);
    $baseSha = $git(['rev-parse', 'HEAD']);
    $git(['checkout', '-q', '-b', 'feature']);
    symlink('CreateAccount.php', $dir . '/app/Actions/Accounts/Link.php');
    $git(['add', '-A']);
    $git(['commit', '-q', '-m', 'symlink']);
    $headSha = $git(['rev-parse', 'HEAD']);

    return [
        'workspace' => $dir,
        'base_sha' => $baseSha,
        'head_sha' => $headSha,
        'merge_base_sha' => $baseSha,
        'tree_sha' => $git(['rev-parse', $headSha . '^{tree}']),
    ];
}

function runVerifySelfTest(): int
{
    $failures = 0;
    $caseCount = 0;
    $tmpRoot = makeTempDir('erp-verify-selftest');
    $validKey = str_repeat('a', 64);
    $otherKey = str_repeat('b', 64);
    $baseFile = "<?php\n\n// marker a\n// filler 1\n// filler 2\n// filler 3\n// marker b\n";

    $assert = static function (string $name, callable $fn) use (&$failures, &$caseCount): void {
        $caseCount++;
        try {
            $outcome = $fn();
            if ($outcome === true) {
                return;
            }
            $failures++;
            fwrite(STDERR, 'FAIL ' . $name . ': ' . (is_string($outcome) ? $outcome : 'assertion failed') . "\n");
        } catch (Throwable $e) {
            $failures++;
            fwrite(STDERR, 'FAIL ' . $name . ': exception ' . $e->getMessage() . "\n");
        }
    };
    $checkVerify = static function (array $result, bool $expected, ?string $reasonNeedle = null): true|string {
        if ($result['attested'] !== $expected) {
            return 'attested=' . var_export($result['attested'], true) . ' reason=' . $result['reason'];
        }
        if ($reasonNeedle !== null && ! str_contains($result['reason'], $reasonNeedle)) {
            return 'reason=' . $result['reason'] . ' expected substring ' . $reasonNeedle;
        }

        return true;
    };
    $checkSanitize = static function (array $result, bool $expectedOk, ?string $reasonNeedle = null): true|string {
        if ($result['ok'] !== $expectedOk) {
            return 'ok=' . var_export($result['ok'], true) . ' reason=' . $result['reason'];
        }
        if ($reasonNeedle !== null && ! str_contains($result['reason'], $reasonNeedle)) {
            return 'reason=' . $result['reason'] . ' expected substring ' . $reasonNeedle;
        }

        return true;
    };

    try {
        $validRepo = verifySelfTestCreateRepo($tmpRoot . '/repo-valid', [
            'app/Actions/Accounts/CreateAccount.php' => str_replace('marker a', 'marker a pr', $baseFile),
        ]);
        $validPayload = verifySelfTestPayload($validRepo);
        $validRaw = json_encode($validPayload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $validSig = verifySelfTestSign($validRaw, $validKey);

        $runVerify = static function (array $repo, string $noteDir, array $env, array $overrides = []): array {
            return verifyAttestation(array_merge([
                'workspace' => $repo['workspace'],
                'note_dir' => $noteDir,
                'base_sha' => $repo['base_sha'],
                'head_sha' => $repo['head_sha'],
                'base_ref' => 'main',
                'repository' => 'example/erp',
            ], $overrides), $env);
        };

        $assert('valid attestation passes', function () use ($validRepo, $validRaw, $validSig, $runVerify, $checkVerify, $validKey, $validPayload): true|string {
            $dir = makeTempDir('erp-note-valid');
            file_put_contents($dir . '/attestation.json', $validRaw);
            file_put_contents($dir . '/attestation.sig', $validSig);
            $result = $runVerify($validRepo, $dir, ['CI_ATTESTATION_HMAC_SECRET' => $validKey]);
            removeDir($dir);
            $check = $checkVerify($result, true);
            if ($check !== true) {
                return $check;
            }
            if ($result['coverage_xml_sha256'] !== $validPayload['coverage_xml_sha256']) {
                return 'coverage xml sha not propagated';
            }
            if ($result['coverage_gz_sha256'] !== $validPayload['coverage_gz_sha256']) {
                return 'coverage gz sha not propagated';
            }
            if ($result['coverage_statements_total'] !== 345) {
                return 'statements total not propagated';
            }

            return true;
        });

        $assert('empty _PREV secret forgery blocked', function () use ($validRepo, $validPayload, $runVerify, $checkVerify, $validKey): true|string {
            $raw = json_encode($validPayload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $dir = makeTempDir('erp-note-prev');
            file_put_contents($dir . '/attestation.json', $raw);
            file_put_contents($dir . '/attestation.sig', verifySelfTestSign($raw, ''));
            $result = $runVerify(
                $validRepo,
                $dir,
                ['CI_ATTESTATION_HMAC_SECRET' => $validKey, 'CI_ATTESTATION_HMAC_SECRET_PREV' => '']
            );
            removeDir($dir);

            return $checkVerify($result, false, 'hmac_mismatch');
        });

        $assert('no valid keys returns false gracefully', function () use ($validRepo, $validRaw, $validSig, $runVerify, $checkVerify): true|string {
            $dir = makeTempDir('erp-note-nokey');
            file_put_contents($dir . '/attestation.json', $validRaw);
            file_put_contents($dir . '/attestation.sig', $validSig);
            $result = $runVerify($validRepo, $dir, ['CI_ATTESTATION_HMAC_SECRET' => '', 'CI_ATTESTATION_HMAC_SECRET_PREV' => 'not-hex']);
            removeDir($dir);

            return $checkVerify($result, false, 'no_valid_hmac_key');
        });

        $assert('previous secret rotation accepted', function () use ($validRepo, $validRaw, $runVerify, $checkVerify, $validKey, $otherKey): true|string {
            $dir = makeTempDir('erp-note-rotate');
            file_put_contents($dir . '/attestation.json', $validRaw);
            file_put_contents($dir . '/attestation.sig', verifySelfTestSign($validRaw, $otherKey));
            $result = $runVerify($validRepo, $dir, [
                'CI_ATTESTATION_HMAC_SECRET' => $validKey,
                'CI_ATTESTATION_HMAC_SECRET_PREV' => $otherKey,
            ]);
            removeDir($dir);

            return $checkVerify($result, true);
        });

        $assert('tampered 1-byte JSON blocked before parse', function () use ($validRepo, $validRaw, $validSig, $runVerify, $checkVerify, $validKey): true|string {
            $tampered = str_replace('"tests_passed":12', '"tests_passed":13', $validRaw);
            if ($tampered === $validRaw) {
                return 'fixture did not contain tests_passed:12';
            }
            $dir = makeTempDir('erp-note-tamper');
            file_put_contents($dir . '/attestation.json', $tampered);
            file_put_contents($dir . '/attestation.sig', $validSig);
            $result = $runVerify($validRepo, $dir, ['CI_ATTESTATION_HMAC_SECRET' => $validKey]);
            removeDir($dir);

            return $checkVerify($result, false, 'hmac_mismatch');
        });

        $assert('invalid JSON with valid HMAC rejected after parse', function () use ($validRepo, $runVerify, $checkVerify, $validKey): true|string {
            $raw = '{"not valid json';
            $dir = makeTempDir('erp-note-badjson');
            file_put_contents($dir . '/attestation.json', $raw);
            file_put_contents($dir . '/attestation.sig', verifySelfTestSign($raw, $validKey));
            $result = $runVerify($validRepo, $dir, ['CI_ATTESTATION_HMAC_SECRET' => $validKey]);
            removeDir($dir);

            return $checkVerify($result, false, 'invalid_json');
        });

        $assert('oversized attestation JSON blocked', function () use ($validRepo, $runVerify, $checkVerify, $validKey): true|string {
            $raw = str_repeat(' ', ATTESTATION_MAX_JSON_BYTES + 1);
            $dir = makeTempDir('erp-note-bigjson');
            file_put_contents($dir . '/attestation.json', $raw);
            file_put_contents($dir . '/attestation.sig', verifySelfTestSign($raw, $validKey));
            $result = $runVerify($validRepo, $dir, ['CI_ATTESTATION_HMAC_SECRET' => $validKey]);
            removeDir($dir);

            return $checkVerify($result, false, 'attestation_json_size');
        });

        $assert('invalid signature format blocked', function () use ($validRepo, $validRaw, $runVerify, $checkVerify, $validKey): true|string {
            $dir = makeTempDir('erp-note-sigfmt');
            file_put_contents($dir . '/attestation.json', $validRaw);
            file_put_contents($dir . '/attestation.sig', strtoupper(verifySelfTestSign($validRaw, $validKey)));
            $result = $runVerify($validRepo, $dir, ['CI_ATTESTATION_HMAC_SECRET' => $validKey]);
            removeDir($dir);

            return $checkVerify($result, false, 'invalid_signature_format');
        });

        $payloadMutationCases = [
            'schema_version mismatch' => [static function (array &$p): void {
                $p['schema_version'] = 2;
            }, 'schema_version'],
            'repository mismatch' => [static function (array &$p): void {
                $p['repository'] = 'other/repo';
            }, 'repository_mismatch'],
            'base_ref mismatch' => [static function (array &$p): void {
                $p['base_ref'] = 'refs/heads/develop';
            }, 'base_ref_mismatch'],
            'head_sha mismatch' => [static function (array &$p): void {
                $p['head_sha'] = str_repeat('0', 40);
            }, 'head_sha_mismatch'],
            'tree_sha mismatch' => [static function (array &$p): void {
                $p['tree_sha'] = str_repeat('0', 40);
            }, 'tree_sha_mismatch'],
            'expired timestamp' => [static function (array &$p): void {
                $p['generated_at_utc'] = gmdate('Y-m-d\TH:i:s\Z', time() - ATTESTATION_MAX_AGE_PAST - 1);
            }, 'timestamp_expired'],
            'future timestamp' => [static function (array &$p): void {
                $p['generated_at_utc'] = gmdate('Y-m-d\TH:i:s\Z', time() + ATTESTATION_MAX_AGE_FUTURE + 1);
            }, 'timestamp_in_future'],
            'merge_base mismatch' => [static function (array &$p): void {
                $p['merge_base_sha'] = str_repeat('0', 40);
            }, 'merge_base_mismatch'],
            'payload tier core rejected' => [static function (array &$p): void {
                $p['tier'] = 'core';
            }, 'payload_tier'],
            'quality gate failed rejected' => [static function (array &$p): void {
                $p['gates']['quality']['phpstan'] = 'fail';
            }, 'quality_gate_failed'],
            'missing quality gate rejected' => [static function (array &$p): void {
                unset($p['gates']['quality']['types']);
            }, 'quality_gate_failed'],
            'missing Pest group rejected' => [static function (array &$p): void {
                $p['gates']['pest']['groups_executed'] = ['architecture', 'locale', 'permissions'];
            }, 'missing_pest_groups'],
            'zero Pest tests rejected' => [static function (array &$p): void {
                $p['gates']['pest']['tests_passed'] = 0;
            }, 'pest_tests_passed'],
            'zero coverage statements rejected' => [static function (array &$p): void {
                $p['gates']['pest']['coverage_statements_total'] = 0;
            }, 'coverage_statements'],
            'invalid coverage sha rejected' => [static function (array &$p): void {
                $p['coverage_xml_sha256'] = 'not-a-sha';
            }, 'invalid_coverage_sha'],
            'missing E2E spec rejected' => [static function (array &$p): void {
                $p['gates']['e2e']['specs_executed'] = [];
            }, 'missing_e2e_specs'],
            'zero E2E tests rejected' => [static function (array &$p): void {
                $p['gates']['e2e']['tests_passed'] = 0;
            }, 'e2e_tests_passed'],
            'E2E failures rejected' => [static function (array &$p): void {
                $p['gates']['e2e']['tests_failed'] = 1;
            }, 'e2e_tests_failed'],
            'e2e_mode mismatch rejected' => [static function (array &$p): void {
                $p['e2e_mode'] = 'none';
            }, 'e2e_mode_mismatch'],
        ];
        foreach ($payloadMutationCases as $name => [$mutate, $reason]) {
            $assert($name, function () use ($validRepo, $validPayload, $mutate, $reason, $runVerify, $checkVerify, $validKey): true|string {
                $payload = $validPayload;
                $mutate($payload);
                $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $sig = verifySelfTestSign($raw, $validKey);
                $dir = makeTempDir('erp-note-mut');
                file_put_contents($dir . '/attestation.json', $raw);
                file_put_contents($dir . '/attestation.sig', $sig);
                $result = $runVerify($validRepo, $dir, ['CI_ATTESTATION_HMAC_SECRET' => $validKey]);
                removeDir($dir);

                return $checkVerify($result, false, $reason);
            });
        }

        $assert('root config modified rejected', function () use ($tmpRoot, $runVerify, $checkVerify, $validKey): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-rootconfig', [
                '.sonarcloud.properties' => "sonar.projectKey=changed\n",
            ]);
            $payload = verifySelfTestPayload($repo);
            $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $dir = makeTempDir('erp-note-rootconfig');
            file_put_contents($dir . '/attestation.json', $raw);
            file_put_contents($dir . '/attestation.sig', verifySelfTestSign($raw, $validKey));
            $result = $runVerify($repo, $dir, ['CI_ATTESTATION_HMAC_SECRET' => $validKey]);
            removeDir($dir);

            return $checkVerify($result, false, 'pr_tier_infra');
        });

        // Narrowed ops/Octane/DR/performance paths must never bypass infra rejection.
        $narrowedInfraPaths = [
            'docker/compose/docker-compose.prod.yml',
            'docker/compose/nginx-prod.conf',
            '.env.production.example',
            'scripts/ops/backup-restore-drill.sh',
            'docker-compose.dist.yml',
            'docker/compose/docker-compose.octane-ha.yml',
            'docker/compose/octane-lb.conf',
            '.github/workflows/e2e-octane.yml',
            '.github/workflows/dr-backup-restore.yml',
            'tests/performance/gl-scale-benchmark.php',
        ];
        foreach ($narrowedInfraPaths as $index => $narrowedPath) {
            $assert('narrowed infra path rejected: ' . $narrowedPath, function () use ($tmpRoot, $runVerify, $checkVerify, $validKey, $narrowedPath, $index): true|string {
                $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-narrowed-infra-' . $index, [
                    $narrowedPath => "changed\n",
                ]);
                $payload = verifySelfTestPayload($repo);
                $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $dir = makeTempDir('erp-note-narrowed-infra');
                file_put_contents($dir . '/attestation.json', $raw);
                file_put_contents($dir . '/attestation.sig', verifySelfTestSign($raw, $validKey));
                $result = $runVerify($repo, $dir, ['CI_ATTESTATION_HMAC_SECRET' => $validKey]);
                removeDir($dir);

                return $checkVerify($result, false, 'pr_tier_infra');
            });
        }

        $assert('main drift file overlap rejected', function () use ($tmpRoot, $runVerify, $checkVerify, $validKey, $baseFile): true|string {
            $repo = verifySelfTestCreateRepo(
                $tmpRoot . '/repo-overlap',
                ['app/Actions/Accounts/CreateAccount.php' => str_replace('marker a', 'marker a pr', $baseFile)],
                ['app/Actions/Accounts/CreateAccount.php' => str_replace('marker b', 'marker b main', $baseFile)]
            );
            $payload = verifySelfTestPayload($repo);
            $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $dir = makeTempDir('erp-note-overlap');
            file_put_contents($dir . '/attestation.json', $raw);
            file_put_contents($dir . '/attestation.sig', verifySelfTestSign($raw, $validKey));
            $result = $runVerify($repo, $dir, ['CI_ATTESTATION_HMAC_SECRET' => $validKey]);
            removeDir($dir);

            return $checkVerify($result, false, 'file_overlap');
        });

        $assert('main drift same-module group overlap rejected', function () use ($tmpRoot, $runVerify, $checkVerify, $validKey, $baseFile): true|string {
            $repo = verifySelfTestCreateRepo(
                $tmpRoot . '/repo-groupoverlap',
                ['app/Actions/Accounts/CreateAccount.php' => str_replace('marker a', 'marker a pr', $baseFile)],
                ['app/Actions/Accounts/OtherAccountAction.php' => "<?php\n\ndeclare(strict_types=1);\n"]
            );
            $payload = verifySelfTestPayload($repo);
            $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $dir = makeTempDir('erp-note-groupoverlap');
            file_put_contents($dir . '/attestation.json', $raw);
            file_put_contents($dir . '/attestation.sig', verifySelfTestSign($raw, $validKey));
            $result = $runVerify($repo, $dir, ['CI_ATTESTATION_HMAC_SECRET' => $validKey]);
            removeDir($dir);

            return $checkVerify($result, false, 'module_group_overlap');
        });

        $assert('main drift E2E dir overlap rejected', function () use ($tmpRoot, $runVerify, $checkVerify, $validKey): true|string {
            $repo = verifySelfTestCreateRepo(
                $tmpRoot . '/repo-e2eoverlap',
                ['resources/js/pages/ui-only/index.tsx' => "export default 1;\n"],
                ['resources/js/pages/ui-only/other.tsx' => "export default 2;\n"]
            );
            $payload = verifySelfTestPayload($repo);
            $payload['pest_groups'] = ['architecture', 'locale', 'permissions'];
            $payload['e2e_dirs'] = ['ui-only'];
            $payload['gates']['pest']['groups_executed'] = ['architecture', 'locale', 'permissions'];
            $payload['gates']['e2e']['specs_executed'] = ['tests/e2e/ui-only/ui.spec.ts'];
            $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $dir = makeTempDir('erp-note-e2eoverlap');
            file_put_contents($dir . '/attestation.json', $raw);
            file_put_contents($dir . '/attestation.sig', verifySelfTestSign($raw, $validKey));
            $result = $runVerify($repo, $dir, ['CI_ATTESTATION_HMAC_SECRET' => $validKey]);
            removeDir($dir);

            return $checkVerify($result, false, 'module_e2e_overlap');
        });

        $assert('main drift FULL_BOTH rejected', function () use ($tmpRoot, $runVerify, $checkVerify, $validKey, $baseFile): true|string {
            $repo = verifySelfTestCreateRepo(
                $tmpRoot . '/repo-fullboth',
                ['app/Actions/Accounts/CreateAccount.php' => str_replace('marker a', 'marker a pr', $baseFile)],
                ['.sonarcloud.properties' => "sonar.projectKey=changed\n"]
            );
            $payload = verifySelfTestPayload($repo);
            $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $dir = makeTempDir('erp-note-fullboth');
            file_put_contents($dir . '/attestation.json', $raw);
            file_put_contents($dir . '/attestation.sig', verifySelfTestSign($raw, $validKey));
            $result = $runVerify($repo, $dir, ['CI_ATTESTATION_HMAC_SECRET' => $validKey]);
            removeDir($dir);

            return $checkVerify($result, false, 'main_core_full_or_infra_drift');
        });

        $assert('main drift >15 commits rejected', function () use ($tmpRoot, $runVerify, $checkVerify, $validKey, $baseFile): true|string {
            $repo = verifySelfTestCreateRepo(
                $tmpRoot . '/repo-distance',
                ['app/Actions/Accounts/CreateAccount.php' => str_replace('marker a', 'marker a pr', $baseFile)],
                [],
                16
            );
            $payload = verifySelfTestPayload($repo);
            $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $dir = makeTempDir('erp-note-distance');
            file_put_contents($dir . '/attestation.json', $raw);
            file_put_contents($dir . '/attestation.sig', verifySelfTestSign($raw, $validKey));
            $result = $runVerify($repo, $dir, ['CI_ATTESTATION_HMAC_SECRET' => $validKey]);
            removeDir($dir);

            return $checkVerify($result, false, 'main_too_far');
        });

        $assert('main drift merge conflict rejected', function () use ($tmpRoot, $runVerify, $checkVerify, $validKey, $baseFile): true|string {
            $repo = verifySelfTestCreateRepo(
                $tmpRoot . '/repo-conflict',
                ['app/Actions/Accounts/CreateAccount.php' => str_replace('marker a', 'marker a pr', $baseFile)],
                ['app/Actions/Accounts/CreateAccount.php' => str_replace('marker a', 'marker a main', $baseFile)]
            );
            $payload = verifySelfTestPayload($repo);
            $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $dir = makeTempDir('erp-note-conflict');
            file_put_contents($dir . '/attestation.json', $raw);
            file_put_contents($dir . '/attestation.sig', verifySelfTestSign($raw, $validKey));
            $result = $runVerify($repo, $dir, ['CI_ATTESTATION_HMAC_SECRET' => $validKey]);
            removeDir($dir);

            return $checkVerify($result, false, 'merge_conflict');
        });

        $assert('pure backend module (e2e none) passes', function () use ($tmpRoot, $runVerify, $checkVerify, $validKey): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-backend', [
                'app/Actions/BusinessHealthCheck/GenerateBusinessHealthCheckAction.php' => "<?php\n\ndeclare(strict_types=1);\n// changed\n",
            ]);
            $payload = verifySelfTestPayload($repo);
            $payload['e2e_mode'] = 'none';
            $payload['pest_groups'] = ['architecture', 'business-health-check', 'locale', 'permissions'];
            $payload['e2e_dirs'] = [];
            $payload['gates']['pest']['groups_executed'] = ['architecture', 'business-health-check', 'locale', 'permissions'];
            $payload['gates']['e2e'] = [
                'specs_executed' => [],
                'tests_passed' => 0,
                'tests_failed' => 0,
                'tests_flaky' => 0,
            ];
            $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $dir = makeTempDir('erp-note-backend');
            file_put_contents($dir . '/attestation.json', $raw);
            file_put_contents($dir . '/attestation.sig', verifySelfTestSign($raw, $validKey));
            $result = $runVerify($repo, $dir, ['CI_ATTESTATION_HMAC_SECRET' => $validKey]);
            removeDir($dir);

            return $checkVerify($result, true);
        });

        $assert('missing attestation.json rejected gracefully', function () use ($validRepo, $runVerify, $checkVerify, $validKey): true|string {
            $dir = makeTempDir('erp-note-missing');
            $result = $runVerify($validRepo, $dir, ['CI_ATTESTATION_HMAC_SECRET' => $validKey]);
            removeDir($dir);

            return $checkVerify($result, false, 'missing_attestation_json');
        });

        // --- sanitize-coverage tests ---
        $covWorkspace = $tmpRoot . '/cov-workspace';
        mkdir($covWorkspace . '/app', 0700, true);
        file_put_contents($covWorkspace . '/app/Foo.php', "<?php\n\ndeclare(strict_types=1);\n");
        $makeXml = static function (string $file = 'app/Foo.php', int $statements = 12): string {
            return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
                . '<coverage generated="1"><project timestamp="1">'
                . '<package name="App"><file name="' . htmlspecialchars($file, ENT_QUOTES | ENT_XML1) . '">'
                . '<line num="1" type="stmt" count="1"/></file></package>'
                . '<metrics statements="' . $statements . '" coveredstatements="1"/>'
                . '</project></coverage>';
        };
        $writeGz = static function (string $dir, string $name, string $xml) use ($tmpRoot): array {
            $gzPath = $tmpRoot . '/' . $name;
            $handle = gzopen($gzPath, 'wb9');
            if ($handle === false) {
                throw new RuntimeException('cannot open gz fixture');
            }
            gzwrite($handle, $xml);
            gzclose($handle);

            return ['path' => $gzPath, 'gz_sha' => (string) hash_file('sha256', $gzPath), 'xml_sha' => hash('sha256', $xml)];
        };
        $runSanitize = static function (string $gzPath, string $outPath, string $gzSha, string $xmlSha, ?int $expectedStatements = null) use ($covWorkspace): array {
            return sanitizeCoverage($gzPath, $outPath, $gzSha, $xmlSha, $expectedStatements, $covWorkspace);
        };
        $validXml = $makeXml();
        $validGz = $writeGz($covWorkspace, 'valid.xml.gz', $validXml);
        $validOut = $covWorkspace . '/coverage.xml';

        $assert('sanitize valid coverage succeeds', function () use ($validGz, $validOut, $runSanitize, $checkSanitize, $validXml): true|string {
            @unlink($validOut);
            $result = $runSanitize($validGz['path'], $validOut, $validGz['gz_sha'], $validGz['xml_sha'], 12);
            $check = $checkSanitize($result, true);
            if ($check !== true) {
                return $check;
            }
            if ($result['statements'] !== 12 || $result['files'] !== 1) {
                return 'unexpected counts: ' . json_encode($result);
            }
            if (! is_file($validOut) || file_get_contents($validOut) !== $validXml) {
                return 'output coverage.xml differs from verified XML';
            }

            return true;
        });

        $sanitizeBadXmlCases = [
            'sanitize DOCTYPE/XXE blocked' => ['<!DOCTYPE coverage [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>' . $validXml, 'forbidden_xml_construct'],
            'sanitize xml-stylesheet blocked' => ['<?xml-stylesheet type="text/xsl" href="x.xsl"?>' . $validXml, 'forbidden_xml_construct'],
            'sanitize xi:include blocked' => ['<xi:include href="file:///etc/passwd"/>' . $validXml, 'forbidden_xml_construct'],
        ];
        foreach ($sanitizeBadXmlCases as $name => [$xml, $reason]) {
            $assert($name, function () use ($writeGz, $covWorkspace, $runSanitize, $checkSanitize, $xml, $reason): true|string {
                $gz = $writeGz($covWorkspace, 'bad-' . md5($xml) . '.xml.gz', $xml);
                $result = $runSanitize($gz['path'], $covWorkspace . '/bad-out.xml', $gz['gz_sha'], $gz['xml_sha'], 12);

                return $checkSanitize($result, false, $reason);
            });
        }

        $sanitizePathCases = [
            'sanitize path traversal blocked' => ['app/../Foo.php', 'invalid_file_path'],
            'sanitize absolute path blocked' => ['/var/www/html/app/Foo.php', 'invalid_file_path'],
            'sanitize non-app path blocked' => ['tests/Foo.php', 'invalid_file_path'],
            'sanitize missing file blocked' => ['app/Missing.php', 'missing_file'],
        ];
        foreach ($sanitizePathCases as $name => [$file, $reason]) {
            $assert($name, function () use ($writeGz, $covWorkspace, $runSanitize, $checkSanitize, $makeXml, $file, $reason): true|string {
                $xml = $makeXml($file);
                $gz = $writeGz($covWorkspace, 'path-' . md5($file) . '.xml.gz', $xml);
                $result = $runSanitize($gz['path'], $covWorkspace . '/path-out.xml', $gz['gz_sha'], $gz['xml_sha'], 12);

                return $checkSanitize($result, false, $reason);
            });
        }

        $assert('sanitize symlink file blocked', function () use ($writeGz, $covWorkspace, $runSanitize, $checkSanitize, $makeXml): true|string {
            $link = $covWorkspace . '/app/Link.php';
            @unlink($link);
            symlink('Foo.php', $link);
            $xml = $makeXml('app/Link.php');
            $gz = $writeGz($covWorkspace, 'symlink.xml.gz', $xml);
            $result = $runSanitize($gz['path'], $covWorkspace . '/symlink-out.xml', $gz['gz_sha'], $gz['xml_sha'], 12);
            @unlink($link);

            return $checkSanitize($result, false, 'symlink_file');
        });

        $assert('sanitize >5MB gz blocked', function () use ($tmpRoot, $covWorkspace, $runSanitize, $checkSanitize): true|string {
            $path = $tmpRoot . '/too-big.xml.gz';
            file_put_contents($path, str_repeat('A', ATTESTATION_MAX_GZ_BYTES + 1));
            $gzSha = (string) hash_file('sha256', $path);
            $result = $runSanitize($path, $covWorkspace . '/big-out.xml', $gzSha, str_repeat('0', 64), 12);

            return $checkSanitize($result, false, 'gz_too_large');
        });

        $assert('sanitize >50MB decompressed blocked', function () use ($tmpRoot, $covWorkspace, $runSanitize, $checkSanitize): true|string {
            $path = $tmpRoot . '/huge.xml.gz';
            $handle = gzopen($path, 'wb9');
            if ($handle === false) {
                return 'cannot open huge gz';
            }
            $hash = hash_init('sha256');
            $chunk = str_repeat('0', 1024 * 1024);
            for ($i = 0; $i < 51; $i++) {
                gzwrite($handle, $chunk);
                hash_update($hash, $chunk);
            }
            gzclose($handle);
            $gzSha = (string) hash_file('sha256', $path);
            $xmlSha = hash_final($hash);
            $result = $runSanitize($path, $covWorkspace . '/huge-out.xml', $gzSha, $xmlSha, 12);

            return $checkSanitize($result, false, 'xml_too_large');
        });

        $assert('sanitize gz sha mismatch blocked', function () use ($validGz, $covWorkspace, $runSanitize, $checkSanitize): true|string {
            $result = $runSanitize($validGz['path'], $covWorkspace . '/gz-mismatch.xml', str_repeat('0', 64), $validGz['xml_sha'], 12);

            return $checkSanitize($result, false, 'gz_sha_mismatch');
        });

        $assert('sanitize xml sha mismatch blocked', function () use ($validGz, $covWorkspace, $runSanitize, $checkSanitize): true|string {
            $result = $runSanitize($validGz['path'], $covWorkspace . '/xml-mismatch.xml', $validGz['gz_sha'], str_repeat('0', 64), 12);

            return $checkSanitize($result, false, 'xml_sha_mismatch');
        });

        $assert('sanitize expected statements mismatch blocked', function () use ($validGz, $covWorkspace, $runSanitize, $checkSanitize): true|string {
            $result = $runSanitize($validGz['path'], $covWorkspace . '/statements-mismatch.xml', $validGz['gz_sha'], $validGz['xml_sha'], 99);

            return $checkSanitize($result, false, 'statements_mismatch');
        });

        $assert('sanitize zero statements blocked', function () use ($writeGz, $covWorkspace, $runSanitize, $checkSanitize, $makeXml): true|string {
            $xml = $makeXml('app/Foo.php', 0);
            $gz = $writeGz($covWorkspace, 'zero-statements.xml.gz', $xml);
            $result = $runSanitize($gz['path'], $covWorkspace . '/zero-statements.xml', $gz['gz_sha'], $gz['xml_sha'], null);

            return $checkSanitize($result, false, 'statements_invalid');
        });

        $assert('sanitize missing project metrics blocked', function () use ($writeGz, $covWorkspace, $runSanitize, $checkSanitize): true|string {
            $xml = '<?xml version="1.0" encoding="UTF-8"?><coverage><project><file name="app/Foo.php"/></project></coverage>';
            $gz = $writeGz($covWorkspace, 'missing-metrics.xml.gz', $xml);
            $result = $runSanitize($gz['path'], $covWorkspace . '/missing-metrics.xml', $gz['gz_sha'], $gz['xml_sha'], null);

            return $checkSanitize($result, false, 'statements_missing');
        });

        $assert('sanitize malformed XML blocked', function () use ($writeGz, $covWorkspace, $runSanitize, $checkSanitize): true|string {
            $xml = '<?xml version="1.0"?><coverage><project><file name="app/Foo.php"></project>';
            $gz = $writeGz($covWorkspace, 'malformed.xml.gz', $xml);
            $result = $runSanitize($gz['path'], $covWorkspace . '/malformed.xml', $gz['gz_sha'], $gz['xml_sha'], null);

            return $checkSanitize($result, false, 'invalid_xml');
        });
        $runV2Verify = static function (array $repo, array $payload, ?string $keyHex = null) use ($runVerify, $validKey): array {
            $keyHex = $keyHex ?? $validKey;
            $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $dir = makeTempDir('erp-note-v2');
            file_put_contents($dir . '/attestation.json', $raw);
            file_put_contents($dir . '/attestation.sig', verifySelfTestSignV2($raw, $keyHex));
            $result = $runVerify($repo, $dir, ['CI_ATTESTATION_HMAC_SECRET' => $keyHex]);
            removeDir($dir);

            return $result;
        };
        $resignReceipts = static function (array &$payload, string $keyHex): void {
            foreach ($payload['shard_receipts'] as $index => $receipt) {
                if (is_array($receipt)) {
                    $payload['shard_receipts'][$index] = verifySelfTestReceipt($receipt, $keyHex);
                }
            }
        };

        $standaloneInfraDriftPaths = [
            'scripts/ops/backup-restore-drill.sh',
            '.github/workflows/dr-backup-restore.yml',
            'tests/performance/k6/smoke.js',
        ];
        foreach ($standaloneInfraDriftPaths as $index => $driftPath) {
            $assert('main drift standalone infra allowed: ' . $driftPath, function () use ($tmpRoot, $baseFile, $runV2Verify, $checkVerify, $driftPath, $index): true|string {
                $repo = verifySelfTestCreateRepo(
                    $tmpRoot . '/repo-standalone-infra-allow-' . $index,
                    ['app/Actions/Accounts/CreateAccount.php' => str_replace('marker a', 'marker a pr', $baseFile)],
                    [$driftPath => "changed\n"],
                );
                $result = $runV2Verify($repo, verifySelfTestPayloadV2($repo));

                return $checkVerify($result, true);
            });
        }

        $nonStandaloneMainDriftChanges = [
            '.github/workflows/tests.yml' => "changed\n",
            'scripts/ci/affected-tests.php' => (string) file_get_contents(__DIR__ . '/affected-tests.php') . "\n// main drift\n",
            'composer.lock' => "changed\n",
            'app/Providers/AppServiceProvider.php' => "changed\n",
        ];
        foreach ($nonStandaloneMainDriftChanges as $driftPath => $driftContent) {
            $assert('main drift non-standalone infra/core rejected: ' . $driftPath, function () use ($tmpRoot, $baseFile, $runV2Verify, $checkVerify, $driftPath, $driftContent): true|string {
                $repo = verifySelfTestCreateRepo(
                    $tmpRoot . '/repo-standalone-infra-reject-' . md5($driftPath),
                    ['app/Actions/Accounts/CreateAccount.php' => str_replace('marker a', 'marker a pr', $baseFile)],
                    [$driftPath => $driftContent],
                );
                $result = $runV2Verify($repo, verifySelfTestPayloadV2($repo));

                return $checkVerify($result, false, 'main_core_full_or_infra_drift');
            });
        }

        $assert('main drift symlink under scripts/ops rejected', function () use ($tmpRoot, $baseFile, $runV2Verify, $checkVerify): true|string {
            $repo = verifySelfTestCreateRepo(
                $tmpRoot . '/repo-main-symlink',
                ['app/Actions/Accounts/CreateAccount.php' => str_replace('marker a', 'marker a pr', $baseFile)],
                [],
                0,
                ['scripts/ops/evil-link.sh' => 'backup-restore-drill.sh'],
            );
            $result = $runV2Verify($repo, verifySelfTestPayloadV2($repo));

            return $checkVerify($result, false, 'main_symlink_or_submodule_drift');
        });

        $assert('operations PR overlaps main operations infra drift', function () use ($tmpRoot, $runV2Verify, $checkVerify): true|string {
            $repo = verifySelfTestCreateRepo(
                $tmpRoot . '/repo-ops-overlap',
                ['app/Services/Operations/DeploymentService.php' => "<?php\nnamespace App\\Services\\Operations;\nclass DeploymentService {}\n"],
                ['scripts/ops/install-onprem.sh' => "changed\n"],
            );
            $payload = verifySelfTestPayloadV2($repo, [
                'tier' => 'module',
                'e2e_mode' => 'none',
                'pest_groups' => ['architecture', 'locale', 'operations', 'permissions'],
                'e2e_dirs' => [],
                'specs_executed' => [],
            ]);
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, false, 'module_group_overlap');
        });

        $assert('v2 module attestation passes', function () use ($tmpRoot, $baseFile, $runV2Verify, $checkVerify): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-module', [
                'app/Actions/Accounts/CreateAccount.php' => str_replace('marker a', 'marker a v2', $baseFile),
            ]);
            $result = $runV2Verify($repo, verifySelfTestPayloadV2($repo));

            return $checkVerify($result, true);
        });

        $assert('v2 module pest tests_failed rejected', function () use ($tmpRoot, $baseFile, $runV2Verify, $checkVerify): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-module-failed', [
                'app/Actions/Accounts/CreateAccount.php' => str_replace('marker a', 'marker a v2f', $baseFile),
            ]);
            $payload = verifySelfTestPayloadV2($repo, ['pest_overrides' => ['tests_failed' => 1]]);
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, false, 'pest_tests_failed');
        });

        $assert('v2 module mobile_sync required when mobile_needed', function () use ($tmpRoot, $runV2Verify, $checkVerify): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-mobile', [
                'resources/js/pages/accounts/index.tsx' => "export default function Page() { return null; }\n",
            ]);
            $result = $runV2Verify($repo, verifySelfTestPayloadV2($repo));

            return $checkVerify($result, false, 'quality_gate_failed:mobile_sync');
        });

        $assert('v2 module mobile_sync pass accepted', function () use ($tmpRoot, $runV2Verify, $checkVerify): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-mobile-pass', [
                'resources/js/pages/accounts/index.tsx' => "export default function Page() { return null; }\n",
            ]);
            $payload = verifySelfTestPayloadV2($repo, ['quality_overrides' => ['mobile_sync' => 'pass']]);
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, true);
        });

        $assert('v2 core_additive attestation passes', function () use ($tmpRoot, $runV2Verify, $checkVerify): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-additive', [
                'app/Actions/Accounts/WidgetAction.php' => "<?php\nnamespace App\\Actions\\Accounts;\nclass WidgetAction {}\n",
                'database/migrations/2027_05_01_000001_create_widgets_table.php' => "<?php\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\Schema;\nreturn new class extends Migration {\n    public function up(): void { Schema::create('widgets', function (Blueprint \$table): void { \$table->id(); }); }\n    public function down(): void { Schema::dropIfExists('widgets'); }\n};\n",
            ]);
            $payload = verifySelfTestPayloadV2($repo, [
                'tier' => 'core_additive',
                'pest_groups' => ['accounts', 'architecture', 'demo-integrity', 'locale', 'migrations', 'permissions', 'ulid'],
                'quality_overrides' => ['migrate_fresh_seed' => 'pass'],
            ]);
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, true);
        });

        $assert('v2 core_additive migrate_fresh_seed required', function () use ($tmpRoot, $runV2Verify, $checkVerify): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-additive-migrate', [
                'app/Actions/Accounts/WidgetAction.php' => "<?php\nnamespace App\\Actions\\Accounts;\nclass WidgetAction {}\n",
                'database/migrations/2027_05_01_000001_create_widgets_table.php' => "<?php\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\Schema;\nreturn new class extends Migration {\n    public function up(): void { Schema::create('widgets', function (Blueprint \$table): void { \$table->id(); }); }\n    public function down(): void { Schema::dropIfExists('widgets'); }\n};\n",
            ]);
            $payload = verifySelfTestPayloadV2($repo, [
                'tier' => 'core_additive',
                'pest_groups' => ['accounts', 'architecture', 'demo-integrity', 'locale', 'migrations', 'permissions', 'ulid'],
            ]);
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, false, 'quality_gate_failed:migrate_fresh_seed');
        });

        $assert('v2 core_additive smoke spec required', function () use ($tmpRoot, $runV2Verify, $checkVerify): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-smoke', [
                'app/Actions/Accounts/WidgetAction.php' => "<?php\nnamespace App\\Actions\\Accounts;\nclass WidgetAction {}\n",
                'database/seeders/DemoWidgetSeeder.php' => "<?php\nnamespace Database\\Seeders;\nclass DemoWidgetSeeder {}\n",
            ]);
            $payload = verifySelfTestPayloadV2($repo, [
                'tier' => 'core_additive',
                'pest_groups' => ['accounts', 'architecture', 'demo-integrity', 'locale', 'permissions', 'sample-data-seeders'],
                'quality_overrides' => ['migrate_fresh_seed' => 'pass'],
            ]);
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, false, 'missing_e2e_specs');
        });

        $assert('v2 core_additive smoke spec included passes', function () use ($tmpRoot, $runV2Verify, $checkVerify): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-smoke-pass', [
                'app/Actions/Accounts/WidgetAction.php' => "<?php\nnamespace App\\Actions\\Accounts;\nclass WidgetAction {}\n",
                'database/seeders/DemoWidgetSeeder.php' => "<?php\nnamespace Database\\Seeders;\nclass DemoWidgetSeeder {}\n",
            ]);
            $payload = verifySelfTestPayloadV2($repo, [
                'tier' => 'core_additive',
                'pest_groups' => ['accounts', 'architecture', 'demo-integrity', 'locale', 'permissions', 'sample-data-seeders'],
                'quality_overrides' => ['migrate_fresh_seed' => 'pass'],
                'specs_executed' => [
                    'tests/e2e/accounts/account.spec.ts',
                    'tests/e2e/misc/login-dashboard.spec.ts',
                    'tests/e2e/misc/i18n-shell-id.spec.ts',
                ],
            ]);
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, true);
        });

        $assert('v2 core_full full attestation passes', function () use ($tmpRoot, $runV2Verify, $checkVerify, $validKey): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-corefull', [
                'app/Support/CoreThing.php' => "<?php\nnamespace App\\Support;\nclass CoreThing {}\n",
            ]);
            $payload = verifySelfTestCoreFullPayload($repo, $validKey, true);
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, true);
        });

        $assert('v2 core_full without E2E passes', function () use ($tmpRoot, $runV2Verify, $checkVerify, $validKey): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-corefull-noe2e', [
                'app/Exports/CustomFields/CustomFieldDefinitionExport.php' => "<?php\nnamespace App\\Exports\\CustomFields;\nclass CustomFieldDefinitionExport {}\n",
            ]);
            $payload = verifySelfTestCoreFullPayload($repo, $validKey, false);
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, true);
        });

        $assert('v2 core_full bad receipt signature rejected', function () use ($tmpRoot, $runV2Verify, $checkVerify, $validKey): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-badsig', [
                'app/Support/CoreThing.php' => "<?php\nnamespace App\\Support;\nclass CoreThing {}\n",
            ]);
            $payload = verifySelfTestCoreFullPayload($repo, $validKey, true);
            $payload['shard_receipts'][0]['signature'] = str_repeat('0', 64);
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, false, 'shard_receipt_signature');
        });

        $assert('v2 core_full missing shard rejected', function () use ($tmpRoot, $runV2Verify, $checkVerify, $validKey): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-missingshard', [
                'app/Support/CoreThing.php' => "<?php\nnamespace App\\Support;\nclass CoreThing {}\n",
            ]);
            $payload = verifySelfTestCoreFullPayload($repo, $validKey, true);
            array_pop($payload['shard_receipts']);
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, false, 'shard_receipt_count');
        });

        $assert('v2 core_full receipt tests_failed rejected', function () use ($tmpRoot, $runV2Verify, $checkVerify, $validKey): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-receiptfail', [
                'app/Support/CoreThing.php' => "<?php\nnamespace App\\Support;\nclass CoreThing {}\n",
            ]);
            $payload = verifySelfTestCoreFullPayload($repo, $validKey, true);
            $payload['shard_receipts'][0]['tests_failed'] = 1;
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, false, 'shard_receipt_tests');
        });

        $assert('v2 core_full manifest mismatch rejected', function () use ($tmpRoot, $runV2Verify, $checkVerify, $validKey): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-manifest', [
                'app/Support/CoreThing.php' => "<?php\nnamespace App\\Support;\nclass CoreThing {}\n",
            ]);
            $payload = verifySelfTestCoreFullPayload($repo, $validKey, true);
            $payload['shard_receipts'][1]['shard_manifest_sha256'] = str_repeat('c', 64);
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, false, 'shard_receipt_manifest_mismatch');
        });

        $assert('v2 core_full sum mismatch rejected', function () use ($tmpRoot, $runV2Verify, $checkVerify, $validKey): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-sum', [
                'app/Support/CoreThing.php' => "<?php\nnamespace App\\Support;\nclass CoreThing {}\n",
            ]);
            $payload = verifySelfTestCoreFullPayload($repo, $validKey, true);
            $payload['gates']['pest']['tests_passed']++;
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, false, 'shard_receipt_sum_mismatch');
        });

        $assert('v2 core_full below test file count rejected', function () use ($tmpRoot, $runV2Verify, $checkVerify, $validKey, $resignReceipts): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-belowfiles', [
                'app/Support/CoreThing.php' => "<?php\nnamespace App\\Support;\nclass CoreThing {}\n",
            ]);
            $payload = verifySelfTestCoreFullPayload($repo, $validKey, true);
            foreach ($payload['shard_receipts'] as $index => $receipt) {
                $payload['shard_receipts'][$index]['tests_passed'] = 1;
            }
            $resignReceipts($payload, $validKey);
            $payload['gates']['pest']['tests_passed'] = count($payload['gates']['pest']['shards_executed']);
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, false, 'pest_tests_below_test_files');
        });

        $assert('v2 core_full pest mode not full rejected', function () use ($tmpRoot, $runV2Verify, $checkVerify, $validKey): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-pestmode', [
                'app/Support/CoreThing.php' => "<?php\nnamespace App\\Support;\nclass CoreThing {}\n",
            ]);
            $payload = verifySelfTestCoreFullPayload($repo, $validKey, true);
            $payload['gates']['pest']['mode'] = 'affected';
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, false, 'pest_full_mode');
        });

        $coreFullAffectedRepo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-corefull-affected', [
            'routes/api/reports.php' => "<?php\nreturn [];\n",
        ]);

        $assert('v2 core_full full_pest=false affected mode passes', function () use ($coreFullAffectedRepo, $runV2Verify, $checkVerify, $validKey): true|string {
            $payload = verifySelfTestCoreFullAffectedPayload($coreFullAffectedRepo, $validKey, true);
            $result = $runV2Verify($coreFullAffectedRepo, $payload);

            return $checkVerify($result, true);
        });

        $assert('v2 core_full full_pest=false selective pest mode rejected', function () use ($coreFullAffectedRepo, $runV2Verify, $checkVerify, $validKey): true|string {
            $payload = verifySelfTestCoreFullPayload($coreFullAffectedRepo, $validKey, true);
            $payload['gates']['pest']['mode'] = 'selective';
            $result = $runV2Verify($coreFullAffectedRepo, $payload);

            return $checkVerify($result, false, 'pest_full_mode');
        });

        $assert('v2 core_full full_pest=false affected missing group rejected', function () use ($coreFullAffectedRepo, $runV2Verify, $checkVerify, $validKey): true|string {
            $payload = verifySelfTestCoreFullAffectedPayload($coreFullAffectedRepo, $validKey, true);
            $payload['gates']['pest']['groups_executed'] = ['architecture', 'locale'];
            $result = $runV2Verify($coreFullAffectedRepo, $payload);

            return $checkVerify($result, false, 'missing_pest_groups');
        });

        $assert('v2 core_full full_pest=false affected tests_failed rejected', function () use ($coreFullAffectedRepo, $runV2Verify, $checkVerify, $validKey): true|string {
            $payload = verifySelfTestCoreFullAffectedPayload($coreFullAffectedRepo, $validKey, true);
            $payload['gates']['pest']['tests_failed'] = 1;
            $result = $runV2Verify($coreFullAffectedRepo, $payload);

            return $checkVerify($result, false, 'pest_tests_failed');
        });

        $assert('v2 core_full full_pest=false affected missing tests_failed rejected', function () use ($coreFullAffectedRepo, $runV2Verify, $checkVerify, $validKey): true|string {
            $payload = verifySelfTestCoreFullAffectedPayload($coreFullAffectedRepo, $validKey, true);
            unset($payload['gates']['pest']['tests_failed']);
            $result = $runV2Verify($coreFullAffectedRepo, $payload);

            return $checkVerify($result, false, 'pest_tests_failed');
        });

        $assert('v2 core_full full_pest=false affected coverage statements required', function () use ($coreFullAffectedRepo, $runV2Verify, $checkVerify, $validKey): true|string {
            foreach ([null, 0] as $value) {
                $payload = verifySelfTestCoreFullAffectedPayload($coreFullAffectedRepo, $validKey, true);
                if ($value === null) {
                    unset($payload['gates']['pest']['coverage_statements_total']);
                } else {
                    $payload['gates']['pest']['coverage_statements_total'] = $value;
                }
                $check = $checkVerify($runV2Verify($coreFullAffectedRepo, $payload), false, 'coverage_statements');
                if ($check !== true) {
                    return 'value=' . var_export($value, true) . ': ' . $check;
                }
            }

            return true;
        });

        $assert('v2 core_full full_pest=false full mode remains accepted', function () use ($coreFullAffectedRepo, $runV2Verify, $checkVerify, $validKey): true|string {
            $payload = verifySelfTestCoreFullPayload($coreFullAffectedRepo, $validKey, true);
            $result = $runV2Verify($coreFullAffectedRepo, $payload);

            return $checkVerify($result, true);
        });

        $assert('v2 core_full full_pest=true affected mode rejected', function () use ($tmpRoot, $runV2Verify, $checkVerify, $validKey): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-corefull-fullpest-affected', [
                'app/Support/CoreThing.php' => "<?php\nnamespace App\\Support;\nclass CoreThing {}\n",
            ]);
            $payload = verifySelfTestCoreFullAffectedPayload($repo, $validKey, true);
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, false, 'pest_full_mode');
        });

        $assert('v2 core_full E2E union specs missing rejected', function () use ($tmpRoot, $runV2Verify, $checkVerify, $validKey, $resignReceipts): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-e2eunion', [
                'app/Support/CoreThing.php' => "<?php\nnamespace App\\Support;\nclass CoreThing {}\n",
            ]);
            $payload = verifySelfTestCoreFullPayload($repo, $validKey, true);
            foreach ($payload['shard_receipts'] as $index => $receipt) {
                if (($receipt['kind'] ?? null) === 'e2e') {
                    $payload['shard_receipts'][$index]['specs_executed'] = ['tests/e2e/accounts/account.spec.ts'];
                }
            }
            $resignReceipts($payload, $validKey);
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, false, 'e2e_full_specs_missing');
        });

        $assert('v2 core_full E2E receipt tests_failed rejected', function () use ($tmpRoot, $runV2Verify, $checkVerify, $validKey): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-e2efail', [
                'app/Support/CoreThing.php' => "<?php\nnamespace App\\Support;\nclass CoreThing {}\n",
            ]);
            $payload = verifySelfTestCoreFullPayload($repo, $validKey, true);
            foreach ($payload['shard_receipts'] as $index => $receipt) {
                if (($receipt['kind'] ?? null) === 'e2e') {
                    $payload['shard_receipts'][$index]['tests_failed'] = 1;

                    break;
                }
            }
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, false, 'shard_receipt_tests');
        });

        $assert('v2 core_full E2E mode not full rejected', function () use ($tmpRoot, $runV2Verify, $checkVerify, $validKey): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-e2emode', [
                'app/Support/CoreThing.php' => "<?php\nnamespace App\\Support;\nclass CoreThing {}\n",
            ]);
            $payload = verifySelfTestCoreFullPayload($repo, $validKey, true);
            $payload['gates']['e2e']['mode'] = 'none';
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, false, 'e2e_full_mode');
        });

        $assert('v2 payload signed with v1 prefix rejected', function () use ($tmpRoot, $baseFile, $runVerify, $checkVerify, $validKey): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-v2-wrongprefix', [
                'app/Actions/Accounts/CreateAccount.php' => str_replace('marker a', 'marker a prefix', $baseFile),
            ]);
            $payload = verifySelfTestPayloadV2($repo);
            $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $dir = makeTempDir('erp-note-wrongprefix');
            file_put_contents($dir . '/attestation.json', $raw);
            file_put_contents($dir . '/attestation.sig', verifySelfTestSign($raw, $validKey));
            $result = $runVerify($repo, $dir, ['CI_ATTESTATION_HMAC_SECRET' => $validKey]);
            removeDir($dir);

            return $checkVerify($result, false, 'schema_version');
        });

        $assert('php lint failure rejected', function () use ($tmpRoot, $runVerify, $checkVerify, $validKey): true|string {
            $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-lint', [
                'app/Actions/Accounts/Broken.php' => "<?php\nfunction broken( {\n",
            ]);
            $payload = verifySelfTestPayload($repo);
            $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $dir = makeTempDir('erp-note-lint');
            file_put_contents($dir . '/attestation.json', $raw);
            file_put_contents($dir . '/attestation.sig', verifySelfTestSign($raw, $validKey));
            $result = $runVerify($repo, $dir, ['CI_ATTESTATION_HMAC_SECRET' => $validKey]);
            removeDir($dir);

            return $checkVerify($result, false, 'php_lint_failed');
        });

        $assert('symlink git mode rejected', function () use ($tmpRoot, $runVerify, $checkVerify, $validKey): true|string {
            $repo = verifySelfTestCreateSymlinkRepo($tmpRoot . '/repo-symlink');
            $payload = verifySelfTestPayload($repo);
            $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $dir = makeTempDir('erp-note-symlink');
            file_put_contents($dir . '/attestation.json', $raw);
            file_put_contents($dir . '/attestation.sig', verifySelfTestSign($raw, $validKey));
            $result = $runVerify($repo, $dir, ['CI_ATTESTATION_HMAC_SECRET' => $validKey]);
            removeDir($dir);

            return $checkVerify($result, false, 'git_mode_forbidden');
        });

        $driftCollisionCases = [
            'seeder_drift_overlap' => [
                [
                    'app/Actions/Accounts/WidgetAction.php' => "<?php\nnamespace App\\Actions\\Accounts;\nclass WidgetAction {}\n",
                    'database/seeders/DatabaseSeeder.php' => "<?php\n\$this->call([\n    CoaSeeder::class,\n    DemoSelfTestSeeder::class,\n]);\n",
                ],
                [
                    'app/Actions/BusinessHealthCheck/OtherAction.php' => "<?php\nnamespace App\\Actions\\BusinessHealthCheck;\nclass OtherAction {}\n",
                    'database/seeders/DemoOtherSeeder.php' => "<?php\nnamespace Database\\Seeders;\nclass DemoOtherSeeder {}\n",
                ],
                'core_additive',
            ],
            'migration_table_collision' => [
                [
                    'app/Actions/Accounts/WidgetAction.php' => "<?php\nnamespace App\\Actions\\Accounts;\nclass WidgetAction {}\n",
                    'database/migrations/2027_05_01_000001_create_shared_widget_table.php' => "<?php\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\Schema;\nreturn new class extends Migration {\n    public function up(): void { Schema::create('shared_widget', function (Blueprint \$table): void { \$table->id(); }); }\n    public function down(): void { Schema::dropIfExists('shared_widget'); }\n};\n",
                ],
                [
                    'app/Actions/BusinessHealthCheck/OtherAction.php' => "<?php\nnamespace App\\Actions\\BusinessHealthCheck;\nclass OtherAction {}\n",
                    'database/migrations/2027_05_02_000001_create_shared_widget_table.php' => "<?php\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\Schema;\nreturn new class extends Migration {\n    public function up(): void { Schema::create('shared_widget', function (Blueprint \$table): void { \$table->id(); }); }\n    public function down(): void { Schema::dropIfExists('shared_widget'); }\n};\n",
                ],
                'core_additive',
            ],
            'translation_key_collision' => [
                [
                    'app/Actions/Accounts/WidgetAction.php' => "<?php\nnamespace App\\Actions\\Accounts;\nclass WidgetAction {}\n",
                    'lang/en.json' => "{\n    \"existing.key\": \"Existing\",\n    \"shared.key\": \"Shared\"\n}\n",
                ],
                [
                    'app/Actions/BusinessHealthCheck/OtherAction.php' => "<?php\nnamespace App\\Actions\\BusinessHealthCheck;\nclass OtherAction {}\n",
                    'lang/id.json' => "{\n    \"existing.key\": \"Existing\",\n    \"shared.key\": \"Shared\"\n}\n",
                ],
                'core_additive',
            ],
            'spa_route_collision' => [
                [
                    'resources/js/route-modules/modules/accounts.tsx' => "export default [{ path: '/shared-route', component: 'x' }];\n",
                ],
                [
                    'resources/js/route-modules/modules/business-health-check.tsx' => "export default [{ path: '/shared-route', component: 'y' }];\n",
                ],
                'module',
            ],
            'permission_or_menu_collision' => [
                [
                    'database/seeders/permissions/accounts.php' => "<?php\nreturn [['name' => 'shared_perm', 'display_name' => 'Shared', 'child' => []]];\n",
                ],
                [
                    'database/seeders/permissions/business-health-check.php' => "<?php\nreturn [['name' => 'shared_perm', 'display_name' => 'Shared', 'child' => []]];\n",
                ],
                'module',
            ],
            'api_route_collision' => [
                [
                    'routes/api/accounts.php' => "<?php\nRoute::get('/shared', fn () => 1);\n",
                ],
                [
                    'routes/api/business-health-check.php' => "<?php\nRoute::get('/shared', fn () => 1);\n",
                ],
                'module',
            ],
        ];
        foreach ($driftCollisionCases as $reason => [$prChanges, $mainChanges, $tier]) {
            $assert('drift ' . $reason, function () use ($tmpRoot, $reason, $prChanges, $mainChanges, $tier, $runV2Verify, $checkVerify): true|string {
                $repo = verifySelfTestCreateRepo($tmpRoot . '/repo-drift-' . $reason, $prChanges, $mainChanges);
                $options = ['tier' => $tier];
                if ($tier === 'core_additive') {
                    $options['quality_overrides'] = ['migrate_fresh_seed' => 'pass'];
                }
                if ($reason === 'spa_route_collision' || $reason === 'translation_key_collision') {
                    $options['quality_overrides']['mobile_sync'] = 'pass';
                }
                $payload = verifySelfTestPayloadV2($repo, $options);
                $result = $runV2Verify($repo, $payload);

                return $checkVerify($result, false, $reason);
            });
        }

        $assert('drift seeder_drift_overlap includes drop-in demo seeders', function () use ($tmpRoot, $runV2Verify, $checkVerify): true|string {
            $repo = verifySelfTestCreateRepo(
                $tmpRoot . '/repo-drift-dropin-demo-seeder',
                [
                    'app/Actions/Accounts/WidgetAction.php' => "<?php\nnamespace App\\Actions\\Accounts;\nclass WidgetAction {}\n",
                    'database/seeders/demo/widget.php' => "<?php\nreturn new class extends \\Illuminate\\Database\\Seeder {};\n",
                ],
                [
                    'app/Actions/BusinessHealthCheck/OtherAction.php' => "<?php\nnamespace App\\Actions\\BusinessHealthCheck;\nclass OtherAction {}\n",
                    'database/seeders/demo/other.php' => "<?php\nreturn new class extends \\Illuminate\\Database\\Seeder {};\n",
                ],
            );
            $payload = verifySelfTestPayloadV2($repo, [
                'tier' => 'core_additive',
                'pest_groups' => ['accounts', 'architecture', 'demo-integrity', 'locale', 'permissions', 'sales-o2c-demo-seeder', 'sample-data-seeders'],
                'e2e_dirs' => ['accounts'],
                'specs_executed' => [
                    'tests/e2e/accounts/account.spec.ts',
                    'tests/e2e/misc/login-dashboard.spec.ts',
                    'tests/e2e/misc/i18n-shell-id.spec.ts',
                ],
                'quality_overrides' => ['migrate_fresh_seed' => 'pass'],
            ]);
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, false, 'seeder_drift_overlap');
        });

        $assert('v2 core_full main distance >5 rejected', function () use ($tmpRoot, $runV2Verify, $checkVerify, $validKey): true|string {
            $repo = verifySelfTestCreateRepo(
                $tmpRoot . '/repo-v2-cf-distance',
                ['app/Support/CoreThing.php' => "<?php\nnamespace App\\Support;\nclass CoreThing {}\n"],
                [],
                6,
            );
            $payload = verifySelfTestCoreFullPayload($repo, $validKey, true);
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, false, 'main_too_far');
        });

        $assert('v2 module main distance 16 allowed', function () use ($tmpRoot, $baseFile, $runV2Verify, $checkVerify): true|string {
            $repo = verifySelfTestCreateRepo(
                $tmpRoot . '/repo-v2-distance-ok',
                ['app/Actions/Accounts/CreateAccount.php' => str_replace('marker a', 'marker a dist', $baseFile)],
                [],
                16,
            );
            $result = $runV2Verify($repo, verifySelfTestPayloadV2($repo));

            return $checkVerify($result, true);
        });

        $assert('v2 core_full main drift infra rejected', function () use ($tmpRoot, $runV2Verify, $checkVerify, $validKey): true|string {
            $repo = verifySelfTestCreateRepo(
                $tmpRoot . '/repo-v2-cf-infra',
                ['app/Support/CoreThing.php' => "<?php\nnamespace App\\Support;\nclass CoreThing {}\n"],
                ['.sonarcloud.properties' => "sonar.projectKey=changed\n"],
            );
            $payload = verifySelfTestCoreFullPayload($repo, $validKey, true);
            $result = $runV2Verify($repo, $payload);

            return $checkVerify($result, false, 'main_core_full_or_infra_drift');
        });

        $cloverDir = $tmpRoot . '/clover-merge';
        mkdir($cloverDir, 0700, true);
        $cloverShard1 = $cloverDir . '/shard1.xml';
        $cloverShard2 = $cloverDir . '/shard2.xml';
        $cloverOut = $cloverDir . '/merged.xml';
        file_put_contents($cloverShard1, '<?xml version="1.0" encoding="UTF-8"?><coverage><project><package name="App">'
            . '<file name="app/Foo.php"><line num="1" type="stmt" count="1"/><line num="2" type="stmt" count="0"/>'
            . '<line num="3" type="method" name="foo" count="1"/><metrics statements="99" coveredstatements="99"/></file>'
            . '</package></project></coverage>');
        file_put_contents($cloverShard2, '<?xml version="1.0" encoding="UTF-8"?><coverage><project><package name="App">'
            . '<file name="app/Foo.php"><line num="1" type="stmt" count="2"/><line num="4" type="stmt" count="1"/>'
            . '<line num="3" type="method" name="foo" count="2"/><metrics statements="99" coveredstatements="99"/></file>'
            . '<file name="app/Bar.php"><line num="1" type="stmt" count="0"/></file>'
            . '</package></project></coverage>');

        $assert('merge-clover sums statements and methods', function () use ($cloverShard1, $cloverShard2, $cloverOut): true|string {
            $result = mergeCloverXmlFiles([$cloverShard1, $cloverShard2], $cloverOut);
            if (! $result['ok']) {
                return 'merge failed: ' . $result['reason'];
            }
            if ($result['statements'] !== 4 || $result['files'] !== 2) {
                return 'unexpected counts: ' . json_encode($result);
            }
            $xml = (string) file_get_contents($cloverOut);
            if (! str_contains($xml, 'num="1" type="stmt" count="3"')) {
                return 'stmt line 1 count not summed';
            }
            if (! str_contains($xml, 'num="3" type="method" name="foo" count="3"')) {
                return 'method line count not summed/preserved';
            }
            if (! str_contains($xml, 'statements="4" coveredstatements="2"')) {
                return 'project metrics not recomputed: ' . $xml;
            }

            return true;
        });

        $assert('merge-clover invalid path rejected', function () use ($cloverDir): true|string {
            $input = $cloverDir . '/invalid-path.xml';
            file_put_contents($input, '<?xml version="1.0"?><coverage><project><package><file name="app/../Foo.php"><line num="1" type="stmt" count="1"/></file></package></project></coverage>');
            $result = mergeCloverXmlFiles([$input], $cloverDir . '/invalid-out.xml');

            return $result['ok'] === false && $result['reason'] === 'invalid_file_path' ? true : json_encode($result);
        });

        $assert('merge-clover DOCTYPE blocked', function () use ($cloverDir): true|string {
            $input = $cloverDir . '/doctype.xml';
            file_put_contents($input, '<!DOCTYPE coverage [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><coverage><project><package><file name="app/Foo.php"/></package></project></coverage>');
            $result = mergeCloverXmlFiles([$input], $cloverDir . '/doctype-out.xml');

            return $result['ok'] === false && $result['reason'] === 'forbidden_xml_construct' ? true : json_encode($result);
        });

        $assert('merge-clover malformed XML rejected', function () use ($cloverDir): true|string {
            $input = $cloverDir . '/malformed-merge.xml';
            file_put_contents($input, '<?xml version="1.0"?><coverage><project><package><file name="app/Foo.php"></package></project></coverage>');
            $result = mergeCloverXmlFiles([$input], $cloverDir . '/malformed-out.xml');

            return $result['ok'] === false && $result['reason'] === 'invalid_xml' ? true : json_encode($result);
        });

        $cloverXmlForFiles = static function (array $files): string {
            $xml = '<?xml version="1.0" encoding="UTF-8"?><coverage><project><package name="App">';
            $totalStatements = 0;
            $totalCovered = 0;
            foreach ($files as $name => $spec) {
                $lines = $spec['lines'] ?? [];
                $statements = $spec['statements'] ?? count(array_filter($lines, static fn (array $line): bool => $line[1] === 'stmt'));
                $covered = $spec['covered'] ?? count(array_filter($lines, static fn (array $line): bool => $line[1] === 'stmt' && $line[2] >= 1));
                $xml .= '<file name="' . htmlspecialchars($name, ENT_QUOTES | ENT_XML1) . '">';
                foreach ($lines as [$num, $type, $count]) {
                    $xml .= '<line num="' . $num . '" type="' . $type . '" count="' . $count . '"/>';
                }
                $xml .= '<metrics statements="' . $statements . '" coveredstatements="' . $covered . '"/></file>';
                $totalStatements += $statements;
                $totalCovered += $covered;
            }
            $xml .= '</package><metrics statements="' . $totalStatements . '" coveredstatements="' . $totalCovered . '"/></project></coverage>';

            return $xml;
        };
        $runChangedSanitize = static function (array $repo, string $xml, string $tag) use ($tmpRoot): array {
            $gzPath = $tmpRoot . '/changed-' . $tag . '.xml.gz';
            $handle = gzopen($gzPath, 'wb9');
            gzwrite($handle, $xml);
            gzclose($handle);
            $gzSha = (string) hash_file('sha256', $gzPath);
            $xmlSha = hash('sha256', $xml);

            return sanitizeCoverage(
                $gzPath,
                $repo['workspace'] . '/coverage-out-' . $tag . '.xml',
                $gzSha,
                $xmlSha,
                null,
                $repo['workspace'],
                [
                    'require_changed_app_files' => true,
                    'base_sha' => $repo['base_sha'],
                    'head_sha' => $repo['head_sha'],
                ],
            );
        };
        $changedBaseFiles = [
            'phpunit.xml' => '<?xml version="1.0"?><phpunit><source><include><directory>app</directory></include><exclude><file>app/Providers/FortifyServiceProvider.php</file></exclude></source></phpunit>',
            'app/Foo.php' => "<?php\n\nclass Foo\n{\n    public function bar(): int\n    {\n        return 1;\n    }\n}\n",
            'app/Other.php' => "<?php\n\nclass Other\n{\n    public function ok(): int\n    {\n        return 1;\n    }\n}\n",
        ];
        $fooCoveredXml = $cloverXmlForFiles([
            'app/Foo.php' => ['lines' => [[1, 'stmt', 1], [2, 'stmt', 1]]],
        ]);

        $assert('sanitize changed app files exempt interface enum abstract trait', function () use ($tmpRoot, $changedBaseFiles, $fooCoveredXml, $runChangedSanitize, $checkSanitize): true|string {
            $repo = verifySelfTestCreateFeatureRepo($tmpRoot . '/repo-changed-exempt', $changedBaseFiles, [
                'app/Foo.php' => str_replace('return 1;', 'return 2;', $changedBaseFiles['app/Foo.php']),
                'app/Contracts/Marker.php' => "<?php\ninterface Marker { public function run(): void; }\n",
                'app/Enums/Status.php' => "<?php\nenum Status { case Open; case Closed; }\n",
                'app/Support/AbstractMarker.php' => "<?php\nabstract class AbstractMarker { abstract public function run(): void; }\n",
                'app/Support/TraitMarker.php' => "<?php\ntrait TraitMarker {}\n",
                'app/Providers/FortifyServiceProvider.php' => "<?php\nclass FortifyServiceProvider { public function boot(): void { return; } }\n",
            ]);
            $result = $runChangedSanitize($repo, $fooCoveredXml, 'exempt');

            return $checkSanitize($result, true);
        });

        $assert('sanitize promoted constructor property requires coverage', function () use ($tmpRoot, $changedBaseFiles, $fooCoveredXml, $runChangedSanitize, $checkSanitize): true|string {
            $repo = verifySelfTestCreateFeatureRepo($tmpRoot . '/repo-changed-promoted', $changedBaseFiles, [
                'app/Dto/Promoted.php' => "<?php\nclass Promoted { public function __construct(private string \$name) {} }\n",
            ]);
            $result = $runChangedSanitize($repo, $fooCoveredXml, 'promoted');

            return $checkSanitize($result, false, 'changed_app_file_missing_coverage');
        });

        $assert('sanitize enum with method requires coverage', function () use ($tmpRoot, $changedBaseFiles, $fooCoveredXml, $runChangedSanitize, $checkSanitize): true|string {
            $repo = verifySelfTestCreateFeatureRepo($tmpRoot . '/repo-changed-enum', $changedBaseFiles, [
                'app/Enums/ActiveStatus.php' => "<?php\nenum ActiveStatus { case On; public function label(): string { return 'on'; } }\n",
            ]);
            $result = $runChangedSanitize($repo, $fooCoveredXml, 'enum');

            return $checkSanitize($result, false, 'changed_app_file_missing_coverage');
        });

        $assert('sanitize stale clover line count rejected', function () use ($tmpRoot, $changedBaseFiles, $cloverXmlForFiles, $runChangedSanitize, $checkSanitize): true|string {
            $repo = verifySelfTestCreateFeatureRepo($tmpRoot . '/repo-changed-stale', $changedBaseFiles, [
                'app/Foo.php' => str_replace('return 1;', 'return 3;', $changedBaseFiles['app/Foo.php']),
            ]);
            $xml = $cloverXmlForFiles([
                'app/Foo.php' => ['lines' => [[10, 'stmt', 1]]],
            ]);
            $result = $runChangedSanitize($repo, $xml, 'stale');

            return $checkSanitize($result, false, 'stale_coverage_line');
        });

        $assert('sanitize new non-model file uncovered rejected', function () use ($tmpRoot, $changedBaseFiles, $cloverXmlForFiles, $runChangedSanitize, $checkSanitize): true|string {
            $repo = verifySelfTestCreateFeatureRepo($tmpRoot . '/repo-changed-new-uncovered', $changedBaseFiles, [
                'app/Services/NewThing.php' => "<?php\nclass NewThing { public function run(): int { return 1; } }\n",
            ]);
            $xml = $cloverXmlForFiles([
                'app/Services/NewThing.php' => ['lines' => [[1, 'stmt', 0]], 'statements' => 1, 'covered' => 0],
            ]);
            $result = $runChangedSanitize($repo, $xml, 'new-uncovered');

            return $checkSanitize($result, false, 'changed_app_file_uncovered');
        });

        $assert('sanitize new model uncovered allowed', function () use ($tmpRoot, $changedBaseFiles, $cloverXmlForFiles, $runChangedSanitize, $checkSanitize): true|string {
            $repo = verifySelfTestCreateFeatureRepo($tmpRoot . '/repo-changed-model', $changedBaseFiles, [
                'app/Models/NewModel.php' => "<?php\nclass NewModel { public function run(): int { return 1; } }\n",
            ]);
            $xml = $cloverXmlForFiles([
                'app/Models/NewModel.php' => ['lines' => [[1, 'stmt', 0]], 'statements' => 1, 'covered' => 0],
            ]);
            $result = $runChangedSanitize($repo, $xml, 'new-model');

            return $checkSanitize($result, true);
        });

        $assert('sanitize changed app file missing coverage rejected', function () use ($tmpRoot, $changedBaseFiles, $cloverXmlForFiles, $runChangedSanitize, $checkSanitize): true|string {
            $repo = verifySelfTestCreateFeatureRepo($tmpRoot . '/repo-changed-missing', $changedBaseFiles, [
                'app/Foo.php' => str_replace('return 1;', 'return 4;', $changedBaseFiles['app/Foo.php']),
            ]);
            $xml = $cloverXmlForFiles([
                'app/Other.php' => ['lines' => [[1, 'stmt', 1]]],
            ]);
            $result = $runChangedSanitize($repo, $xml, 'missing');

            return $checkSanitize($result, false, 'changed_app_file_missing_coverage');
        });
    } finally {
        removeDir($tmpRoot);
    }

    if ($failures === 0) {
        echo "verify-attestation self-test: OK ({$caseCount} cases)\n";

        return 0;
    }
    echo "verify-attestation self-test: {$failures} failure(s) in {$caseCount} cases\n";

    return 1;
}

function printUsage(): void
{
    fwrite(STDERR, <<<'TXT'
Usage:
  php scripts/ci/verify-attestation.php --verify --workspace DIR --note-dir DIR \
      --base-sha SHA --head-sha SHA --base-ref REF --repository OWNER/REPO [--github-output FILE]
  php scripts/ci/verify-attestation.php --sanitize-coverage --gz FILE --out FILE \
      --expected-gz-sha256 HEX --expected-xml-sha256 HEX [--expected-statements N] [--workspace DIR] \
      [--base-sha SHA --head-sha SHA --require-changed-app-files]
  php scripts/ci/verify-attestation.php --merge-clover --out FILE SHARD1.xml [SHARD2.xml ...]
  php scripts/ci/verify-attestation.php --self-test

TXT);
}

[$options, $flags] = parseCliArgs($argv);

if (isset($flags['help'])) {
    printUsage();
    exit(0);
}

if (isset($flags['self-test'])) {
    exit(runVerifySelfTest());
}

if (isset($flags['verify'])) {
    $githubOutput = $options['github-output'] ?? getenv('GITHUB_OUTPUT');
    if (! is_string($githubOutput) || $githubOutput === '') {
        $githubOutput = null;
    }
    $env = [
        'CI_ATTESTATION_HMAC_SECRET' => getenv('CI_ATTESTATION_HMAC_SECRET'),
        'CI_ATTESTATION_HMAC_SECRET_PREV' => getenv('CI_ATTESTATION_HMAC_SECRET_PREV'),
    ];
    $result = verifyAttestation([
        'workspace' => $options['workspace'] ?? (getenv('GITHUB_WORKSPACE') ?: getcwd()),
        'note_dir' => $options['note-dir'] ?? '',
        'base_sha' => $options['base-sha'] ?? (getenv('BASE_SHA') ?: ''),
        'head_sha' => $options['head-sha'] ?? (getenv('HEAD_SHA') ?: ''),
        'base_ref' => $options['base-ref'] ?? (getenv('GITHUB_BASE_REF') ?: ''),
        'repository' => $options['repository'] ?? (getenv('GITHUB_REPOSITORY') ?: ''),
    ], $env);
    exit(emitVerifyResult($result, $githubOutput));
}

if (isset($flags['sanitize-coverage'])) {
    $gz = (string) ($options['gz'] ?? '');
    $out = (string) ($options['out'] ?? '');
    $expectedGz = (string) ($options['expected-gz-sha256'] ?? '');
    $expectedXml = (string) ($options['expected-xml-sha256'] ?? '');
    $workspace = (string) ($options['workspace'] ?? (getenv('GITHUB_WORKSPACE') ?: getcwd()));
    if ($gz === '' || $out === '' || $expectedGz === '' || $expectedXml === '') {
        printUsage();
        exit(2);
    }
    $expectedStatementsRaw = trim((string) ($options['expected-statements'] ?? ''));
    $expectedStatements = null;
    if ($expectedStatementsRaw !== '') {
        if (preg_match('/\A[0-9]+\z/', $expectedStatementsRaw) !== 1) {
            fwrite(STDERR, "sanitize-coverage: invalid --expected-statements\n");
            exit(2);
        }
        $expectedStatements = (int) $expectedStatementsRaw;
    }
    $result = sanitizeCoverage($gz, $out, $expectedGz, $expectedXml, $expectedStatements, $workspace, [
        'require_changed_app_files' => isset($flags['require-changed-app-files']),
        'base_sha' => (string) ($options['base-sha'] ?? (getenv('BASE_SHA') ?: '')),
        'head_sha' => (string) ($options['head-sha'] ?? (getenv('HEAD_SHA') ?: '')),
    ]);
    if (! $result['ok']) {
        fwrite(STDERR, 'sanitize-coverage: FAILED (' . $result['reason'] . ")\n");
        exit(1);
    }
    echo 'sanitize-coverage: OK (statements=' . $result['statements'] . ', files=' . $result['files'] . ")\n";
    exit(0);
}

if (isset($flags['merge-clover'])) {
    $out = (string) ($options['out'] ?? '');
    $inputs = $options['_positional'] ?? [];
    if ($out === '' || ! is_array($inputs) || $inputs === []) {
        printUsage();
        exit(2);
    }
    $workspace = (string) ($options['workspace'] ?? '');
    $result = mergeCloverXmlFiles(array_values(array_map('strval', $inputs)), $out, $workspace);
    if (! $result['ok']) {
        fwrite(STDERR, 'merge-clover: FAILED (' . $result['reason'] . ")\n");
        exit(1);
    }
    echo 'merge-clover: OK (statements=' . $result['statements'] . ', files=' . $result['files'] . ")\n";
    exit(0);
}

printUsage();
exit(2);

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
const ATTESTATION_MAX_JSON_BYTES = 65536;
const ATTESTATION_SIG_PATTERN = '/\A[0-9a-f]{64}\z/';
const ATTESTATION_KEY_PATTERN = '/\A[0-9a-f]{64}\z/i';
const ATTESTATION_HMAC_PREFIX = "erp-ci-attestation-v1\n";
const ATTESTATION_MAX_GZ_BYTES = 5 * 1024 * 1024;
const ATTESTATION_MAX_XML_BYTES = 50 * 1024 * 1024;
const ATTESTATION_MAX_AGE_PAST = 7200;
const ATTESTATION_MAX_AGE_FUTURE = 300;
const ATTESTATION_MAX_MAIN_DISTANCE = 15;
const ATTESTATION_MANDATORY_GROUPS = ['architecture', 'locale', 'permissions'];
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

function attestationFail(string $reason): array
{
    return [
        'attested' => false,
        'reason' => $reason,
        'coverage_xml_sha256' => null,
        'coverage_gz_sha256' => null,
        'coverage_statements_total' => null,
    ];
}

function attestationOk(string $xmlSha, string $gzSha, int $statements): array
{
    return [
        'attested' => true,
        'reason' => 'ok',
        'coverage_xml_sha256' => $xmlSha,
        'coverage_gz_sha256' => $gzSha,
        'coverage_statements_total' => $statements,
    ];
}

/**
 * @param  list<string>  $command
 * @return array{code:int,out:string,err:string}
 */
function runProcess(array $command, ?string $cwd = null): array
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
 * @param  list<string>  $files
 * @return array{full_pest:bool,full_e2e:bool,tier:?string,e2e_mode:?string,pest_groups:list<string>,e2e_dirs:list<string>}|null
 */
function runAffectedMapper(string $workspace, string $mapperScript, array $files, string $tmpDir, string $tag): ?array
{
    $listFile = $tmpDir . '/changed-' . $tag . '.txt';
    if (file_put_contents($listFile, $files === [] ? '' : implode("\n", $files) . "\n") === false) {
        return null;
    }
    $result = runProcess(['php', $mapperScript, '--files', $listFile, '--repo', $workspace]);
    if ($result['code'] !== 0) {
        return null;
    }
    try {
        $json = json_decode($result['out'], true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return null;
    }
    if (! is_array($json)) {
        return null;
    }
    if ($files !== [] && (! array_key_exists('full_pest', $json) || ! array_key_exists('full_e2e', $json))) {
        return null;
    }

    return [
        'full_pest' => (bool) ($json['full_pest'] ?? false),
        'full_e2e' => (bool) ($json['full_e2e'] ?? false),
        'tier' => isset($json['tier']) && is_string($json['tier']) ? $json['tier'] : null,
        'e2e_mode' => isset($json['e2e_mode']) && is_string($json['e2e_mode']) ? $json['e2e_mode'] : null,
        'pest_groups' => is_array($json['pest_groups'] ?? null) ? array_values(array_map('strval', $json['pest_groups'])) : [],
        'e2e_dirs' => is_array($json['e2e_dirs'] ?? null) ? array_values(array_map('strval', $json['e2e_dirs'])) : [],
    ];
}

/**
 * @param  list<string>  $dirs
 * @return list<string>|null
 */
function runE2eSelect(string $workspace, string $selectScript, array $dirs): ?array
{
    if ($dirs === []) {
        return null;
    }
    foreach ($dirs as $dir) {
        if (preg_match('/\A[a-z0-9-]+\z/', $dir) !== 1) {
            return null;
        }
    }
    $result = runProcess([
        'bash',
        $selectScript,
        '--root',
        $workspace,
        '--mode',
        'selective',
        '--dirs',
        implode(' ', $dirs),
    ]);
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

    // Verify the detached HMAC over the raw JSON bytes BEFORE json_decode().
    $verified = false;
    foreach ($keys as $keyBytes) {
        $expected = hash_hmac('sha256', ATTESTATION_HMAC_PREFIX . $rawJson, $keyBytes);
        if (hash_equals($expected, $signature)) {
            $verified = true;

            break;
        }
    }
    if (! $verified) {
        return attestationFail('hmac_mismatch');
    }

    try {
        $payload = json_decode($rawJson, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return attestationFail('invalid_json');
    }
    if (! is_array($payload)) {
        return attestationFail('invalid_json');
    }
    if (($payload['schema_version'] ?? null) !== ATTESTATION_SCHEMA_VERSION) {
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
    if (($payload['tier'] ?? null) !== 'module') {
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

        $mainDrift = $mergeBaseSha !== $baseSha;
        $mainMapper = null;
        if ($mainDrift) {
            $mergeTree = gitRun($workspace, ['merge-tree', '--write-tree', $baseSha, $headSha]);
            if ($mergeTree['code'] !== 0) {
                return attestationFail('merge_conflict');
            }
            $distance = gitTrim($workspace, ['rev-list', '--count', $mergeBaseSha . '..' . $baseSha]);
            if ($distance === null || ! ctype_digit($distance)) {
                return attestationFail('main_distance_failed');
            }
            if ((int) $distance > ATTESTATION_MAX_MAIN_DISTANCE) {
                return attestationFail('main_too_far');
            }
            $mainFiles = gitDiffFiles($workspace, $mergeBaseSha, $baseSha);
            $prDriftFiles = gitDiffFiles($workspace, $mergeBaseSha, $headSha);
            if ($mainFiles === null || $prDriftFiles === null) {
                return attestationFail('diff_failed');
            }
            if (array_intersect($mainFiles, $prDriftFiles) !== []) {
                return attestationFail('file_overlap');
            }
            $mainMapper = runAffectedMapper($workspace, $mapperScript, $mainFiles, $tmpDir, 'main');
            if ($mainMapper === null) {
                return attestationFail('main_mapper_failed');
            }
            if ($mainMapper['full_pest'] || $mainMapper['full_e2e']) {
                return attestationFail('main_full_change');
            }
        }

        $prFiles = gitDiffFiles($workspace, $mergeBaseSha, $headSha);
        if ($prFiles === null) {
            return attestationFail('pr_diff_failed');
        }
        $prMapper = runAffectedMapper($workspace, $mapperScript, $prFiles, $tmpDir, 'pr');
        if ($prMapper === null) {
            return attestationFail('pr_mapper_failed');
        }
        if ($prMapper['tier'] !== 'module') {
            return attestationFail('pr_tier_not_module');
        }
        if ($mainDrift && $mainMapper !== null) {
            $mainGroups = array_values(array_diff($mainMapper['pest_groups'], ATTESTATION_MANDATORY_GROUPS));
            $prGroups = array_values(array_diff($prMapper['pest_groups'], ATTESTATION_MANDATORY_GROUPS));
            if (array_intersect($mainGroups, $prGroups) !== []) {
                return attestationFail('module_group_overlap');
            }
            if (array_intersect($mainMapper['e2e_dirs'], $prMapper['e2e_dirs']) !== []) {
                return attestationFail('module_e2e_overlap');
            }
        }

        $requiredGroups = $prMapper['pest_groups'];
        if ($requiredGroups === []) {
            return attestationFail('no_required_pest_groups');
        }
        $requiredE2eMode = $prMapper['e2e_mode'];
        if (! is_string($requiredE2eMode) || ! in_array($requiredE2eMode, ['none', 'selective'], true)) {
            $requiredE2eMode = $prMapper['e2e_dirs'] === [] ? 'none' : 'selective';
        }
        $payloadE2eMode = $payload['e2e_mode'] ?? null;
        if (! is_string($payloadE2eMode) || ! in_array($payloadE2eMode, ['none', 'selective'], true)) {
            return attestationFail('payload_e2e_mode');
        }
        if ($payloadE2eMode !== $requiredE2eMode) {
            return attestationFail('e2e_mode_mismatch');
        }

        $pestGates = $gates['pest'] ?? null;
        if (! is_array($pestGates)) {
            return attestationFail('pest_gates_missing');
        }
        $executedGroups = $pestGates['groups_executed'] ?? null;
        if (! isStringList($executedGroups)) {
            return attestationFail('pest_groups_invalid');
        }
        if (array_diff($requiredGroups, $executedGroups) !== []) {
            return attestationFail('missing_pest_groups');
        }
        $testsPassed = $pestGates['tests_passed'] ?? null;
        if (! is_int($testsPassed) || $testsPassed < 1) {
            return attestationFail('pest_tests_passed');
        }
        $statements = $pestGates['coverage_statements_total'] ?? null;
        if (! is_int($statements) || $statements < 1) {
            return attestationFail('coverage_statements');
        }

        if ($requiredE2eMode === 'selective') {
            $e2eDirs = $prMapper['e2e_dirs'];
            if ($e2eDirs === []) {
                return attestationFail('no_required_e2e_dirs');
            }
            $selectScript = extractBaseScript($workspace, $baseSha, 'scripts/ci/e2e-select.sh', $tmpDir);
            if ($selectScript === null) {
                return attestationFail('base_e2e_select_missing');
            }
            $requiredSpecs = runE2eSelect($workspace, $selectScript, $e2eDirs);
            if ($requiredSpecs === null) {
                return attestationFail('e2e_select_failed');
            }
            if ($requiredSpecs === []) {
                return attestationFail('no_required_e2e_specs');
            }
            $e2eGates = $gates['e2e'] ?? null;
            if (! is_array($e2eGates)) {
                return attestationFail('e2e_gates_missing');
            }
            $executedSpecs = $e2eGates['specs_executed'] ?? null;
            if (! isStringList($executedSpecs)) {
                return attestationFail('e2e_specs_invalid');
            }
            if (array_diff($requiredSpecs, $executedSpecs) !== []) {
                return attestationFail('missing_e2e_specs');
            }
            $e2eTestsPassed = $e2eGates['tests_passed'] ?? null;
            if (! is_int($e2eTestsPassed) || $e2eTestsPassed < 1) {
                return attestationFail('e2e_tests_passed');
            }
            $e2eTestsFailed = $e2eGates['tests_failed'] ?? null;
            if (! is_int($e2eTestsFailed) || $e2eTestsFailed !== 0) {
                return attestationFail('e2e_tests_failed');
            }
        }

        return attestationOk($coverageXmlSha, $coverageGzSha, $statements);
    } finally {
        removeDir($tmpDir);
    }
}

/**
 * @return array{ok:bool,reason:string,statements:?int,files:int}
 */
function sanitizeCoverage(string $gzPath, string $outPath, string $expectedGzSha, string $expectedXmlSha, ?int $expectedStatements, string $workspace): array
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

    $forbidden = '/<!(DOCTYPE|ENTITY)|<\?xml-stylesheet|<xi:include/i';
    $fh = @fopen($tmp, 'rb');
    if ($fh === false) {
        @unlink($tmp);

        return $fail('temp_open_failed');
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
    if ($bad) {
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
    while ($reader->read()) {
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
        if (in_array($name, ['self-test', 'verify', 'sanitize-coverage', 'help'], true)) {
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
    $lines = [
        'attested=' . ($result['attested'] ? 'true' : 'false'),
        'attest_coverage_xml_sha256=' . (string) ($result['coverage_xml_sha256'] ?? ''),
        'attest_coverage_gz_sha256=' . (string) ($result['coverage_gz_sha256'] ?? ''),
        'attest_coverage_statements=' . ($result['coverage_statements_total'] !== null ? (string) $result['coverage_statements_total'] : ''),
        'attest_reason=' . $reason,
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

function verifySelfTestCreateRepo(string $dir, array $prChanges = [], array $mainChanges = [], int $mainExtraCommits = 0): array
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
        'tests/e2e/accounts/account.spec.ts' => "test('account', async () => {});\n",
        'tests/e2e/ui-only/ui.spec.ts' => "test('ui-only', async () => {});\n",
    ];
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
    if ($mainChanges !== []) {
        $writeFiles($mainChanges);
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

            return $checkVerify($result, false, 'pr_tier_not_module');
        });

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

            return $checkVerify($result, false, 'main_full_change');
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
      --expected-gz-sha256 HEX --expected-xml-sha256 HEX [--expected-statements N] [--workspace DIR]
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
    $result = sanitizeCoverage($gz, $out, $expectedGz, $expectedXml, $expectedStatements, $workspace);
    if (! $result['ok']) {
        fwrite(STDERR, 'sanitize-coverage: FAILED (' . $result['reason'] . ")\n");
        exit(1);
    }
    echo 'sanitize-coverage: OK (statements=' . $result['statements'] . ', files=' . $result['files'] . ")\n";
    exit(0);
}

printUsage();
exit(2);

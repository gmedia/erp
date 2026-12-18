<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects

/**
 * Zero-dependency PHP copy-paste detector approximating SonarCloud's CPD gate.
 *
 * Tokenizes PHP with the built-in tokenizer, ignores whitespace/comments, and
 * collapses string/number literals and variable names into canonical tokens.
 * Duplicate blocks are groups of matching token sequences of at least
 * --min-tokens and spanning at least --min-lines real source lines.
 *
 * Density is computed as duplicated_lines / total_lines * 100. The command
 * exits 0 when density <= threshold, 1 when density > threshold, and 2 on
 * usage/input errors.
 *
 * Usage:
 *   php scripts/ci/check-cpd.php [--threshold=3.0] [--min-tokens=100] [--min-lines=10] <file-or-dir> [...]
 *   git diff --name-only origin/main...HEAD | php scripts/ci/check-cpd.php --files-from-stdin
 *   php scripts/ci/check-cpd.php --self-test
 *
 * Directories are scanned recursively and skip tests/ and database/migrations/
 * unless those paths are passed explicitly.
 */
const CPD_DEFAULT_THRESHOLD = 3.0;
const CPD_DEFAULT_MIN_TOKENS = 100;
const CPD_DEFAULT_MIN_LINES = 10;
const CPD_HASH_MOD_1 = 1000000007;
const CPD_HASH_MOD_2 = 1000000009;
const CPD_HASH_BASE = 911382323;

function cpdUsage(): string
{
    return <<<'TEXT'
Usage: php scripts/ci/check-cpd.php [options] <file-or-dir> [...]

Options:
  --threshold=<percent>   Maximum allowed duplicated line density (default: 3.0)
  --min-tokens=<count>    Minimum tokens in a duplicate block (default: 100)
  --min-lines=<count>     Minimum real source lines in a duplicate block (default: 10)
  --files-from-stdin      Read additional file paths from stdin, one per line
  --self-test             Run built-in self-test and exit
  -h, --help              Show this help

Notes:
  - Whitespace and comments are ignored; string/number literals and variable
    names are normalized before comparison.
  - Directory scans skip tests/ and database/migrations/ by default. Pass an
    explicit file or directory path to include them.

TEXT;
}

/**
 * @return never
 */
function cpdFailUsage(string $message): void
{
    fwrite(STDERR, "error: {$message}\n\n" . cpdUsage());
    exit(2);
}

/**
 * @param  array{threshold: float, min_tokens: int, min_lines: int, self_test: bool, files_from_stdin: bool, paths: list<string>}  $options
 */
function cpdApplyOption(array &$options, string $name, string $value): void
{
    if ($name === '--threshold') {
        if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0.0) {
            cpdFailUsage("--threshold must be a number >= 0, got '{$value}'");
        }
        $options['threshold'] = (float) $value;

        return;
    }

    if ($name === '--min-tokens' || $name === '--min-lines') {
        if (! ctype_digit($value) || (int) $value < 1) {
            cpdFailUsage("{$name} must be an integer >= 1, got '{$value}'");
        }
        $key = $name === '--min-tokens' ? 'min_tokens' : 'min_lines';
        $options[$key] = (int) $value;

        return;
    }

    cpdFailUsage("unknown option '{$name}'");
}

/**
 * @param  list<string>  $argv
 * @return array{threshold: float, min_tokens: int, min_lines: int, self_test: bool, files_from_stdin: bool, paths: list<string>}
 */
function cpdParseArgs(array $argv): array
{
    $options = [
        'threshold' => CPD_DEFAULT_THRESHOLD,
        'min_tokens' => CPD_DEFAULT_MIN_TOKENS,
        'min_lines' => CPD_DEFAULT_MIN_LINES,
        'self_test' => false,
        'files_from_stdin' => false,
        'paths' => [],
    ];

    $count = count($argv);

    for ($i = 0; $i < $count; $i++) {
        $arg = $argv[$i];

        if ($arg === '--self-test') {
            $options['self_test'] = true;

            continue;
        }

        if ($arg === '--files-from-stdin') {
            $options['files_from_stdin'] = true;

            continue;
        }

        if ($arg === '--help' || $arg === '-h') {
            fwrite(STDOUT, cpdUsage());
            exit(0);
        }

        if ($arg === '--threshold' || $arg === '--min-tokens' || $arg === '--min-lines') {
            if ($i + 1 >= $count) {
                cpdFailUsage("missing value for {$arg}");
            }
            cpdApplyOption($options, $arg, $argv[++$i]);

            continue;
        }

        if (str_starts_with($arg, '--threshold=') || str_starts_with($arg, '--min-tokens=') || str_starts_with($arg, '--min-lines=')) {
            [$name, $value] = explode('=', $arg, 2);
            cpdApplyOption($options, $name, $value);

            continue;
        }

        if (str_starts_with($arg, '--')) {
            cpdFailUsage("unknown option '{$arg}'");
        }

        $options['paths'][] = $arg;
    }

    return $options;
}

function cpdRepoRoot(): string
{
    return dirname(__DIR__, 2);
}

function cpdRelativeToRepo(string $path): ?string
{
    $real = realpath($path);
    $root = realpath(cpdRepoRoot());

    if ($real === false || $root === false) {
        return null;
    }

    $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

    if (! str_starts_with($real, $prefix)) {
        return null;
    }

    return str_replace(DIRECTORY_SEPARATOR, '/', substr($real, strlen($prefix)));
}

function cpdIsExcludedRelative(string $relative): bool
{
    return $relative === 'tests'
        || str_starts_with($relative, 'tests/')
        || $relative === 'database/migrations'
        || str_starts_with($relative, 'database/migrations/');
}

function cpdIsExcludedPath(string $path): bool
{
    $relative = cpdRelativeToRepo($path);

    return $relative !== null && cpdIsExcludedRelative($relative);
}

/**
 * @return list<string>
 */
function cpdScanDirectory(string $directory): array
{
    $explicitlyIncluded = cpdIsExcludedPath($directory);
    $files = [];

    $iterator = new RecursiveIteratorIterator(
        new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            static function (SplFileInfo $current) use ($explicitlyIncluded): bool {
                if ($current->isDir()) {
                    if (in_array($current->getFilename(), ['.git', 'vendor', 'node_modules', 'storage'], true)) {
                        return false;
                    }

                    if (! $explicitlyIncluded && cpdIsExcludedPath($current->getPathname())) {
                        return false;
                    }

                    return true;
                }

                return $current->isFile() && strtolower($current->getExtension()) === 'php';
            }
        )
    );

    foreach ($iterator as $file) {
        /** @var SplFileInfo $file */
        $files[] = $file->getPathname();
    }

    sort($files, SORT_STRING);

    return $files;
}

/**
 * @param  list<string>  $paths
 * @return list<string>
 */
function cpdCollectFiles(array $paths, bool $filesFromStdin): array
{
    $inputs = $paths;

    if ($filesFromStdin) {
        while (($line = fgets(STDIN)) !== false) {
            $line = trim($line);
            if ($line !== '') {
                $inputs[] = $line;
            }
        }
    }

    $files = [];

    foreach ($inputs as $input) {
        if (is_dir($input)) {
            foreach (cpdScanDirectory($input) as $file) {
                $files[] = $file;
            }
        } elseif (is_file($input)) {
            $files[] = $input;
        } else {
            fwrite(STDERR, "error: file or directory not found: {$input}\n");
            exit(2);
        }
    }

    $unique = [];

    foreach ($files as $file) {
        $key = realpath($file);
        if ($key === false) {
            $key = $file;
        }
        if (! isset($unique[$key])) {
            $unique[$key] = $file;
        }
    }

    return array_values($unique);
}

function cpdTokenKey(?int $id, string $text): ?string
{
    if ($id === null) {
        if ($text === '' || trim($text) === '') {
            return null;
        }

        return 'CHAR:' . $text;
    }

    switch ($id) {
        case T_WHITESPACE:
        case T_COMMENT:
        case T_DOC_COMMENT:
        case T_OPEN_TAG:
        case T_CLOSE_TAG:
            return null;
        case T_VARIABLE:
        case T_STRING_VARNAME:
            return 'VAR';
        case T_CONSTANT_ENCAPSED_STRING:
        case T_ENCAPSED_AND_WHITESPACE:
            return 'STR';
        case T_START_HEREDOC:
            return 'HEREDOC_START';
        case T_END_HEREDOC:
            return 'HEREDOC_END';
        case T_LNUMBER:
        case T_DNUMBER:
        case T_NUM_STRING:
            return 'NUM';
        case T_INLINE_HTML:
            return 'HTML';
        case T_STRING:
            return 'IDENT:' . $text;
        case T_NAME_QUALIFIED:
        case T_NAME_FULLY_QUALIFIED:
        case T_NAME_RELATIVE:
            return 'NAME:' . $text;
        default:
            $name = token_name($id);

            return $name !== '' ? $name : 'TOKEN:' . $id;
    }
}

/**
 * @return list<array{key: string, line: int}>
 */
function cpdTokenize(string $source): array
{
    $rawTokens = token_get_all($source);
    $tokens = [];
    $currentLine = 1;

    foreach ($rawTokens as $rawToken) {
        if (is_array($rawToken)) {
            $id = $rawToken[0];
            $text = $rawToken[1];
            $tokenLine = $rawToken[2] ?? $currentLine;
            $currentLine = $tokenLine + substr_count($text, "\n");

            $key = cpdTokenKey($id, $text);
            if ($key !== null) {
                $tokens[] = ['key' => $key, 'line' => $tokenLine];
            }

            continue;
        }

        $text = $rawToken;
        $key = cpdTokenKey(null, $text);
        if ($key !== null) {
            $tokens[] = ['key' => $key, 'line' => $currentLine];
        }
        $currentLine += substr_count($text, "\n");
    }

    return $tokens;
}

function cpdCountLines(string $source): int
{
    if ($source === '') {
        return 0;
    }

    $lines = substr_count($source, "\n");

    if (! str_ends_with($source, "\n")) {
        $lines++;
    }

    return $lines;
}

function cpdPowMod(int $base, int $exponent, int $modulus): int
{
    $result = 1;
    $base %= $modulus;

    while ($exponent > 0) {
        if ($exponent % 2 === 1) {
            $result = ($result * $base) % $modulus;
        }
        $base = ($base * $base) % $modulus;
        $exponent = intdiv($exponent, 2);
    }

    return $result;
}

/**
 * @param  array<int, list<array{id: int, line: int}>>  $fileTokens
 * @param  array{0: int, 1: int}  $a
 * @param  array{0: int, 1: int}  $b
 */
function cpdWindowsEqual(array $fileTokens, array $a, array $b, int $length): bool
{
    [$fileA, $startA] = $a;
    [$fileB, $startB] = $b;

    if ($fileA === $fileB && $startA === $startB) {
        return true;
    }

    for ($i = 0; $i < $length; $i++) {
        if ($fileTokens[$fileA][$startA + $i]['id'] !== $fileTokens[$fileB][$startB + $i]['id']) {
            return false;
        }
    }

    return true;
}

/**
 * @param  array<int, list<array{id: int, line: int}>>  $fileTokens
 * @param  list<array{0: int, 1: int}>  $positions
 * @return array{length: int, starts: list<array{0: int, 1: int}>}
 */
function cpdExtendBlock(array $fileTokens, array $positions, int $minTokens): array
{
    $left = 0;

    while (true) {
        $candidate = null;
        $ok = true;

        foreach ($positions as [$fileIndex, $tokenIndex]) {
            $previous = $tokenIndex - $left - 1;
            if ($previous < 0) {
                $ok = false;

                break;
            }

            $id = $fileTokens[$fileIndex][$previous]['id'];
            if ($candidate === null) {
                $candidate = $id;
            } elseif ($candidate !== $id) {
                $ok = false;

                break;
            }
        }

        if (! $ok) {
            break;
        }

        $left++;
    }

    $length = $minTokens;

    while (true) {
        $candidate = null;
        $ok = true;

        foreach ($positions as [$fileIndex, $tokenIndex]) {
            $next = $tokenIndex + $length;
            if ($next >= count($fileTokens[$fileIndex])) {
                $ok = false;

                break;
            }

            $id = $fileTokens[$fileIndex][$next]['id'];
            if ($candidate === null) {
                $candidate = $id;
            } elseif ($candidate !== $id) {
                $ok = false;

                break;
            }
        }

        if (! $ok) {
            break;
        }

        $length++;
    }

    $starts = [];

    foreach ($positions as [$fileIndex, $tokenIndex]) {
        $starts[] = [$fileIndex, $tokenIndex - $left];
    }

    return ['length' => $left + $length, 'starts' => $starts];
}

/**
 * @param  list<string>  $filePaths
 * @return array{
 *   files: list<array{path: string, total_lines: int, token_count: int}>,
 *   total_lines: int,
 *   duplicated_lines: int,
 *   density: float,
 *   passed: bool,
 *   blocks: list<array{tokens: int, lines: int, occurrences: list<array{file: int, start_line: int, end_line: int}>}>
 * }
 */
function cpdAnalyze(array $filePaths, int $minTokens, int $minLines, float $threshold): array
{
    $filePaths = array_values($filePaths);
    $files = [];
    $fileTokens = [];
    $tokenIds = [];
    $nextTokenId = 1;
    $totalLines = 0;

    foreach ($filePaths as $fileIndex => $path) {
        $source = file_get_contents($path);
        if ($source === false) {
            fwrite(STDERR, "error: failed to read file: {$path}\n");
            exit(2);
        }

        $lineCount = cpdCountLines($source);
        $tokens = cpdTokenize($source);
        $normalized = [];

        foreach ($tokens as $token) {
            $key = $token['key'];
            if (! isset($tokenIds[$key])) {
                $tokenIds[$key] = $nextTokenId++;
            }
            $normalized[] = ['id' => $tokenIds[$key], 'line' => $token['line']];
        }

        $fileTokens[$fileIndex] = $normalized;
        $files[] = [
            'path' => $path,
            'total_lines' => $lineCount,
            'token_count' => count($normalized),
        ];
        $totalLines += $lineCount;
    }

    $buckets = [];
    $basePow1 = cpdPowMod(CPD_HASH_BASE, $minTokens - 1, CPD_HASH_MOD_1);
    $basePow2 = cpdPowMod(CPD_HASH_BASE, $minTokens - 1, CPD_HASH_MOD_2);

    foreach ($fileTokens as $fileIndex => $tokens) {
        $tokenCount = count($tokens);
        if ($tokenCount < $minTokens) {
            continue;
        }

        $hash1 = 0;
        $hash2 = 0;

        for ($i = 0; $i < $minTokens; $i++) {
            $id = $tokens[$i]['id'];
            $hash1 = ($hash1 * CPD_HASH_BASE + $id) % CPD_HASH_MOD_1;
            $hash2 = ($hash2 * CPD_HASH_BASE + $id) % CPD_HASH_MOD_2;
        }

        $buckets[$hash1 . ':' . $hash2][] = [$fileIndex, 0];

        for ($i = $minTokens; $i < $tokenCount; $i++) {
            $oldId = $tokens[$i - $minTokens]['id'];
            $newId = $tokens[$i]['id'];
            $hash1 = ($hash1 - ($oldId * $basePow1) % CPD_HASH_MOD_1 + CPD_HASH_MOD_1) % CPD_HASH_MOD_1;
            $hash1 = ($hash1 * CPD_HASH_BASE + $newId) % CPD_HASH_MOD_1;
            $hash2 = ($hash2 - ($oldId * $basePow2) % CPD_HASH_MOD_2 + CPD_HASH_MOD_2) % CPD_HASH_MOD_2;
            $hash2 = ($hash2 * CPD_HASH_BASE + $newId) % CPD_HASH_MOD_2;

            $buckets[$hash1 . ':' . $hash2][] = [$fileIndex, $i];
        }
    }

    $coveredTokens = [];
    $coveredLines = [];

    foreach ($fileTokens as $fileIndex => $tokens) {
        $coveredTokens[$fileIndex] = str_repeat("\0", count($tokens));
    }

    foreach ($files as $fileIndex => $file) {
        $coveredLines[$fileIndex] = str_repeat("\0", $file['total_lines'] + 1);
    }

    $duplicatedLines = 0;
    $blocks = [];

    foreach ($buckets as $positions) {
        if (count($positions) < 2) {
            continue;
        }

        $anyUncovered = false;

        foreach ($positions as [$fileIndex, $tokenIndex]) {
            if ($coveredTokens[$fileIndex][$tokenIndex] === "\0") {
                $anyUncovered = true;

                break;
            }
        }

        if (! $anyUncovered) {
            continue;
        }

        $groups = [];

        foreach ($positions as $position) {
            $matched = false;

            foreach ($groups as $groupIndex => $group) {
                if (cpdWindowsEqual($fileTokens, $position, $group[0], $minTokens)) {
                    $groups[$groupIndex][] = $position;
                    $matched = true;

                    break;
                }
            }

            if (! $matched) {
                $groups[] = [$position];
            }
        }

        foreach ($groups as $group) {
            if (count($group) < 2) {
                continue;
            }

            $groupUncovered = false;

            foreach ($group as [$fileIndex, $tokenIndex]) {
                if ($coveredTokens[$fileIndex][$tokenIndex] === "\0") {
                    $groupUncovered = true;

                    break;
                }
            }

            if (! $groupUncovered) {
                continue;
            }

            $extended = cpdExtendBlock($fileTokens, $group, $minTokens);
            $length = $extended['length'];
            $occurrences = [];
            $maxSpan = 0;
            $valid = true;

            foreach ($extended['starts'] as [$fileIndex, $startIndex]) {
                $endIndex = $startIndex + $length - 1;
                $startLine = $fileTokens[$fileIndex][$startIndex]['line'];
                $endLine = $fileTokens[$fileIndex][$endIndex]['line'];
                $span = $endLine - $startLine + 1;

                if ($span < $minLines) {
                    $valid = false;

                    break;
                }

                $maxSpan = max($maxSpan, $span);
                $occurrences[] = [
                    'file' => $fileIndex,
                    'start_line' => $startLine,
                    'end_line' => $endLine,
                    'start_index' => $startIndex,
                    'end_index' => $endIndex,
                ];
            }

            if (! $valid || count($occurrences) < 2) {
                continue;
            }

            foreach ($occurrences as $occurrence) {
                $fileIndex = $occurrence['file'];

                for ($i = $occurrence['start_index']; $i <= $occurrence['end_index']; $i++) {
                    $coveredTokens[$fileIndex][$i] = "\1";
                }

                for ($line = $occurrence['start_line']; $line <= $occurrence['end_line']; $line++) {
                    if ($coveredLines[$fileIndex][$line] !== "\1") {
                        $coveredLines[$fileIndex][$line] = "\1";
                        $duplicatedLines++;
                    }
                }
            }

            $blocks[] = [
                'tokens' => $length,
                'lines' => $maxSpan,
                'occurrences' => array_map(
                    static fn (array $occurrence): array => [
                        'file' => $occurrence['file'],
                        'start_line' => $occurrence['start_line'],
                        'end_line' => $occurrence['end_line'],
                    ],
                    $occurrences
                ),
            ];
        }
    }

    usort(
        $blocks,
        static function (array $a, array $b): int {
            $aFirst = $a['occurrences'][0];
            $bFirst = $b['occurrences'][0];

            return [$aFirst['file'], $aFirst['start_line'], $a['tokens']]
                <=> [$bFirst['file'], $bFirst['start_line'], $b['tokens']];
        }
    );

    $density = $totalLines > 0 ? ($duplicatedLines / $totalLines) * 100.0 : 0.0;
    $passed = $density <= $threshold + 1e-9;

    return [
        'files' => $files,
        'total_lines' => $totalLines,
        'duplicated_lines' => $duplicatedLines,
        'density' => $density,
        'passed' => $passed,
        'blocks' => $blocks,
    ];
}

/**
 * @param array{
 *   files: list<array{path: string, total_lines: int, token_count: int}>,
 *   total_lines: int,
 *   duplicated_lines: int,
 *   density: float,
 *   passed: bool,
 *   blocks: list<array{tokens: int, lines: int, occurrences: list<array{file: int, start_line: int, end_line: int}>}>
 * } $result
 */
function cpdPrintReport(array $result, float $threshold): void
{
    if ($result['blocks'] !== []) {
        fwrite(STDOUT, "Duplicate blocks found:\n");

        foreach ($result['blocks'] as $block) {
            fwrite(
                STDOUT,
                sprintf(
                    "  - %d tokens, %d lines, %d occurrences:\n",
                    $block['tokens'],
                    $block['lines'],
                    count($block['occurrences'])
                )
            );

            foreach ($block['occurrences'] as $occurrence) {
                fwrite(
                    STDOUT,
                    sprintf(
                        "      %s:%d-%d\n",
                        $result['files'][$occurrence['file']]['path'],
                        $occurrence['start_line'],
                        $occurrence['end_line']
                    )
                );
            }
        }
    }

    fwrite(
        STDOUT,
        sprintf(
            "PHP CPD duplication: %d file(s), %d total lines, %d duplicated lines (%.1f%%), threshold %.1f%% -> %s\n",
            count($result['files']),
            $result['total_lines'],
            $result['duplicated_lines'],
            $result['density'],
            $threshold,
            $result['passed'] ? 'PASS' : 'FAIL'
        )
    );
}

/**
 * @return list<string>
 */
function cpdSelfTestFiles(string $directory): array
{
    return [
        $directory . '/clean.php',
        $directory . '/dup_a.php',
        $directory . '/dup_b.php',
        $directory . '/comments_a.php',
        $directory . '/comments_b.php',
    ];
}

function cpdRemoveDirectory(string $directory): void
{
    if (! is_dir($directory)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($iterator as $item) {
        /** @var SplFileInfo $item */
        if ($item->isDir()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }

    rmdir($directory);
}

function cpdSelfTest(): int
{
    $tempDirectory = sys_get_temp_dir() . '/cpd-self-test-' . bin2hex(random_bytes(6));

    if (! mkdir($tempDirectory, 0700, true) && ! is_dir($tempDirectory)) {
        fwrite(STDERR, "self-test: failed to create temporary directory\n");

        return 1;
    }

    $failures = 0;
    $checks = 0;
    $assert = static function (bool $condition, string $message) use (&$failures, &$checks): void {
        $checks++;
        if ($condition) {
            fwrite(STDOUT, "  [PASS] {$message}\n");

            return;
        }
        $failures++;
        fwrite(STDERR, "  [FAIL] {$message}\n");
    };

    $cleanCode = <<<'PHP'
<?php

declare(strict_types=1);

function alphaExample(array $items): array
{
    $result = [];
    foreach ($items as $key => $item) {
        if ($key === 'skip') {
            continue;
        }
        $result[] = strtoupper((string) $item);
    }

    return $result;
}

function betaExample(int $first, int $second): int
{
    $sum = $first + $second;
    $product = $first * $second;
    $difference = $first - $second;
    $quotient = $second !== 0 ? intdiv($first, $second) : 0;

    return $sum + $product + $difference + $quotient;
}
PHP;

    $duplicateCode = <<<'PHP'
<?php

function duplicatedExample(int $value): int
{
    $total = 0;
    $total += $value + 1;
    $total += $value + 2;
    $total += $value + 3;
    $total += $value + 4;
    $total += $value + 5;
    $total += $value + 6;
    $total += $value + 7;
    $total += $value + 8;
    $total += $value + 9;
    $total += $value + 10;
    $total += $value + 11;
    $total += $value + 12;
    $total += $value + 13;
    $total += $value + 14;
    $total += $value + 15;
    $total += $value + 16;

    return $total;
}
PHP;

    $sharedComments = <<<'PHP'
<?php

/*
 * Shared documentation block used only to test comment normalization.
 * Line two of the shared documentation block.
 * Line three of the shared documentation block.
 * Line four of the shared documentation block.
 * Line five of the shared documentation block.
 * Line six of the shared documentation block.
 * Line seven of the shared documentation block.
 * Line eight of the shared documentation block.
 * Line nine of the shared documentation block.
 * Line ten of the shared documentation block.
 * Line eleven of the shared documentation block.
 * Line twelve of the shared documentation block.
 */

PHP;

    try {
        file_put_contents($tempDirectory . '/clean.php', $cleanCode);
        file_put_contents($tempDirectory . '/dup_a.php', $duplicateCode);
        file_put_contents($tempDirectory . '/dup_b.php', $duplicateCode);
        file_put_contents(
            $tempDirectory . '/comments_a.php',
            $sharedComments . "function firstDifferent(): string\n{\n    return 'alpha';\n}\n"
        );
        file_put_contents(
            $tempDirectory . '/comments_b.php',
            $sharedComments . "class SecondDifferent\n{\n    public int \$value = 5;\n}\n"
        );

        $files = cpdSelfTestFiles($tempDirectory);

        $clean = cpdAnalyze([$files[0]], CPD_DEFAULT_MIN_TOKENS, CPD_DEFAULT_MIN_LINES, CPD_DEFAULT_THRESHOLD);
        $assert(
            $clean['passed'] && $clean['blocks'] === [] && $clean['duplicated_lines'] === 0 && abs($clean['density']) < 1e-9,
            sprintf('clean non-duplicated PHP file -> %.1f%% PASS', $clean['density'])
        );

        $duplicated = cpdAnalyze(
            [$files[1], $files[2]],
            CPD_DEFAULT_MIN_TOKENS,
            CPD_DEFAULT_MIN_LINES,
            CPD_DEFAULT_THRESHOLD
        );
        $hasFlaggedBlock = false;
        $hasValidLineRange = false;

        foreach ($duplicated['blocks'] as $block) {
            if ($block['tokens'] >= CPD_DEFAULT_MIN_TOKENS && count($block['occurrences']) >= 2) {
                $hasFlaggedBlock = true;
            }
            foreach ($block['occurrences'] as $occurrence) {
                if ($occurrence['end_line'] - $occurrence['start_line'] + 1 >= CPD_DEFAULT_MIN_LINES) {
                    $hasValidLineRange = true;
                }
            }
        }

        $assert(
            $hasFlaggedBlock
                && $hasValidLineRange
                && $duplicated['duplicated_lines'] > 0
                && $duplicated['density'] > CPD_DEFAULT_THRESHOLD
                && ! $duplicated['passed'],
            sprintf(
                'duplicated block >= 100 tokens flagged and fails (density %.1f%% > %.1f%%)',
                $duplicated['density'],
                CPD_DEFAULT_THRESHOLD
            )
        );

        $comments = cpdAnalyze(
            [$files[3], $files[4]],
            CPD_DEFAULT_MIN_TOKENS,
            CPD_DEFAULT_MIN_LINES,
            CPD_DEFAULT_THRESHOLD
        );
        $assert(
            $comments['passed'] && $comments['blocks'] === [] && $comments['duplicated_lines'] === 0 && abs($comments['density']) < 1e-9,
            sprintf('comments/blank-line-only similarity not flagged (density %.1f%% PASS)', $comments['density'])
        );
    } finally {
        cpdRemoveDirectory($tempDirectory);
    }

    if ($failures > 0) {
        fwrite(STDERR, "self-test: {$failures} failure(s) in {$checks} checks\n");

        return 1;
    }

    fwrite(STDOUT, "self-test: OK ({$checks} checks)\n");

    return 0;
}

/**
 * @param  list<string>  $argv
 */
function cpdMain(array $argv): int
{
    if (! function_exists('token_get_all')) {
        fwrite(STDERR, "error: PHP tokenizer extension is required\n");

        return 2;
    }

    $options = cpdParseArgs(array_slice($argv, 1));

    if ($options['self_test']) {
        return cpdSelfTest();
    }

    if ($options['paths'] === [] && ! $options['files_from_stdin']) {
        fwrite(STDERR, "error: no input files; pass file paths or --files-from-stdin\n\n" . cpdUsage());

        return 2;
    }

    $files = cpdCollectFiles($options['paths'], $options['files_from_stdin']);
    $result = cpdAnalyze($files, $options['min_tokens'], $options['min_lines'], $options['threshold']);
    cpdPrintReport($result, $options['threshold']);

    return $result['passed'] ? 0 : 1;
}

exit(cpdMain($argv));

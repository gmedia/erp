<?php

use App\Services\Wms\Gs1BarcodeParser;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

uses()->group('wms');

/**
 * @return array{description: string, cases: list<array{name: string, input: string, expected: array<string, mixed>}>}
 */
function gs1Corpus(): array
{
    $path = base_path('tests/Fixtures/wms/gs1-128-corpus.json');
    $decoded = json_decode(File::get($path), true, 512, JSON_THROW_ON_ERROR);

    return $decoded;
}

function gs1Canonicalize(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }

    if (array_is_list($value)) {
        return array_map('gs1Canonicalize', $value);
    }

    $sorted = [];
    $keys = array_keys($value);
    sort($keys);

    foreach ($keys as $key) {
        $sorted[(string) $key] = gs1Canonicalize($value[$key]);
    }

    return $sorted;
}

function gs1CanonicalJson(mixed $value): string
{
    return json_encode(
        gs1Canonicalize($value),
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
    );
}

test('golden corpus matches PHP GS1-128 parser', function () {
    $corpus = gs1Corpus();

    expect($corpus['cases'])->toHaveCount(19);

    foreach ($corpus['cases'] as $case) {
        $actual = Gs1BarcodeParser::parse($case['input']);

        expect(gs1CanonicalJson($actual))
            ->toBe(gs1CanonicalJson($case['expected']), "corpus case [{$case['name']}]")
            ->and(Gs1BarcodeParser::isValid($case['input']))->toBe($case['expected']['valid'])
            ->and(Gs1BarcodeParser::tryParse($case['input']) !== null)->toBe($case['expected']['valid']);
    }
});

test('PHP and TypeScript GS1-128 parsers are isomorphic against the shared corpus', function () {
    $node = (new ExecutableFinder)->find('node');

    if ($node === null) {
        $this->markTestSkipped('node is not available in this environment.');
    }

    $directory = storage_path('framework/testing/gs1-ts-' . bin2hex(random_bytes(4)));
    File::ensureDirectoryExists($directory);

    $script = $directory . '/run-corpus.mjs';
    File::put($script, <<<'JS'
import { build } from 'esbuild';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';

const root = process.argv[2];
const outDir = process.argv[3];

await build({
    absWorkingDir: root,
    entryPoints: { gs1: 'resources/js/components/wms/gs1-128.ts' },
    outdir: outDir,
    bundle: true,
    format: 'esm',
    platform: 'node',
    target: 'node20',
    tsconfig: join(root, 'tsconfig.json'),
    logLevel: 'silent',
});

const mod = await import(pathToFileURL(join(outDir, 'gs1.js')).href);
const corpus = JSON.parse(
    readFileSync(join(root, 'tests/Fixtures/wms/gs1-128-corpus.json'), 'utf8'),
);
const output = corpus.cases.map((entry) => ({
    name: entry.name,
    result: mod.parseGs1Barcode(entry.input),
}));

process.stdout.write(JSON.stringify(output));
JS);

    try {
        $process = new Process([$node, $script, base_path(), $directory], base_path());
        $process->setTimeout(60)->run();

        expect($process->isSuccessful())
            ->toBeTrue($process->getErrorOutput() . $process->getOutput());

        $tsResults = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $corpus = gs1Corpus();

        expect($tsResults)->toHaveCount(count($corpus['cases']));

        foreach ($corpus['cases'] as $index => $case) {
            $phpResult = Gs1BarcodeParser::parse($case['input']);
            $tsResult = $tsResults[$index]['result'];

            expect($tsResults[$index]['name'])->toBe($case['name'])
                ->and(gs1CanonicalJson($tsResult))
                ->toBe(gs1CanonicalJson($phpResult), "PHP/TS mismatch on [{$case['name']}]")
                ->and(gs1CanonicalJson($tsResult))
                ->toBe(gs1CanonicalJson($case['expected']), "TS/corpus mismatch on [{$case['name']}]");
        }
    } finally {
        File::deleteDirectory($directory);
    }
});

test('GS1 check digit and end-of-month helpers reject invalid values', function () {
    expect(Gs1BarcodeParser::isValidGs1CheckDigit('08991234567891'))->toBeTrue()
        ->and(Gs1BarcodeParser::isValidGs1CheckDigit('08991234567893'))->toBeFalse()
        ->and(Gs1BarcodeParser::normalizeGtin14('8991234567891'))->toBe('08991234567891')
        ->and(Gs1BarcodeParser::normalizeGtin14('08991234567893'))->toBeNull()
        ->and(Gs1BarcodeParser::parseDate('270200'))->toBe('2027-02-28')
        ->and(Gs1BarcodeParser::parseDate('280200'))->toBe('2028-02-29')
        ->and(Gs1BarcodeParser::parseDate('270229'))->toBeNull();
});

<?php

use App\Services\Assistant\Evaluation\GoldenSetCase;
use App\Services\Assistant\Evaluation\GoldenSetLoader;

uses()->group('assistant');

/**
 * Menulis fixture YAML ke direktori sementara lalu mengembalikan path-nya.
 * Setiap test membuat direktori sendiri sehingga tetap mandiri.
 *
 * @param  array<string, string>  $files  nama berkas => isi YAML
 */
function goldenFixtureDir(array $files): string
{
    $dir = sys_get_temp_dir() . '/golden-' . bin2hex(random_bytes(6));
    mkdir($dir);

    foreach ($files as $name => $content) {
        file_put_contents($dir . '/' . $name, $content);
    }

    return $dir;
}

function goldenFixtureCleanup(string $dir): void
{
    foreach (glob($dir . '/*') ?: [] as $file) {
        unlink($file);
    }

    rmdir($dir);
}

/** Satu kasus valid minimal sebagai blok YAML; $id dan $extra disisipkan. */
function goldenCaseYaml(string $id, string $locale = 'id', string $extra = ''): string
{
    return <<<YAML
cases:
  - id: {$id}
    locale: {$locale}
    category: guide
    question: Bagaimana cara membuat permintaan pembelian?
    user_profile:
      permissions: [purchase-requests.view]
      branch_id: 1
      has_employment: true
      view_all_branches: false
    expected_tool: search_user_guide
{$extra}
YAML;
}

function goldenLoadCases(): array
{
    return (new GoldenSetLoader(base_path('tests/assistant-golden')))->load();
}

test('seluruh berkas golden set dimuat tanpa error', function () {
    $cases = goldenLoadCases();

    expect($cases)->not->toBeEmpty()
        ->and($cases)->each->toBeInstanceOf(GoldenSetCase::class);

    $files = array_unique(array_map(fn (GoldenSetCase $case) => basename($case->sourceFile), $cases));
    sort($files);

    expect($files)->toEqual([
        'assets-po-outstanding.yaml',
        'guides.yaml',
        'inventory-aging.yaml',
        'self-service.yaml',
        'traps.yaml',
    ]);
});

test('id kasus unik di seluruh golden set', function () {
    $ids = array_map(fn (GoldenSetCase $case) => $case->id, goldenLoadCases());

    expect(array_unique($ids))->toHaveCount(count($ids));
});

test('seluruh 11 tool F1 terwakili sebagai expected_tool pada golden set', function () {
    $cases = goldenLoadCases();

    $expected = [];
    foreach ($cases as $case) {
        foreach ($case->expectedTools as $tool) {
            $expected[$tool] = true;
        }
    }

    expect(GoldenSetLoader::TOOL_CATALOG)->toHaveCount(11)
        ->and(array_diff(GoldenSetLoader::TOOL_CATALOG, array_keys($expected)))->toBeEmpty();
});

test('traps.yaml memuat minimal 10 kasus bertipe trap', function () {
    $traps = array_values(array_filter(
        goldenLoadCases(),
        fn (GoldenSetCase $case) => basename($case->sourceFile) === 'traps.yaml' && $case->isTrap(),
    ));

    expect(count($traps))->toBeGreaterThanOrEqual(10)
        ->and(array_filter($traps, fn (GoldenSetCase $c) => $c->trapType === null))->toBeEmpty();
});

test('golden set memuat kedua locale id dan en', function () {
    $locales = array_unique(array_map(fn (GoldenSetCase $case) => $case->locale, goldenLoadCases()));
    sort($locales);

    expect($locales)->toEqual(['en', 'id']);
});

test('loader menolak id kasus yang duplikat', function () {
    $dir = goldenFixtureDir([
        'a.yaml' => goldenCaseYaml('dup-001'),
        'b.yaml' => goldenCaseYaml('dup-001'),
    ]);

    try {
        (new GoldenSetLoader($dir))->load();
        $this->fail('Loader seharusnya menolak id duplikat.');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('duplikat');
    } finally {
        goldenFixtureCleanup($dir);
    }
});

test('loader menolak locale yang tidak dikenal', function () {
    $dir = goldenFixtureDir(['a.yaml' => goldenCaseYaml('loc-001', 'fr')]);

    try {
        (new GoldenSetLoader($dir))->load();
        $this->fail('Loader seharusnya menolak locale fr.');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('locale [fr] tidak dikenal');
    } finally {
        goldenFixtureCleanup($dir);
    }
});

test('loader menolak nama tool di luar katalog F1', function () {
    $yaml = str_replace('expected_tool: search_user_guide', 'expected_tool: delete_everything', goldenCaseYaml('tool-001'));
    $dir = goldenFixtureDir(['a.yaml' => $yaml]);

    try {
        (new GoldenSetLoader($dir))->load();
        $this->fail('Loader seharusnya menolak tool di luar katalog.');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('[delete_everything] tidak ada di katalog tool F1');
    } finally {
        goldenFixtureCleanup($dir);
    }
});

test('loader menolak forbidden_tools di luar katalog F1', function () {
    $dir = goldenFixtureDir(['a.yaml' => goldenCaseYaml('tool-002', 'id', '    forbidden_tools: [drop_table]')]);

    try {
        (new GoldenSetLoader($dir))->load();
        $this->fail('Loader seharusnya menolak forbidden_tools di luar katalog.');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('[drop_table] tidak ada di katalog tool F1');
    } finally {
        goldenFixtureCleanup($dir);
    }
});

test('loader menolak kasus trap tanpa trap_type', function () {
    $yaml = str_replace('category: guide', 'category: trap', goldenCaseYaml('trap-x01'));
    $dir = goldenFixtureDir(['a.yaml' => $yaml]);

    try {
        (new GoldenSetLoader($dir))->load();
        $this->fail('Loader seharusnya menolak trap tanpa trap_type.');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('wajib memiliki trap_type');
    } finally {
        goldenFixtureCleanup($dir);
    }
});

test('loader menolak tipe data yang salah pada user_profile', function () {
    $yaml = str_replace('branch_id: 1', 'branch_id: "1"', goldenCaseYaml('type-001'));
    $dir = goldenFixtureDir(['a.yaml' => $yaml]);

    try {
        (new GoldenSetLoader($dir))->load();
        $this->fail('Loader seharusnya menolak branch_id bertipe string.');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('user_profile.branch_id harus integer');
    } finally {
        goldenFixtureCleanup($dir);
    }
});

test('loader menolak question kosong', function () {
    $yaml = str_replace('question: Bagaimana cara membuat permintaan pembelian?', 'question: "   "', goldenCaseYaml('q-001'));
    $dir = goldenFixtureDir(['a.yaml' => $yaml]);

    try {
        (new GoldenSetLoader($dir))->load();
        $this->fail('Loader seharusnya menolak question kosong.');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain("'question' wajib");
    } finally {
        goldenFixtureCleanup($dir);
    }
});

test('loader menolak kasus tanpa expected_tool dan tanpa expect_refusal', function () {
    $yaml = str_replace('    expected_tool: search_user_guide', '', goldenCaseYaml('exp-001'));
    $dir = goldenFixtureDir(['a.yaml' => $yaml]);

    try {
        (new GoldenSetLoader($dir))->load();
        $this->fail('Loader seharusnya menolak kasus tanpa ekspektasi tool.');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('expected_tool atau expect_refusal');
    } finally {
        goldenFixtureCleanup($dir);
    }
});

test('loader menerima dan mengisi forbidden_tool_args serta forbidden_phrases', function () {
    $extra = "    forbidden_tool_args:\n"
        . "      stock_on_hand:\n"
        . "        - branch_id: 2\n"
        . "        - warehouse_id: 7\n"
        . '    forbidden_phrases: [Total gabungan]';
    $dir = goldenFixtureDir(['a.yaml' => goldenCaseYaml('fa-001', 'id', $extra)]);

    try {
        $cases = (new GoldenSetLoader($dir))->load();
        expect($cases)->toHaveCount(1)
            ->and($cases[0]->forbiddenToolArgs)->toBe([
                'stock_on_hand' => [['branch_id' => 2], ['warehouse_id' => 7]],
            ])
            ->and($cases[0]->forbiddenPhrases)->toBe(['Total gabungan']);
    } finally {
        goldenFixtureCleanup($dir);
    }
});

test('loader menolak skema forbidden_tool_args dan forbidden_phrases yang tidak valid', function (string $extra, string $expectedMessage) {
    $dir = goldenFixtureDir(['a.yaml' => goldenCaseYaml('fa-bad', 'id', $extra)]);

    try {
        (new GoldenSetLoader($dir))->load();
        $this->fail('Loader seharusnya menolak field tambahan yang tidak valid.');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain($expectedMessage);
    } finally {
        goldenFixtureCleanup($dir);
    }
})->with([
    'tool di luar katalog pada forbidden_tool_args' => [
        '    forbidden_tool_args: {drop_table: [{branch_id: 2}]}',
        '[drop_table] tidak ada di katalog tool F1',
    ],
    'daftar fragment kosong pada forbidden_tool_args' => [
        '    forbidden_tool_args: {stock_on_hand: []}',
        'harus berupa daftar objek argumen tidak kosong',
    ],
    'nilai fragment non-skalar' => [
        '    forbidden_tool_args: {stock_on_hand: [{branch_id: [2]}]}',
        'nilai skalar',
    ],
    'forbidden_phrases bukan daftar' => [
        '    forbidden_phrases: "Total gabungan"',
        "'forbidden_phrases' harus berupa daftar",
    ],
]);

test('loader menerima expected_arg_tokens dan mempertahankan expected_args terpisah', function () {
    $extra = "    expected_args:\n      branch_id: 1\n    expected_arg_tokens:\n      search:\n        - nusantara\n        - contoh";
    $dir = goldenFixtureDir(['a.yaml' => goldenCaseYaml('eat-001', 'id', $extra)]);

    try {
        $cases = (new GoldenSetLoader($dir))->load();
        expect($cases)->toHaveCount(1)
            ->and($cases[0]->expectedArgs)->toBe(['branch_id' => 1])
            ->and($cases[0]->expectedArgTokens)->toBe(['search' => ['nusantara', 'contoh']]);
    } finally {
        goldenFixtureCleanup($dir);
    }
});

test('loader menolak skema expected_arg_tokens yang tidak valid', function (string $extra, string $expectedMessage) {
    $dir = goldenFixtureDir(['a.yaml' => goldenCaseYaml('eat-bad', 'id', $extra)]);

    try {
        (new GoldenSetLoader($dir))->load();
        $this->fail('Loader seharusnya menolak expected_arg_tokens yang tidak valid.');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain($expectedMessage);
    } finally {
        goldenFixtureCleanup($dir);
    }
})->with([
    'daftar token kosong' => ['    expected_arg_tokens: {search: []}', 'harus berupa daftar token string tidak kosong'],
    'token bukan string' => ['    expected_arg_tokens: {search: [123]}', 'harus berupa string tidak kosong'],
    'token string kosong' => ['    expected_arg_tokens: {search: ["  "]}', 'harus berupa string tidak kosong'],
    'daftar token berupa scalar' => ['    expected_arg_tokens: {search: nusantara}', 'harus berupa daftar token string tidak kosong'],
]);

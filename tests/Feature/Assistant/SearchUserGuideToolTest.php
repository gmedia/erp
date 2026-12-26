<?php

use App\Models\User;
use App\Services\Assistant\Tools\SearchUserGuideTool;
use App\Services\Assistant\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class)->group('assistant');

/**
 * Registry berisi hanya tool panduan. Tiap tes membuat registry sendiri agar mandiri.
 */
function searchUserGuideRegistry(): ToolRegistry
{
    $registry = new ToolRegistry;
    $registry->register(app(SearchUserGuideTool::class));

    return $registry;
}

/** User terautentikasi biasa: tanpa employee dan tanpa izin khusus. */
function plainAssistantUser(): User
{
    return User::factory()->create();
}

it('menampilkan search_user_guide untuk user terautentikasi biasa tanpa izin khusus', function () {
    $definitions = searchUserGuideRegistry()->toolsForUser(plainAssistantUser());

    expect(array_column(array_column($definitions, 'function'), 'name'))->toBe(['search_user_guide']);
});

it('memanggil tool dan mengembalikan hasil untuk user biasa', function () {
    $result = searchUserGuideRegistry()->invoke('search_user_guide', plainAssistantUser(), [
        'query' => 'PO',
    ]);

    expect($result->rowCount)->toBeGreaterThan(0)
        ->and($result->data['results'])->not->toBeEmpty();
});

it('tetap bekerja saat Auth::user() null setelah logout', function () {
    $user = plainAssistantUser();
    Auth::logout();

    expect(Auth::user())->toBeNull();

    $result = searchUserGuideRegistry()->invoke('search_user_guide', $user, [
        'query' => 'pinjam mobil',
    ]);

    expect($result->rowCount)->toBeGreaterThan(0);
});

it('mengembalikan hasil relevan dengan URL internal yang aman dan allowlist field', function () {
    $result = searchUserGuideRegistry()->invoke('search_user_guide', plainAssistantUser(), [
        'query' => 'pinjam mobil',
        'limit' => 3,
    ]);

    $results = $result->data['results'];

    expect($results)->not->toBeEmpty()
        ->and(count($results))->toBeLessThanOrEqual(3)
        ->and($results[0]['section'])->toBe('vehicle-loans');

    foreach ($results as $row) {
        expect(array_keys($row))->toBe(['title', 'section', 'snippet', 'url'])
            ->and($row['url'])->toStartWith('/user-guide?slug=')
            ->and($row['url'])->toMatch('/^\/(?!\/)[a-zA-Z0-9_\-\/?=&#]*$/')
            ->and(mb_strlen($row['snippet']))->toBeLessThanOrEqual(140);
    }
});

it('menolak query kosong atau hanya spasi dengan 422', function (string $query) {
    expect(fn () => searchUserGuideRegistry()->invoke('search_user_guide', plainAssistantUser(), [
        'query' => $query,
    ]))->toThrow(ValidationException::class);
})->with(['', '   ', "\t\n"]);

it('menolak query lebih dari 255 karakter dengan 422', function () {
    expect(fn () => searchUserGuideRegistry()->invoke('search_user_guide', plainAssistantUser(), [
        'query' => str_repeat('a', 256),
    ]))->toThrow(ValidationException::class);
});

it('menolak argumen di luar schema dan locale di luar enum dengan 422', function (array $args) {
    expect(fn () => searchUserGuideRegistry()->invoke('search_user_guide', plainAssistantUser(), $args))
        ->toThrow(ValidationException::class);
})->with([
    'properti asing' => [['query' => 'PO', 'sql' => 'drop table users']],
    'locale tidak dikenal' => [['query' => 'PO', 'locale' => 'fr']],
]);

it('membatasi limit ke rentang 1..5 dengan default 3', function (?int $limit, int $expectedMax) {
    $args = ['query' => 'laporan'];

    if ($limit !== null) {
        $args['limit'] = $limit;
    }

    $result = searchUserGuideRegistry()->invoke('search_user_guide', plainAssistantUser(), $args);

    expect($result->rowCount)->toBeLessThanOrEqual($expectedMax);
})->with([
    'default' => [null, 3],
    'di bawah minimum' => [0, 1],
    'di atas maksimum' => [50, 5],
]);

it('fallback ke korpus panduan Indonesia saat locale en diminta', function () {
    $user = plainAssistantUser();
    $registry = searchUserGuideRegistry();

    $default = $registry->invoke('search_user_guide', $user, ['query' => 'pinjam mobil'])->data;
    $id = $registry->invoke('search_user_guide', $user, ['query' => 'pinjam mobil', 'locale' => 'id'])->data;
    $en = $registry->invoke('search_user_guide', $user, ['query' => 'pinjam mobil', 'locale' => 'en']);

    expect($en->rowCount)->toBeGreaterThan(0)
        ->and($en->data['results'])->toBe($id['results'])
        ->and($id['results'])->toBe($default['results'])
        ->and($en->data)->toHaveKey('results');

    foreach ($en->data['results'] as $row) {
        expect(array_keys($row))->toBe(['title', 'section', 'snippet', 'url']);
    }
});

it('menolak locale tidak sah via invoke langsung dengan ValidationException', function (mixed $locale) {
    expect(fn () => app(SearchUserGuideTool::class)->invoke(plainAssistantUser(), [
        'query' => 'PO',
        'locale' => $locale,
    ]))->toThrow(ValidationException::class);
})->with(['fr' => ['fr'], 'angka' => [123]]);

it('menerangkan fallback bahasa Indonesia pada deskripsi schema locale', function () {
    $schema = app(SearchUserGuideTool::class)->inputSchema();

    expect($schema['properties']['locale']['description'])->toContain('Indonesian')
        ->and($schema['properties']['locale']['description'])->toContain('en');
});

it('menerapkan konstanta DEFAULT_LIMIT=3 dan MAX_LIMIT=5', function () {
    expect(SearchUserGuideTool::DEFAULT_LIMIT)->toBe(3)
        ->and(SearchUserGuideTool::MAX_LIMIT)->toBe(5);
});

it('meredaksi query di redactedArguments menjadi len dan sha256_8 tanpa teks mentah', function () {
    $raw = 'cara membuat tagihan pemasok';

    $result = searchUserGuideRegistry()->invoke('search_user_guide', plainAssistantUser(), [
        'query' => $raw,
    ]);

    expect($result->redactedArguments['query'])->toBe([
        'len' => mb_strlen($raw),
        'sha256_8' => substr(hash('sha256', $raw), 0, 8),
    ])
        ->and(json_encode($result->redactedArguments))->not->toContain($raw);
});

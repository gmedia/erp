<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('user-guide');

beforeEach(function () {
    Sanctum::actingAs(User::factory()->create(), ['*']);
});

test('index returns list of available user guides', function () {
    $response = getJson('/api/user-guide');

    $response->assertOk()
        ->assertJsonStructure([
            'data' => [
                '*' => [
                    'slug',
                    'title',
                    'filename',
                ],
            ],
        ]);

    $slugs = collect($response->json('data'))->pluck('slug')->all();

    expect($slugs)
        ->toContain('accounts-payable')
        ->toContain('accounts-receivable')
        ->toContain('mobile-app')
        ->toContain('mobile-install')
        ->toContain('pipeline');
});

test('index sorts guides by title ascending', function () {
    $response = getJson('/api/user-guide')->assertOk();

    $titles = collect($response->json('data'))->pluck('title')->all();
    $sorted = $titles;
    asort($sorted, SORT_NATURAL | SORT_FLAG_CASE);

    expect($titles)->toBe($sorted);
});

test('show returns guide content with extracted title', function () {
    $response = getJson('/api/user-guide/accounts-payable');

    $response->assertOk()
        ->assertJsonStructure([
            'data' => ['slug', 'title', 'content'],
        ])
        ->assertJsonPath('data.slug', 'accounts-payable');

    $payload = $response->json('data');
    expect($payload['title'])->toBe('Panduan: Utang Usaha');
    expect($payload['content'])->toStartWith('# Panduan: Utang Usaha');
});

test('show returns 404 for non-existent guide', function () {
    getJson('/api/user-guide/does-not-exist')
        ->assertStatus(404)
        ->assertJsonPath('message', 'Guide not found.');
});

test('summary returns overview and steps for an existing guide', function () {
    $response = getJson('/api/user-guide/products/summary');

    $response->assertOk()
        ->assertJsonStructure([
            'data' => ['slug', 'title', 'summary', 'steps'],
        ])
        ->assertJsonPath('data.slug', 'products');

    expect($response->json('data.title'))->toBe('Panduan: Produk')
        ->and($response->json('data.summary'))->toContain('kode unik')
        ->and($response->json('data.steps'))->not->toBeEmpty()
        ->and($response->json('data.steps.0'))->toContain('Tambah');
});

test('summary falls back to the intro when Gambaran Umum is absent', function () {
    $response = getJson('/api/user-guide/audit-logs/summary')->assertOk();

    expect($response->json('data.summary'))->toContain('jejak perubahan');
});

test('summary returns 404 for a non-existent guide', function () {
    getJson('/api/user-guide/does-not-exist/summary')
        ->assertStatus(404)
        ->assertJsonPath('message', 'Guide not found.');
});

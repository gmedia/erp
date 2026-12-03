<?php

namespace Tests\Feature\Ulid;

use App\Models\Budget;
use App\Models\FiscalYear;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('ulid');

beforeEach(function () {
    Sanctum::actingAs(User::factory()->create(), ['*']);

    Route::middleware('api')->get('api/__ulid-probe/{budget}', fn (Budget $budget) => response()->json([
        'id' => $budget->id,
        'ulid' => $budget->ulid,
    ]));

    Route::middleware('api')->get('api/__ulid-probe-twice/{first}/{second}', fn (Budget $first, Budget $second) => response()->json([
        'ok' => true,
    ]));
});

function ulidProbeBudget(): Budget
{
    return Budget::factory()->create([
        'fiscal_year_id' => FiscalYear::factory()->create()->id,
        'created_by' => User::factory()->create()->id,
    ]);
}

test('route key publik adalah ulid', function () {
    expect((new Budget)->getRouteKeyName())->toBe('ulid');
});

test('binding ulid menemukan model', function () {
    $budget = ulidProbeBudget();

    getJson('/api/__ulid-probe/' . $budget->ulid)
        ->assertOk()
        ->assertJsonPath('id', $budget->id)
        ->assertJsonPath('ulid', $budget->ulid);
});

test('binding ulid tidak sensitif huruf besar', function () {
    $budget = ulidProbeBudget();

    getJson('/api/__ulid-probe/' . strtoupper($budget->ulid))
        ->assertOk()
        ->assertJsonPath('id', $budget->id);
});

test('ulid yang tidak ada menghasilkan 404', function () {
    getJson('/api/__ulid-probe/' . strtolower((string) Str::ulid()))->assertNotFound();
});

test('nilai bukan ulid dan bukan numerik menghasilkan 404', function () {
    getJson('/api/__ulid-probe/bukan-ulid')->assertNotFound();
});

test('id numerik diterima selama fallback aktif dan dicatat ke log', function () {
    config(['ulid.numeric_route_fallback' => true]);
    $budget = ulidProbeBudget();

    $logger = Mockery::mock();
    $logger->shouldReceive('info')
        ->once()
        ->withArgs(fn (string $message, array $context) => $message === 'ulid.numeric_route_fallback'
            && $context['context'] === 'route-binding'
            && $context['model'] === 'Budget'
            && $context['id'] === (string) $budget->id);
    Log::shouldReceive('channel')->andReturn($logger);

    getJson('/api/__ulid-probe/' . $budget->id)
        ->assertOk()
        ->assertJsonPath('id', $budget->id);
});

test('fallback numerik dicatat sekali per request meski binding model sama berulang', function () {
    config(['ulid.numeric_route_fallback' => true]);
    $budget = ulidProbeBudget();

    $logger = Mockery::mock();
    $logger->shouldReceive('info')->once();
    Log::shouldReceive('channel')->andReturn($logger);

    getJson('/api/__ulid-probe-twice/' . $budget->id . '/' . $budget->id)->assertOk();
});

test('fallback numerik dimatikan memberi 404', function () {
    config(['ulid.numeric_route_fallback' => false]);
    $budget = ulidProbeBudget();

    getJson('/api/__ulid-probe/' . $budget->id)->assertNotFound();
});

test('fallback numerik dimatikan tetap menerima ulid', function () {
    config(['ulid.numeric_route_fallback' => false]);
    $budget = ulidProbeBudget();

    getJson('/api/__ulid-probe/' . $budget->ulid)->assertOk();
});

test('ulid Budget tersimpan dalam huruf kecil dan berpanjang 26', function () {
    $budget = ulidProbeBudget();

    expect($budget->ulid)->toHaveLength(26)
        ->and($budget->ulid)->toBe(strtolower($budget->ulid));
});

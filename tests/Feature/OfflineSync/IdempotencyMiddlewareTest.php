<?php

use App\Http\Middleware\EnsureIdempotentMutation;
use App\Models\Company;
use App\Models\IdempotencyKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\OfflineSync\Support\InjectActiveCompanyForIdempotencyTest;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('offline-sync');

/*
 * Idempotensi mutasi (T5C2-PR1, #1368). Route uji memakai middleware `idempotent` agar kontrak
 * middleware teruji tanpa menyentuh route produksi. Perusahaan aktif disuntikkan per request oleh
 * middleware uji, meniru hasil ResolveCompanyContext.
 */

/** Hitung eksekusi nyata controller uji; replay tidak boleh menaikkannya. */
function idemCounter(?int $set = null): int
{
    static $count = 0;
    if ($set !== null) {
        $count = $set;
    }

    return $count;
}

beforeEach(function () {
    idemCounter(0);

    Route::middleware([InjectActiveCompanyForIdempotencyTest::class, 'idempotent'])
        ->post('/api/__test/idempotent-create', function () {
            idemCounter(idemCounter() + 1);

            return response()->json(['created' => idemCounter()], 201);
        });

    $this->company = Company::factory()->create();
    InjectActiveCompanyForIdempotencyTest::$companyId = (int) $this->company->id;
    Sanctum::actingAs(createTestUserWithPermissions([]));
});

/** @return array<string, string> */
function idemKey(string $key): array
{
    return ['Idempotency-Key' => $key];
}

test('replay with the same key returns the stored response and executes once', function () {
    $key = (string) Str::ulid();
    $payload = ['name' => 'Gudang A', 'code' => 'GA'];

    postJson('/api/__test/idempotent-create', $payload, idemKey($key))
        ->assertStatus(201)
        ->assertJson(['created' => 1])
        ->assertHeader(EnsureIdempotentMutation::REPLAY_HEADER, 'false');

    postJson('/api/__test/idempotent-create', $payload, idemKey($key))
        ->assertStatus(201)
        ->assertJson(['created' => 1])
        ->assertHeader(EnsureIdempotentMutation::REPLAY_HEADER, 'true');

    expect(idemCounter())->toBe(1)
        ->and(IdempotencyKey::query()->where('client_mutation_id', $key)->count())->toBe(1);
});

test('the same payload with reordered keys is treated as the same request', function () {
    $key = (string) Str::ulid();

    postJson('/api/__test/idempotent-create', ['a' => 1, 'b' => ['y' => 2, 'x' => 1]], idemKey($key))
        ->assertStatus(201);
    postJson('/api/__test/idempotent-create', ['b' => ['x' => 1, 'y' => 2], 'a' => 1], idemKey($key))
        ->assertStatus(201)
        ->assertHeader(EnsureIdempotentMutation::REPLAY_HEADER, 'true');

    expect(idemCounter())->toBe(1);
});

test('a different payload reusing the same key is rejected with 422 and not executed', function () {
    $key = (string) Str::ulid();

    postJson('/api/__test/idempotent-create', ['name' => 'A'], idemKey($key))->assertStatus(201);

    postJson('/api/__test/idempotent-create', ['name' => 'B'], idemKey($key))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'idempotency.payload_mismatch');

    expect(idemCounter())->toBe(1);
});

test('a malformed Idempotency-Key is rejected with 422 and not executed', function () {
    postJson('/api/__test/idempotent-create', ['name' => 'A'], idemKey('not-a-ulid'))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'idempotency.invalid_key');

    expect(idemCounter())->toBe(0);
});

test('requests without the header bypass idempotency entirely', function () {
    postJson('/api/__test/idempotent-create', ['name' => 'A'])->assertStatus(201);
    postJson('/api/__test/idempotent-create', ['name' => 'A'])->assertStatus(201);

    expect(idemCounter())->toBe(2)
        ->and(IdempotencyKey::query()->count())->toBe(0);
});

test('a failed response is not stored so the client can retry with the same key', function () {
    Route::middleware([InjectActiveCompanyForIdempotencyTest::class, 'idempotent'])
        ->post('/api/__test/idempotent-flaky', function () {
            idemCounter(idemCounter() + 1);

            return idemCounter() === 1
                ? response()->json(['message' => 'boom'], 422)
                : response()->json(['ok' => true], 201);
        });

    $key = (string) Str::ulid();

    postJson('/api/__test/idempotent-flaky', ['x' => 1], idemKey($key))->assertStatus(422);
    expect(IdempotencyKey::query()->where('client_mutation_id', $key)->exists())->toBeFalse();

    postJson('/api/__test/idempotent-flaky', ['x' => 1], idemKey($key))->assertStatus(201);
    expect(idemCounter())->toBe(2);
});

test('a fresh processing claim returns 409 idempotency.in_progress without executing', function () {
    $key = (string) Str::ulid();
    $payload = ['name' => 'A'];

    // Ambil hash kanonik dari request nyata agar tidak drift dari implementasi middleware:
    // klaim pertama dibuat lalu ditahan sebagai `processing` (belum selesai) dengan locked_at baru.
    postJson('/api/__test/idempotent-create', $payload, idemKey($key))->assertStatus(201);
    IdempotencyKey::query()
        ->where('client_mutation_id', $key)
        ->update(['status' => 'processing', 'response_code' => null, 'response_body' => null, 'locked_at' => now()]);

    idemCounter(0);

    postJson('/api/__test/idempotent-create', $payload, idemKey($key))
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'idempotency.in_progress')
        ->assertHeader('Retry-After', '1');

    expect(idemCounter())->toBe(0);
});

test('keys are isolated per company: another tenant may reuse the same ULID', function () {
    $key = (string) Str::ulid();

    postJson('/api/__test/idempotent-create', ['name' => 'A'], idemKey($key))->assertStatus(201);

    InjectActiveCompanyForIdempotencyTest::$companyId = (int) Company::factory()->create()->id;

    postJson('/api/__test/idempotent-create', ['name' => 'A'], idemKey($key))
        ->assertStatus(201)
        ->assertHeader(EnsureIdempotentMutation::REPLAY_HEADER, 'false');

    expect(idemCounter())->toBe(2)
        ->and(IdempotencyKey::query()->where('client_mutation_id', $key)->count())->toBe(2);
});

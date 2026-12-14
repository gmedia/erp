<?php

use App\Http\Middleware\EnsureIdempotentMutation;
use App\Models\Company;
use App\Models\IdempotencyKey;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\OfflineSync\Support\InjectActiveCompanyForIdempotency;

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

    Route::middleware([InjectActiveCompanyForIdempotency::class, 'idempotent'])
        ->post('/api/__test/idempotent-create', function () {
            idemCounter(idemCounter() + 1);

            return response()->json(['created' => idemCounter()], 201);
        });

    $this->company = Company::factory()->create();
    InjectActiveCompanyForIdempotency::$companyId = (int) $this->company->id;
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
    Route::middleware([InjectActiveCompanyForIdempotency::class, 'idempotent'])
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

test('a different user reusing the same key never receives the first user\'s stored response', function () {
    $key = (string) Str::ulid();
    $payload = ['name' => 'Gudang A'];

    $userA = createTestUserWithPermissions([]);
    $userB = createTestUserWithPermissions([]);

    Sanctum::actingAs($userA);
    postJson('/api/__test/idempotent-create', $payload, idemKey($key))->assertStatus(201);

    Sanctum::actingAs($userB);
    postJson('/api/__test/idempotent-create', $payload, idemKey($key))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'idempotency.payload_mismatch')
        ->assertJsonMissing(['created' => 1]);

    // Controller tidak dijalankan untuk pengguna kedua, dan tidak ada baris kedua.
    expect(idemCounter())->toBe(1)
        ->and(IdempotencyKey::query()->where('client_mutation_id', $key)->count())->toBe(1);
});

test('a 204 success is kept as completed so the replay does not re-execute the mutation', function () {
    Route::middleware([InjectActiveCompanyForIdempotency::class, 'idempotent'])
        ->post('/api/__test/idempotent-no-content', function () {
            idemCounter(idemCounter() + 1);

            return response()->noContent();
        });

    $key = (string) Str::ulid();
    $payload = ['x' => 1];

    postJson('/api/__test/idempotent-no-content', $payload, idemKey($key))
        ->assertNoContent()
        ->assertHeader(EnsureIdempotentMutation::REPLAY_HEADER, 'false');

    postJson('/api/__test/idempotent-no-content', $payload, idemKey($key))
        ->assertNoContent()
        ->assertHeader(EnsureIdempotentMutation::REPLAY_HEADER, 'true');

    $row = IdempotencyKey::query()->where('client_mutation_id', $key)->firstOrFail();

    expect(idemCounter())->toBe(1)
        ->and($row->status)->toBe('completed')
        ->and($row->response_code)->toBe(204)
        ->and($row->response_body)->toBeNull();
});

test('a non-JSON 2xx response replays the same status and content type without re-executing', function () {
    Route::middleware([InjectActiveCompanyForIdempotency::class, 'idempotent'])
        ->post('/api/__test/idempotent-plain', function () {
            idemCounter(idemCounter() + 1);

            return response('OK-DONE', 202)->header('Content-Type', 'text/plain; charset=UTF-8');
        });

    $key = (string) Str::ulid();

    postJson('/api/__test/idempotent-plain', ['x' => 1], idemKey($key))->assertStatus(202);

    $replay = postJson('/api/__test/idempotent-plain', ['x' => 1], idemKey($key));
    $replay->assertStatus(202)
        ->assertHeader(EnsureIdempotentMutation::REPLAY_HEADER, 'true');
    expect($replay->headers->get('Content-Type'))->toContain('text/plain')
        ->and($replay->getContent())->toBe('');

    expect(idemCounter())->toBe(1);
});

test('an unknown key returns the 1062 duplicate-key race as an existing row, not a rethrow', function () {
    $key = (string) Str::ulid();
    $payload = ['name' => 'Race'];

    // Pemenang balapan sudah menulis baris `completed` dengan request_hash yang sama.
    postJson('/api/__test/idempotent-create', $payload, idemKey($key))->assertStatus(201);
    $winner = IdempotencyKey::query()->where('client_mutation_id', $key)->firstOrFail();
    $winner->forceFill(['status' => 'completed'])->saveQuietly();

    // Simulasikan insert yang kalah dengan duplicate-key 1062 (MariaDB) saat kita mencoba klaim.
    $calls = 0;
    IdempotencyKey::creating(function () use (&$calls) {
        $calls++;
        $duplicate = new PDOException('Duplicate entry', 1062);
        $duplicate->errorInfo = ['23000', 1062, 'Duplicate entry'];

        throw new QueryException(
            'mariadb',
            'insert into `idempotency_keys`',
            [],
            $duplicate,
        );
    });

    try {
        idemCounter(0);
        postJson('/api/__test/idempotent-create', $payload, idemKey($key))
            ->assertStatus(201)
            ->assertHeader(EnsureIdempotentMutation::REPLAY_HEADER, 'true');
    } finally {
        IdempotencyKey::flushEventListeners();
    }

    expect($calls)->toBe(1)
        ->and(idemCounter())->toBe(0);
});

test('a takeover after LOCK_TTL fences out the stale owner: it cannot finalize or delete the new claim', function () {
    $key = (string) Str::ulid();
    $payload = ['name' => 'A'];

    // Pemilik lama: klaim dibuat lewat jalur nyata lalu dibuat basi (mati sebelum menyelesaikan).
    postJson('/api/__test/idempotent-create', $payload, idemKey($key))->assertStatus(201);
    $staleToken = (string) Str::ulid();
    $row = IdempotencyKey::query()->where('client_mutation_id', $key)->firstOrFail();
    $row->forceFill([
        'status' => 'processing',
        'claim_token' => $staleToken,
        'response_code' => null,
        'response_body' => null,
        'locked_at' => now()->subSeconds(EnsureIdempotentMutation::LOCK_TTL_SECONDS + 60),
    ])->saveQuietly();

    // Pemilik baru mengambil alih lewat jalur middleware nyata; controller dijalankan lagi (kedua).
    idemCounter(0);
    postJson('/api/__test/idempotent-create', $payload, idemKey($key))->assertStatus(201);
    expect(idemCounter())->toBe(1);

    // Setelah takeover, baris sudah `completed` dengan token baru. Pemilik lama (token basi) tidak
    // boleh menghapus atau menandai baris ini: fencing menolak keduanya.
    $released = DB::table('idempotency_keys')
        ->where('id', $row->id)
        ->where('claim_token', $staleToken)
        ->where('status', 'processing')
        ->delete();
    $finalized = DB::table('idempotency_keys')
        ->where('id', $row->id)
        ->where('claim_token', $staleToken)
        ->where('status', 'processing')
        ->update(['status' => 'completed']);

    expect($released)->toBe(0)
        ->and($finalized)->toBe(0)
        ->and(IdempotencyKey::query()->whereKey($row->id)->where('status', 'completed')->exists())->toBeTrue();
});

test('a non-duplicate database error during claim is rethrown, not treated as already-existing', function () {
    $key = (string) Str::ulid();

    // SQLSTATE 42S22 (unknown column) bukan duplicate-key: harus dilempar ulang, bukan dianggap ada.
    $listener = static fn () => throw new QueryException(
        'mariadb',
        'insert into `idempotency_keys`',
        [],
        new PDOException('Unknown column', 1054),
    );
    IdempotencyKey::creating($listener);

    try {
        $this->withoutExceptionHandling();
        expect(fn () => postJson('/api/__test/idempotent-create', ['name' => 'A'], idemKey($key)))
            ->toThrow(QueryException::class);
    } finally {
        IdempotencyKey::flushEventListeners();
    }

    expect(idemCounter())->toBe(0);
});

test('keys are isolated per company: another tenant may reuse the same ULID', function () {
    $key = (string) Str::ulid();

    postJson('/api/__test/idempotent-create', ['name' => 'A'], idemKey($key))->assertStatus(201);

    InjectActiveCompanyForIdempotency::$companyId = (int) Company::factory()->create()->id;

    postJson('/api/__test/idempotent-create', ['name' => 'A'], idemKey($key))
        ->assertStatus(201)
        ->assertHeader(EnsureIdempotentMutation::REPLAY_HEADER, 'false');

    expect(idemCounter())->toBe(2)
        ->and(IdempotencyKey::query()->where('client_mutation_id', $key)->count())->toBe(2);
});

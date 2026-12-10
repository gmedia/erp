<?php

use App\Models\ArReceipt;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\CustomerInvoice;
use App\Support\Database\NotificationTargetUrlUlidMigrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('ulid');

/**
 * @return array<string, array{0: class-string, 1: string, 2: string, 3: string}>
 */
function o2cArUlidCases(): array
{
    return [
        'customer-invoices' => [CustomerInvoice::class, 'customer_invoices', 'customer-invoices', 'customer_invoice'],
        'ar-receipts' => [ArReceipt::class, 'ar_receipts', 'ar-receipts', 'ar_receipt'],
        'credit-notes' => [CreditNote::class, 'credit_notes', 'credit-notes', 'credit_note'],
    ];
}

function o2cArUlidActor(string $permission): void
{
    Sanctum::actingAs(createTestUserWithPermissions([$permission, "{$permission}.create", "{$permission}.edit", "{$permission}.delete"]), ['*']);
}

foreach (o2cArUlidCases() as $label => [$model, $table, $path, $permission]) {
    describe("ULID publik {$label}", function () use ($model, $table, $path, $permission) {
        test('kolom ulid NOT NULL + UNIQUE dan terisi 26 karakter lowercase saat dibuat', function () use ($model, $table) {
            $column = collect(Schema::getColumns($table))->firstWhere('name', 'ulid');

            expect($column)->not->toBeNull()
                ->and($column['nullable'])->toBeFalse()
                ->and(Schema::hasIndex($table, ['ulid'], 'unique'))->toBeTrue();

            $record = $model::factory()->create();

            expect($record->ulid)->toBeString()->toHaveLength(26)
                ->and($record->ulid)->toBe(strtolower($record->ulid))
                ->and((new $model)->getRouteKeyName())->toBe('ulid');
        });

        test('show dan destroy menerima ulid dan JSON memuat id + ulid', function () use ($model, $path, $permission) {
            o2cArUlidActor($permission);
            $record = $model::factory()->create(['status' => 'draft']);

            getJson("/api/{$path}/{$record->ulid}")
                ->assertOk()
                ->assertJsonPath('data.id', $record->id)
                ->assertJsonPath('data.ulid', $record->ulid);

            deleteJson("/api/{$path}/{$record->ulid}")->assertSuccessful();

            expect($model::query()->whereKey($record->id)->exists())->toBeFalse();
        });

        test('fallback numerik nonaktif menolak id numerik 404 sedangkan ulid 200', function () use ($model, $path, $permission) {
            config(['ulid.numeric_route_fallback' => false]);
            o2cArUlidActor($permission);
            $record = $model::factory()->create();

            getJson("/api/{$path}/{$record->id}")->assertNotFound();
            getJson("/api/{$path}/{$record->ulid}")->assertOk();
        });

        test('lookup koleksi ?id= tanpa path numerik (fallback nonaktif)', function () use ($model, $path, $permission) {
            config(['ulid.numeric_route_fallback' => false]);
            o2cArUlidActor($permission);
            $record = $model::factory()->create();
            $other = $model::factory()->create();

            $response = getJson("/api/{$path}?id={$record->id}&per_page=50")->assertOk();

            expect(collect($response->json('data'))->pluck('id')->all())->toBe([$record->id])
                ->and(collect($response->json('data'))->pluck('id')->contains($other->id))->toBeFalse()
                ->and($response->json('data.0.ulid'))->toBe($record->ulid);
        });

        test('lookup koleksi ?id= tidak membocorkan dokumen milik perusahaan lain', function () use ($model, $path, $permission) {
            o2cArUlidActor($permission);
            $foreign = $model::factory()->create(['company_id' => Company::factory()->create()->id]);

            $response = getJson("/api/{$path}?id={$foreign->id}&per_page=50")->assertOk();

            expect($response->json('data'))->toBe([]);
        });

        test('ulid dokumen perusahaan lain ditolak 403/404 untuk show dan destroy', function () use ($model, $path, $permission) {
            o2cArUlidActor($permission);
            $foreign = $model::factory()->create([
                'company_id' => Company::factory()->create()->id,
                'status' => 'draft',
            ]);

            expect(getJson("/api/{$path}/{$foreign->ulid}")->status())->toBeIn([403, 404])
                ->and(deleteJson("/api/{$path}/{$foreign->ulid}")->status())->toBeIn([403, 404]);

            expect($model::query()->whereKey($foreign->id)->exists())->toBeTrue();
        });

        test('user tanpa permission ditolak 403 pada index dan show ulid', function () use ($model, $path) {
            Sanctum::actingAs(createTestUserWithPermissions([]), ['*']);
            $record = $model::factory()->create();

            getJson("/api/{$path}")->assertForbidden();
            getJson("/api/{$path}/{$record->ulid}")->assertForbidden();
        });
    });
}

test('credit note apply menerima ulid dan menolak id numerik saat fallback nonaktif', function () {
    config(['ulid.numeric_route_fallback' => false]);
    o2cArUlidActor('credit_note');
    $creditNote = CreditNote::factory()->create(['status' => 'draft']);

    postJson("/api/credit-notes/{$creditNote->id}/apply")->assertNotFound();
    postJson("/api/credit-notes/{$creditNote->ulid}/apply")
        ->assertStatus(422)
        ->assertJsonPath('message', 'Only confirmed credit notes can be applied.');
});

test('PUT credit note via ulid dengan credit_note_number miliknya sendiri tidak ditolak duplikat', function () {
    o2cArUlidActor('credit_note');
    $creditNote = CreditNote::factory()->create(['status' => 'draft']);

    putJson("/api/credit-notes/{$creditNote->ulid}", [
        'credit_note_number' => $creditNote->credit_note_number,
    ])
        ->assertOk()
        ->assertJsonPath('data.credit_note_number', $creditNote->credit_note_number);
});

test('payment-intents tetap memakai id numerik pada payload FK dan tidak ada route induk invoice', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['payment_intent', 'payment_intent.create']), ['*']);
    $invoice = CustomerInvoice::factory()->sent()->create();

    postJson("/api/customer-invoices/{$invoice->ulid}/payment-intents", [])->assertNotFound();

    postJson('/api/payment-intents', [
        'customer_invoice_id' => $invoice->id + 9999,
        'payment_gateway_config_id' => 1,
        'channel_category' => 'virtual_account',
        'channel_code' => 'BCA',
        'idempotency_key' => 'idem-ulid-' . Str::ulid(),
    ])->assertNotFound();
});

test('NotificationTargetUrlUlidMigrator mengonversi url customer invoice, ar receipt, dan credit note ke ulid', function () {
    $invoice = CustomerInvoice::factory()->create();
    $receipt = ArReceipt::factory()->create();
    $creditNote = CreditNote::factory()->create();

    foreach ([["/customer-invoices/{$invoice->id}"], ["/ar-receipts/{$receipt->id}"], ["/credit-notes/{$creditNote->id}"]] as [$url]) {
        $notificationId = (string) Str::uuid();

        DB::table('notifications')->insert([
            'id' => $notificationId,
            'type' => 'App\\Notifications\\GenericAppNotification',
            'notifiable_type' => 'App\\Models\\User',
            'notifiable_id' => 1,
            'data' => json_encode(['target_url' => $url], JSON_UNESCAPED_SLASHES),
            'dedupe_key' => 'ulid-o2c-ar-' . $notificationId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    expect(NotificationTargetUrlUlidMigrator::migrate())->toBe(3);

    $urls = DB::table('notifications')->pluck('data')->map(fn ($d) => json_decode($d, true)['target_url'])->all();

    expect($urls)->toContain("/customer-invoices/{$invoice->ulid}")
        ->and($urls)->toContain("/ar-receipts/{$receipt->ulid}")
        ->and($urls)->toContain("/credit-notes/{$creditNote->ulid}");
});

test('migrasi 2026_12_31_000018 dapat di-down lalu up ulang secara idempoten', function () {
    $migration = require database_path('migrations/2026_12_31_000018_add_ulid_to_o2c_ar_document_tables.php');
    $tables = ['customer_invoices', 'ar_receipts', 'credit_notes'];

    $migration->down();

    foreach ($tables as $table) {
        expect(Schema::hasColumn($table, 'ulid'))->toBeFalse();
    }

    $migration->up();
    $migration->up();

    foreach ($tables as $table) {
        $column = collect(Schema::getColumns($table))->firstWhere('name', 'ulid');

        expect($column)->not->toBeNull()
            ->and($column['nullable'])->toBeFalse()
            ->and(Schema::hasIndex($table, ['ulid'], 'unique'))->toBeTrue();
    }
});

<?php

use App\Models\Account;
use App\Models\ApDisbursementBatch;
use App\Models\ApPayment;
use App\Models\Branch;
use App\Models\Company;
use App\Support\ExportStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('banking');

/**
 * Pembayaran AP confirmed untuk uji batch H2H (T5B-PR10 #1302).
 */
function h2hPayment(Account $account, array $overrides = []): ApPayment
{
    return ApPayment::factory()->confirmed()->create(array_merge([
        'bank_account_id' => $account->id,
        'currency' => 'IDR',
        'total_amount' => '1500000.00',
        'total_allocated' => '1500000.00',
        'total_unallocated' => '0.00',
    ], $overrides));
}

/**
 * Payload pembuatan batch H2H; data penerima berasal dari maker (master Supplier
 * belum menyimpan rekening bank).
 *
 * @param  array<int, ApPayment>  $payments
 * @return array<string, mixed>
 */
function h2hPayload(Account $account, array $payments): array
{
    $items = [];

    foreach (array_values($payments) as $index => $payment) {
        $items[] = [
            'ap_payment_id' => $payment->id,
            'beneficiary_name' => 'Pemasok Contoh ' . ($index + 1),
            'beneficiary_bank_code' => '014',
            'beneficiary_account_number' => '123456789' . ($index + 1),
            'reference_note' => 'INV-2026-' . str_pad((string) ($index + 1), 4, '0', STR_PAD_LEFT),
        ];
    }

    return [
        'source_bank_account_id' => $account->id,
        'export_driver' => 'standard_corporate_csv',
        'items' => $items,
    ];
}

beforeEach(function (): void {
    Storage::fake(ExportStorage::privateDiskName());

    $this->company = Company::factory()->create(['is_default' => true]);
    $this->bankAccount = Account::factory()->create(['name' => 'Bank Operasional']);

    $this->maker = createTestUserWithPermissions([
        'ap_disbursement_batches',
        'ap_disbursement_batches.create',
        'ap_disbursement_batches.approve',
        'ap_disbursement_batches.export',
        'ap_disbursement_batches.cancel',
    ]);

    $this->checker = createTestUserWithPermissions([
        'ap_disbursement_batches',
        'ap_disbursement_batches.approve',
        'ap_disbursement_batches.export',
        'ap_disbursement_batches.cancel',
    ]);
});

it('runs the full H2H lifecycle with maker-checker segregation of duties', function () {
    $first = h2hPayment($this->bankAccount, [
        'payment_number' => 'PAY-2026-000001',
        'total_amount' => '1500000.00',
        'total_allocated' => '1500000.00',
    ]);
    $second = h2hPayment($this->bankAccount, [
        'payment_number' => 'PAY-2026-000002',
        'total_amount' => '2500000.50',
        'total_allocated' => '2500000.50',
    ]);

    Sanctum::actingAs($this->maker, ['*']);

    $created = postJson('/api/ap-disbursement-batches', h2hPayload($this->bankAccount, [$first, $second]))
        ->assertCreated()
        ->assertJsonPath('data.status', ApDisbursementBatch::STATUS_DRAFT)
        ->assertJsonPath('data.payments_count', 2)
        ->assertJsonPath('data.currency', 'IDR')
        ->assertJsonPath('data.total_amount', '4000000.50')
        ->json('data');

    expect($created['ulid'])->toHaveLength(26)
        ->and($created['batch_number'])->toMatch('/^H2H-\d{4}-\d{6}$/');

    $batchUlid = $created['ulid'];

    // Maker tidak boleh menyetujui batch buatannya sendiri (segregation of duties).
    postJson("/api/ap-disbursement-batches/{$batchUlid}/approve")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'banking.h2h_self_approval_forbidden');

    expect(ApDisbursementBatch::query()->where('ulid', $batchUlid)->value('status'))
        ->toBe(ApDisbursementBatch::STATUS_DRAFT);

    // Checker berbeda menyetujui batch.
    Sanctum::actingAs($this->checker, ['*']);

    postJson("/api/ap-disbursement-batches/{$batchUlid}/approve")
        ->assertOk()
        ->assertJsonPath('data.status', ApDisbursementBatch::STATUS_APPROVED)
        ->assertJsonPath('data.approved_by_user_id', $this->checker->id);

    // Ekspor berkas instruksi bank.
    $exported = postJson("/api/ap-disbursement-batches/{$batchUlid}/export")
        ->assertOk()
        ->assertJsonPath('data.status', ApDisbursementBatch::STATUS_EXPORTED)
        ->json('data');

    expect($exported['file_sha256'])->toMatch('/^[0-9a-f]{64}$/')
        ->and($exported['download_url'])->toContain($batchUlid);

    $batch = ApDisbursementBatch::query()->where('ulid', $batchUlid)->firstOrFail();
    $disk = Storage::disk(ExportStorage::privateDiskName());

    // Berkas instruksi wajib berada di disk privat, bukan disk publik.
    expect(ExportStorage::privateDiskName())->not->toBe('public')
        ->and(ExportStorage::privateDiskName())->not->toBe('public_assets')
        ->and($batch->file_path)->not->toBeNull()
        ->and($disk->exists((string) $batch->file_path))->toBeTrue();

    $content = (string) $disk->get((string) $batch->file_path);

    expect(hash('sha256', $content))->toBe($batch->file_sha256)
        ->and(substr_count($content, "\r\n"))->toBe(3)
        ->and($content)->toContain('payment_number')
        ->and($content)->toContain('PAY-2026-000001')
        ->and($content)->toContain('PAY-2026-000002')
        ->and($content)->toContain('1500000.00')
        ->and($content)->toContain('2500000.50')
        ->and($content)->toContain('1234567891')
        ->and($content)->toContain('1234567892');

    // Unduhan hanya lewat endpoint ber-otorisasi dengan checksum yang sama.
    $download = get("/api/ap-disbursement-batches/{$batchUlid}/download")
        ->assertOk()
        ->assertHeader('X-Checksum-SHA256', (string) $batch->file_sha256);

    expect($download->streamedContent())->toBe($content);
});

it('computes the control total with pure BCMath precision', function () {
    $first = h2hPayment($this->bankAccount, ['payment_number' => 'PAY-2026-000011', 'total_amount' => '0.10', 'total_allocated' => '0.10']);
    $second = h2hPayment($this->bankAccount, ['payment_number' => 'PAY-2026-000012', 'total_amount' => '0.20', 'total_allocated' => '0.20']);

    Sanctum::actingAs($this->maker, ['*']);

    postJson('/api/ap-disbursement-batches', h2hPayload($this->bankAccount, [$first, $second]))
        ->assertCreated()
        ->assertJsonPath('data.total_amount', '0.30');
});

it('rejects the same AP payment in a second active batch and releases it after cancellation', function () {
    $payment = h2hPayment($this->bankAccount, ['payment_number' => 'PAY-2026-000021']);

    Sanctum::actingAs($this->maker, ['*']);

    $first = postJson('/api/ap-disbursement-batches', h2hPayload($this->bankAccount, [$payment]))
        ->assertCreated()
        ->json('data');

    postJson('/api/ap-disbursement-batches', h2hPayload($this->bankAccount, [$payment]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items');

    postJson("/api/ap-disbursement-batches/{$first['ulid']}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', ApDisbursementBatch::STATUS_CANCELLED);

    // Batch cancelled melepas ApPayment untuk dibatch ulang.
    postJson('/api/ap-disbursement-batches', h2hPayload($this->bankAccount, [$payment]))
        ->assertCreated();
});

it('rejects unconfirmed, cancelled, cross-company, mixed-currency, and mismatched-account payments', function () {
    $draft = ApPayment::factory()->create([
        'bank_account_id' => $this->bankAccount->id,
        'currency' => 'IDR',
        'total_amount' => '100.00',
    ]);
    $cancelled = ApPayment::factory()->cancelled()->create([
        'bank_account_id' => $this->bankAccount->id,
        'currency' => 'IDR',
        'total_amount' => '100.00',
    ]);

    $otherCompany = Company::factory()->create();
    $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
    $crossCompany = h2hPayment($this->bankAccount, [
        'branch_id' => $otherBranch->id,
        'payment_number' => 'PAY-2026-000031',
    ]);

    $usd = h2hPayment($this->bankAccount, [
        'payment_number' => 'PAY-2026-000032',
        'currency' => 'USD',
    ]);
    $idr = h2hPayment($this->bankAccount, ['payment_number' => 'PAY-2026-000034']);

    $otherAccount = Account::factory()->create();
    $mismatchedAccount = h2hPayment($otherAccount, ['payment_number' => 'PAY-2026-000033']);

    Sanctum::actingAs($this->maker, ['*']);

    postJson('/api/ap-disbursement-batches', h2hPayload($this->bankAccount, [$draft]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items');

    postJson('/api/ap-disbursement-batches', h2hPayload($this->bankAccount, [$cancelled]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items');

    postJson('/api/ap-disbursement-batches', h2hPayload($this->bankAccount, [$crossCompany]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items');

    postJson('/api/ap-disbursement-batches', h2hPayload($this->bankAccount, [$idr, $usd]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items');

    postJson('/api/ap-disbursement-batches', h2hPayload($this->bankAccount, [$mismatchedAccount]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items');

    expect(ApDisbursementBatch::query()->count())->toBe(0);
});

it('hides batches of another company behind a 404 even with a valid ULID', function () {
    $batch = ApDisbursementBatch::query()->create([
        'company_id' => $this->company->id,
        'batch_number' => 'H2H-2026-000099',
        'source_bank_account_id' => $this->bankAccount->id,
        'export_driver' => 'standard_corporate_csv',
        'currency' => 'IDR',
        'payments_count' => 0,
        'total_amount' => '0.00',
        'status' => ApDisbursementBatch::STATUS_DRAFT,
        'prepared_by_user_id' => $this->maker->id,
    ]);

    $otherCompany = Company::factory()->create();

    $switcher = createTestUserWithPermissions([
        'ap_disbursement_batches',
        'ap_disbursement_batches.approve',
        'ap_disbursement_batches.export',
        'ap_disbursement_batches.cancel',
        'view_all_companies',
    ]);

    Sanctum::actingAs($switcher, ['*']);

    $headers = ['X-Company-Id' => (string) $otherCompany->id];

    // Batch milik perusahaan lain tidak boleh terlihat/berubah lewat ULID yang valid.
    postJson("/api/ap-disbursement-batches/{$batch->ulid}/approve", [], $headers)
        ->assertNotFound();

    get("/api/ap-disbursement-batches/{$batch->ulid}/download", $headers)
        ->assertNotFound();

    expect($batch->refresh()->status)->toBe(ApDisbursementBatch::STATUS_DRAFT);
});

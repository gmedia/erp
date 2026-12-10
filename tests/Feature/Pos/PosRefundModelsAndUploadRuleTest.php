<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\PosRefund;
use App\Models\PosRefundItem;
use App\Models\PosShift;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Uploads\UploadPurposePolicy;
use App\Support\Uploads\UploadTokenRule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

uses(RefreshDatabase::class)->group('pos');

/**
 * @return array{company: Company, branch: Branch, warehouse: Warehouse, cashier: User, supervisor: User, shift: PosShift, order: PosOrder, item: PosOrderItem}
 */
function posRefundWorld(): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $account = Account::factory()->create(['coa_version_id' => CoaVersion::factory()->create()->id]);
    $cashier = User::factory()->create();
    $supervisor = User::factory()->create();

    $terminal = PosTerminal::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'code' => 'KSR-01',
        'name' => 'Kasir Depan',
        'cash_drawer_account_id' => $account->id,
    ]);

    $shift = PosShift::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'pos_terminal_id' => $terminal->id,
        'shift_number' => 'SFT-2026-' . str()->random(6),
        'cashier_user_id' => $cashier->id,
        'opened_at' => now(),
        'client_idempotency_key' => (string) str()->ulid(),
    ]);

    $order = PosOrder::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'pos_terminal_id' => $terminal->id,
        'pos_shift_id' => $shift->id,
        'order_number' => 'POS-2026-' . str()->random(6),
        'client_idempotency_key' => (string) str()->ulid(),
        'cashier_user_id' => $cashier->id,
        'transacted_at' => now(),
        'effective_posting_date' => now()->toDateString(),
        'tax_period_year' => 2026,
        'tax_period_month' => 12,
    ]);

    $unit = Unit::factory()->create();
    $item = PosOrderItem::query()->create([
        'pos_order_id' => $order->id,
        'product_id' => Product::factory()->create(['unit_id' => $unit->id])->id,
        'unit_id' => $unit->id,
        'quantity' => '2',
        'unit_price' => '15000',
        'line_total' => '30000',
    ]);

    return [
        'company' => $company,
        'branch' => $branch,
        'warehouse' => $warehouse,
        'cashier' => $cashier,
        'supervisor' => $supervisor,
        'shift' => $shift,
        'order' => $order,
        'item' => $item,
    ];
}

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $overrides
 */
function makePosRefund(array $world, array $overrides = []): PosRefund
{
    return PosRefund::query()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'warehouse_id' => $world['warehouse']->id,
        'pos_order_id' => $world['order']->id,
        'pos_shift_id' => $world['shift']->id,
        'refund_number' => 'RFD-2026-' . str()->random(6),
        'client_idempotency_key' => (string) str()->ulid(),
        'refund_mode' => PosRefund::MODE_CASH,
        'refunded_at' => now(),
        'effective_posting_date' => now()->toDateString(),
        'tax_period_year' => 2026,
        'tax_period_month' => 12,
        'grand_total' => '15000',
        'created_by' => $world['cashier']->id,
        'approved_by_user_id' => $world['supervisor']->id,
        'reason' => 'Barang cacat produksi',
        ...$overrides,
    ]);
}

describe('PosRefund & PosRefundItem', function () {
    test('mengisi ulid otomatis 26 karakter dan memakainya sebagai route key', function () {
        $refund = makePosRefund(posRefundWorld());

        expect($refund->ulid)->toHaveLength(26)
            ->and($refund->ulid)->toBe(strtolower($refund->ulid))
            ->and($refund->getRouteKeyName())->toBe('ulid')
            ->and(PosRefund::query()->where('ulid', $refund->ulid)->first()?->is($refund))->toBeTrue();
    });

    test('relasi items, casts desimal, dan returned_lot_allocations array bekerja', function () {
        $world = posRefundWorld();
        $refund = makePosRefund($world, ['refund_mode' => PosRefund::MODE_PRODUCT_RETURN]);

        $item = PosRefundItem::query()->create([
            'pos_refund_id' => $refund->id,
            'pos_order_item_id' => $world['item']->id,
            'product_id' => $world['item']->product_id,
            'quantity' => '1',
            'dpp_amount' => '13513.51',
            'tax_amount' => '1486.49',
            'line_total' => '15000',
            'returned_lot_allocations' => [['lot_id' => 7, 'quantity' => '1.00']],
        ]);

        $fresh = $refund->fresh();

        expect($fresh->items)->toHaveCount(1)
            ->and($fresh->grand_total)->toBe('15000.00')
            ->and($fresh->dpp_amount)->toBe('0.00')
            ->and($fresh->refunded_at)->not->toBeNull()
            ->and($fresh->order->is($world['order']))->toBeTrue()
            ->and($fresh->shift->is($world['shift']))->toBeTrue()
            ->and($fresh->creator->is($world['cashier']))->toBeTrue()
            ->and($fresh->approver->is($world['supervisor']))->toBeTrue()
            ->and($fresh->journalEntry)->toBeNull()
            ->and($fresh->notaReturTaxInvoice)->toBeNull()
            ->and($item->fresh()->returned_lot_allocations)->toBe([['lot_id' => 7, 'quantity' => '1.00']])
            ->and($item->fresh()->line_total)->toBe('15000.00')
            ->and($item->refund->is($refund))->toBeTrue()
            ->and($item->orderItem->is($world['item']))->toBeTrue()
            ->and($item->product->id)->toBe($world['item']->product_id);
    });

    test('unique komposit refund_number dan client_idempotency_key per perusahaan', function () {
        $world = posRefundWorld();
        $first = makePosRefund($world);

        expect(fn () => makePosRefund($world, ['refund_number' => $first->refund_number]))->toThrow(QueryException::class);
        expect(fn () => makePosRefund($world, ['client_idempotency_key' => $first->client_idempotency_key]))->toThrow(QueryException::class);
    });

    test('refund_number dan client_idempotency_key yang sama diizinkan pada perusahaan berbeda', function () {
        $first = makePosRefund(posRefundWorld());
        $other = makePosRefund(posRefundWorld(), [
            'refund_number' => $first->refund_number,
            'client_idempotency_key' => $first->client_idempotency_key,
        ]);

        expect($other->company_id)->not->toBe($first->company_id)
            ->and($other->refund_number)->toBe($first->refund_number)
            ->and($other->client_idempotency_key)->toBe($first->client_idempotency_key);
    });

    test('menghapus jurnal yang dirujuk refund ditolak FK RESTRICT', function () {
        $world = posRefundWorld();
        $journal = JournalEntry::factory()->create();
        $refund = makePosRefund($world, ['journal_entry_id' => $journal->id]);

        expect(fn () => $journal->delete())->toThrow(QueryException::class)
            ->and(JournalEntry::query()->whereKey($journal->id)->exists())->toBeTrue()
            ->and($refund->fresh()->journal_entry_id)->toBe($journal->id);
    });

    test('approved_by_user_id wajib terisi (NOT NULL)', function () {
        $world = posRefundWorld();

        expect(fn () => makePosRefund($world, ['approved_by_user_id' => null]))->toThrow(QueryException::class);
    });

    test('hasValidSupervisorApproval menolak self-approval dan menerima penyetuju berbeda', function () {
        $world = posRefundWorld();

        $self = makePosRefund($world, ['approved_by_user_id' => $world['cashier']->id]);
        $distinct = makePosRefund($world);

        expect($self->hasValidSupervisorApproval())->toBeFalse()
            ->and($distinct->hasValidSupervisorApproval())->toBeTrue()
            ->and((new PosRefund)->hasValidSupervisorApproval())->toBeFalse();
    });

    test('item refund ikut terhapus saat refund dihapus, tetapi order dilindungi RESTRICT', function () {
        $world = posRefundWorld();
        $refund = makePosRefund($world);
        PosRefundItem::query()->create([
            'pos_refund_id' => $refund->id,
            'pos_order_item_id' => $world['item']->id,
            'product_id' => $world['item']->product_id,
            'quantity' => '1',
            'line_total' => '15000',
        ]);

        expect(fn () => $world['order']->delete())->toThrow(QueryException::class);

        $refund->delete();

        expect(PosRefundItem::query()->count())->toBe(0);
    });
});

describe('Migrasi 000403', function () {
    test('siklus down lalu up bersih', function () {
        $migration = require database_path('migrations/2026_12_31_000403_create_pos_refunds_tables.php');

        $migration->down();

        expect(Schema::hasTable('pos_refunds'))->toBeFalse()
            ->and(Schema::hasTable('pos_refund_items'))->toBeFalse();

        $migration->up();

        expect(Schema::hasTable('pos_refunds'))->toBeTrue()
            ->and(Schema::hasTable('pos_refund_items'))->toBeTrue();

        expect(makePosRefund(posRefundWorld())->exists)->toBeTrue();
    });
});

describe('Purpose pos_payment_proof & UploadTokenRule', function () {
    beforeEach(function () {
        $this->cashierUser = User::factory()->create();
        Auth::login($this->cashierUser);
    });

    /**
     * @param  array<string, mixed>  $overrides
     */
    function posProofUpload(User $owner, array $overrides = []): ChunkedUpload
    {
        return ChunkedUpload::factory()->completed('image/jpeg')->create([
            'user_id' => $owner->id,
            'purpose' => 'pos_payment_proof',
            'original_name' => 'struk-edc.jpg',
            ...$overrides,
        ]);
    }

    function posProofTokenPasses(string $token): bool
    {
        return ! Validator::make(['upload_id' => $token], ['upload_id' => [new UploadTokenRule('pos_payment_proof')]])->fails();
    }

    test('konfigurasi purpose privat: disk export, 5120 KB, jpg/jpeg/png/pdf, folder pos-payment-proofs', function () {
        $config = config('uploads.purposes.pos_payment_proof');

        expect($config['disk'])->toBe('export')
            ->and($config['max_kb'])->toBe(5120)
            ->and($config['extensions'])->toBe(['jpg', 'jpeg', 'png', 'pdf'])
            ->and($config['mimes'])->toBe(['image/jpeg', 'image/png', 'application/pdf'])
            ->and($config['folder'])->toBe('pos-payment-proofs')
            ->and(UploadPurposePolicy::availablePurposes())->toContain('pos_payment_proof');

        foreach (['jpg', 'png', 'pdf'] as $ext) {
            expect(UploadPurposePolicy::isExtensionAllowed('pos_payment_proof', "struk.{$ext}"))->toBeTrue();
        }
        foreach (['svg', 'exe', 'php', 'apk'] as $ext) {
            expect(UploadPurposePolicy::isExtensionAllowed('pos_payment_proof', "struk.{$ext}"))->toBeFalse();
        }
    });

    test('menerima token completed milik user yang sama (jpg, png, pdf)', function () {
        foreach ([['jpg', 'image/jpeg'], ['png', 'image/png'], ['pdf', 'application/pdf']] as [$ext, $mime]) {
            $upload = posProofUpload($this->cashierUser, ['original_name' => "bukti.{$ext}", 'mime_type' => $mime]);

            expect(posProofTokenPasses((string) $upload->id))->toBeTrue();
        }
    });

    test('menolak purpose berbeda, user berbeda, belum completed, terpakai, kedaluwarsa, atau tak dikenal', function () {
        $owner = $this->cashierUser;

        expect(posProofTokenPasses((string) posProofUpload($owner, ['purpose' => 'expense_receipt'])->id))->toBeFalse()
            ->and(posProofTokenPasses((string) posProofUpload(User::factory()->create())->id))->toBeFalse()
            ->and(posProofTokenPasses((string) posProofUpload($owner, ['status' => ChunkedUpload::STATUS_UPLOADING])->id))->toBeFalse()
            ->and(posProofTokenPasses((string) posProofUpload($owner, ['status' => ChunkedUpload::STATUS_USED, 'used_at' => now()])->id))->toBeFalse()
            ->and(posProofTokenPasses((string) posProofUpload($owner, ['expires_at' => now()->subHour()])->id))->toBeFalse()
            ->and(posProofTokenPasses('01ARZ3NDEKTSV4RRFFQ69G5FAV'))->toBeFalse();
    });

    test('ekstensi di luar allowlist dan batas ukuran dibatasi konfigurasi purpose', function () {
        expect(UploadPurposePolicy::isExtensionAllowed('pos_payment_proof', 'bukti.svg'))->toBeFalse()
            ->and((int) config('uploads.purposes.pos_payment_proof.max_kb'))->toBeLessThanOrEqual(5120)
            ->and(in_array('image/svg+xml', config('uploads.purposes.pos_payment_proof.mimes'), true))->toBeFalse();
    });
});

<?php

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\JournalEntries\UpdateJournalEntryAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\Asset;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StockPostingService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class)->group('multi-entity');

/** Perusahaan default hasil migrasi `000003` (selalu ada setelah migrate). */
function defaultCompanyId(): int
{
    return (int) Company::query()->orderByDesc('is_default')->orderBy('id')->value('id');
}

/** Jalankan ulang `up()` migrasi backfill `000005` (idempoten). */
function runCompanyBackfill(): void
{
    $migration = require database_path('migrations/2026_12_30_000005_backfill_company_id_and_update_period_balance_uniques.php');
    $migration->up();
}

function nullifyCompanyId(string $table, int $id): void
{
    DB::table($table)->where('id', $id)->update(['company_id' => null]);
}

describe('Backfill company_id (migrasi 000005)', function () {
    it('mengisi company_id dari cabang, gudang, cabang gudang, dan perusahaan default', function () {
        $other = Company::factory()->create();
        $branchOther = Branch::factory()->create(['company_id' => $other->id]);
        $branchNoCompany = Branch::factory()->create();
        DB::table('branches')->where('id', $branchNoCompany->id)->update(['company_id' => null]);

        $customer = Customer::factory()->create(['branch_id' => $branchOther->id]);
        $customerNoCompany = Customer::factory()->create(['branch_id' => $branchNoCompany->id]);
        $warehouse = Warehouse::factory()->create(['branch_id' => $branchOther->id]);
        $product = Product::factory()->create(['branch_id' => null]);
        $period = PeriodClosing::factory()->create();

        $adjustment = StockAdjustment::factory()->create(['warehouse_id' => $warehouse->id]);
        $purchaseOrder = PurchaseOrder::factory()->create(['warehouse_id' => $warehouse->id]);

        foreach ([
            'customers' => [$customer->id, $customerNoCompany->id],
            'warehouses' => [$warehouse->id],
            'products' => [$product->id],
            'period_closings' => [$period->id],
            'stock_adjustments' => [$adjustment->id],
            'purchase_orders' => [$purchaseOrder->id],
        ] as $table => $ids) {
            foreach ($ids as $id) {
                nullifyCompanyId($table, $id);
            }
        }

        runCompanyBackfill();

        $company = fn (string $table, int $id): int => (int) DB::table($table)->where('id', $id)->value('company_id');

        expect($company('customers', $customer->id))->toBe($other->id)
            ->and($company('customers', $customerNoCompany->id))->toBe(defaultCompanyId())
            ->and($company('warehouses', $warehouse->id))->toBe($other->id)
            ->and($company('products', $product->id))->toBe(defaultCompanyId())
            ->and($company('period_closings', $period->id))->toBe(defaultCompanyId())
            // Tabel berbasis gudang membaca company_id gudang yang sudah terisi.
            ->and($company('stock_adjustments', $adjustment->id))->toBe($other->id)
            ->and($company('purchase_orders', $purchaseOrder->id))->toBe($other->id);
    });

    it('mengisi jurnal dari cabang header, cabang baris, atau perusahaan default', function () {
        $other = Company::factory()->create();
        $branchOther = Branch::factory()->create(['company_id' => $other->id]);
        $account = Account::factory()->create();

        $viaHeader = JournalEntry::factory()->create(['branch_id' => $branchOther->id]);
        $viaLine = JournalEntry::factory()->create(['branch_id' => null]);
        $viaLine->lines()->create([
            'account_id' => $account->id,
            'branch_id' => $branchOther->id,
            'debit' => 10,
            'credit' => 0,
        ]);
        $plain = JournalEntry::factory()->create(['branch_id' => null]);

        foreach ([$viaHeader, $viaLine, $plain] as $entry) {
            nullifyCompanyId('journal_entries', $entry->id);
        }

        runCompanyBackfill();

        expect(JournalEntry::find($viaHeader->id)->company_id)->toBe($other->id)
            ->and(JournalEntry::find($viaLine->id)->company_id)->toBe($other->id)
            ->and(JournalEntry::find($plain->id)->company_id)->toBe(defaultCompanyId());
    });

    it('idempoten dan tidak menimpa company_id yang sudah terisi', function () {
        $other = Company::factory()->create();
        $branchDefault = Branch::factory()->create();
        $customer = Customer::factory()->create(['branch_id' => $branchDefault->id, 'company_id' => $other->id]);

        runCompanyBackfill();
        runCompanyBackfill();

        expect($customer->fresh()->company_id)->toBe($other->id)
            ->and(DB::table('customers')->whereNull('company_id')->count())->toBe(0);
    });

    it('memproses baris dalam batch (lebih dari satu putaran)', function () {
        $branch = Branch::factory()->create();
        Customer::factory()->count(3)->create(['branch_id' => $branch->id]);
        DB::table('customers')->update(['company_id' => null]);

        $migration = require database_path('migrations/2026_12_30_000005_backfill_company_id_and_update_period_balance_uniques.php');
        $constant = (new ReflectionClass($migration))->getReflectionConstant('CHUNK_SIZE');
        expect($constant->getValue())->toBe(1000);

        $migration->up();

        expect(DB::table('customers')->whereNull('company_id')->count())->toBe(0);
    });
});

describe('Hook AssignsCompanyId', function () {
    it('mengisi company_id non-null pada model-model utama', function () {
        $models = [
            JournalEntry::factory()->create(['branch_id' => null]),
            CustomerInvoice::factory()->create(),
            PurchaseOrder::factory()->create(),
            Warehouse::factory()->create(),
            Customer::factory()->create(),
            Supplier::factory()->create(),
            Product::factory()->create(),
            Asset::factory()->create(),
            PeriodClosing::factory()->create(),
            AccountBalance::factory()->create(),
        ];

        foreach ($models as $model) {
            expect($model->fresh()->company_id)->not->toBeNull(class_basename($model));
        }
    });

    it('mengikuti perusahaan cabang atau gudang dan mempertahankan nilai eksplisit', function () {
        $other = Company::factory()->create();
        $branchOther = Branch::factory()->create(['company_id' => $other->id]);
        $warehouseOther = Warehouse::factory()->create(['branch_id' => $branchOther->id]);

        expect($warehouseOther->fresh()->company_id)->toBe($other->id)
            ->and(Customer::factory()->create(['branch_id' => $branchOther->id])->company_id)->toBe($other->id)
            ->and(CustomerInvoice::factory()->create(['branch_id' => $branchOther->id])->company_id)->toBe($other->id)
            ->and(PurchaseOrder::factory()->create(['warehouse_id' => $warehouseOther->id])->company_id)->toBe($other->id)
            ->and(Asset::factory()->create(['branch_id' => $branchOther->id])->company_id)->toBe($other->id)
            ->and(Product::factory()->create(['branch_id' => null])->company_id)->toBe(defaultCompanyId())
            ->and(Customer::factory()->create(['branch_id' => $branchOther->id, 'company_id' => defaultCompanyId()])->company_id)
            ->toBe(defaultCompanyId());
    });

    it('StockPostingService mengisi company_id movement dari gudang', function () {
        $other = Company::factory()->create();
        $branchOther = Branch::factory()->create(['company_id' => $other->id]);
        $warehouseOther = Warehouse::factory()->create(['branch_id' => $branchOther->id]);
        $warehouseDefault = Warehouse::factory()->create();
        $product = Product::factory()->create(['cost' => 0]);

        foreach ([$warehouseOther, $warehouseDefault] as $warehouse) {
            $adjustment = StockAdjustment::factory()->create([
                'warehouse_id' => $warehouse->id,
                'status' => 'approved',
                'inventory_stocktake_id' => null,
                'journal_entry_id' => null,
                'approved_by' => User::factory()->create()->id,
                'approved_at' => now(),
            ]);
            StockAdjustmentItem::factory()->create([
                'stock_adjustment_id' => $adjustment->id,
                'product_id' => $product->id,
                'quantity_adjusted' => 5,
            ]);
            app(StockPostingService::class)->postStockAdjustment($adjustment->refresh());
        }

        $movementCompany = fn (Warehouse $warehouse): int => (int) StockMovement::query()
            ->where('warehouse_id', $warehouse->id)->value('company_id');

        expect($movementCompany($warehouseOther))->toBe($other->id)
            ->and($movementCompany($warehouseDefault))->toBe(defaultCompanyId());
    });
});

describe('Unique per perusahaan', function () {
    it('period_closings mengizinkan dua perusahaan pada periode sama, menolak duplikat satu perusahaan', function () {
        $companyB = Company::factory()->create();
        $fiscalYear = FiscalYear::factory()->create();
        $attributes = [
            'fiscal_year_id' => $fiscalYear->id,
            'period_month' => 3,
            'period_year' => 2026,
            'closing_type' => 'monthly',
        ];

        PeriodClosing::factory()->create($attributes + ['company_id' => defaultCompanyId()]);
        PeriodClosing::factory()->create($attributes + ['company_id' => $companyB->id]);

        expect(PeriodClosing::query()->where('fiscal_year_id', $fiscalYear->id)->count())->toBe(2)
            ->and(fn () => PeriodClosing::factory()->create($attributes + ['company_id' => $companyB->id]))
            ->toThrow(QueryException::class);
    });

    it('account_balances mengizinkan dua perusahaan pada kunci sama, menolak duplikat satu perusahaan', function () {
        $companyB = Company::factory()->create();
        $fiscalYear = FiscalYear::factory()->create();
        $account = Account::factory()->create();
        $attributes = [
            'account_id' => $account->id,
            'fiscal_year_id' => $fiscalYear->id,
            'period_month' => 4,
            'period_year' => 2026,
        ];

        AccountBalance::factory()->create($attributes + ['company_id' => defaultCompanyId()]);
        AccountBalance::factory()->create($attributes + ['company_id' => $companyB->id]);

        expect(AccountBalance::query()->where('account_id', $account->id)->count())->toBe(2)
            ->and(fn () => AccountBalance::factory()->create($attributes + ['company_id' => defaultCompanyId()]))
            ->toThrow(QueryException::class);
    });
});

describe('Guard jurnal satu perusahaan', function () {
    beforeEach(function () {
        $fiscalYear = FiscalYear::factory()->create([
            'name' => '2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => 'open',
        ]);
        $coaVersion = CoaVersion::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'name' => 'COA 2026 Guard',
            'status' => 'active',
        ]);

        foreach ([
            ['code' => '11110', 'name' => 'Cash in Bank', 'type' => 'asset', 'normal_balance' => 'debit'],
            ['code' => '52000', 'name' => 'General & Admin Expense', 'type' => 'expense', 'normal_balance' => 'debit'],
            ['code' => '1999-IBC', 'name' => 'Inter-Branch Clearing', 'type' => 'asset', 'normal_balance' => 'debit'],
        ] as $account) {
            Account::factory()->create($account + [
                'coa_version_id' => $coaVersion->id,
                'is_active' => true,
            ]);
        }

        $this->accounts = Account::where('coa_version_id', $coaVersion->id)->pluck('id', 'code')->toArray();

        $this->companyB = Company::factory()->create();
        $this->branchA1 = Branch::factory()->create(['company_id' => defaultCompanyId()]);
        $this->branchA2 = Branch::factory()->create(['company_id' => defaultCompanyId()]);
        $this->branchB = Branch::factory()->create(['company_id' => $this->companyB->id]);
    });

    /**
     * @return array<string, mixed>
     */
    function journalPayload(object $test, Branch $creditBranch, Branch $debitBranch, string $status = 'draft'): array
    {
        return [
            'entry_date' => '2026-03-02',
            'description' => 'Pembayaran biaya antar cabang',
            'status' => $status,
            'lines' => [
                ['account_id' => $test->accounts['11110'], 'branch_id' => $creditBranch->id, 'debit' => 0, 'credit' => 500000],
                ['account_id' => $test->accounts['52000'], 'branch_id' => $debitBranch->id, 'debit' => 500000, 'credit' => 0],
            ],
        ];
    }

    it('CreateJournalEntryAction menolak cabang dua perusahaan dengan 422', function () {
        $before = JournalEntry::count();

        try {
            app(CreateJournalEntryAction::class)->execute(journalPayload($this, $this->branchA1, $this->branchB, 'posted'));
            $this->fail('Seharusnya ditolak.');
        } catch (ApiErrorException $e) {
            expect($e->getStatusCode())->toBe(422)
                ->and($e->errorCode)->toBe('journal_entry.cross_company_branch_mismatch')
                ->and($e->getMessage())->not->toBe('journal_entry.cross_company_branch_mismatch');
        }

        expect(JournalEntry::count())->toBe($before);
    });

    it('menolak pula cabang header yang berbeda perusahaan dari cabang baris', function () {
        $payload = journalPayload($this, $this->branchA1, $this->branchA2) + ['branch_id' => $this->branchB->id];

        expect(fn () => app(CreateJournalEntryAction::class)->execute($payload))
            ->toThrow(ApiErrorException::class);
    });

    it('UpdateJournalEntryAction menolak cabang dua perusahaan dan tidak mengubah jurnal', function () {
        $entry = app(CreateJournalEntryAction::class)
            ->execute(journalPayload($this, $this->branchA1, $this->branchA2));
        $linesBefore = $entry->lines()->count();

        try {
            app(UpdateJournalEntryAction::class)
                ->execute($entry, journalPayload($this, $this->branchA1, $this->branchB));
            $this->fail('Seharusnya ditolak.');
        } catch (ApiErrorException $e) {
            expect($e->getStatusCode())->toBe(422)
                ->and($e->errorCode)->toBe('journal_entry.cross_company_branch_mismatch');
        }

        expect($entry->fresh()->company_id)->toBe(defaultCompanyId())
            ->and($entry->lines()->count())->toBe($linesBefore);
    });

    it('multi-cabang dalam satu perusahaan tetap memposting kliring 1999-IBC dan mengisi company_id', function () {
        $entry = app(CreateJournalEntryAction::class)
            ->execute(journalPayload($this, $this->branchA1, $this->branchA2, 'posted'));

        $clearingLines = $entry->lines()->where('account_id', $this->accounts['1999-IBC'])->get();

        expect($entry->company_id)->toBe(defaultCompanyId())
            ->and($clearingLines)->toHaveCount(2);

        $updated = app(UpdateJournalEntryAction::class)->execute(
            app(CreateJournalEntryAction::class)->execute(journalPayload($this, $this->branchA2, $this->branchA1)),
            journalPayload($this, $this->branchA1, $this->branchA2),
        );

        expect($updated->company_id)->toBe(defaultCompanyId())
            ->and($updated->lines()->where('account_id', $this->accounts['1999-IBC'])->count())->toBe(2);
    });

    it('mengisi company_id jurnal dari perusahaan cabang non-default atau default tanpa cabang', function () {
        $payload = [
            'entry_date' => '2026-03-02',
            'description' => 'Jurnal satu cabang perusahaan kedua',
            'lines' => [
                ['account_id' => $this->accounts['11110'], 'branch_id' => $this->branchB->id, 'debit' => 0, 'credit' => 1000],
                ['account_id' => $this->accounts['52000'], 'branch_id' => $this->branchB->id, 'debit' => 1000, 'credit' => 0],
            ],
        ];
        $withBranch = app(CreateJournalEntryAction::class)->execute($payload);

        foreach ($payload['lines'] as $i => $line) {
            $payload['lines'][$i]['branch_id'] = null;
        }
        $withoutBranch = app(CreateJournalEntryAction::class)->execute($payload);

        expect($withBranch->company_id)->toBe($this->companyB->id)
            ->and($withoutBranch->company_id)->toBe(defaultCompanyId());
    });

    it('UpdateJournalEntryAction menolak jurnal company-wide perusahaan A yang baris-barisnya menunjuk cabang perusahaan B', function () {
        $entry = app(CreateJournalEntryAction::class)->execute([
            'entry_date' => '2026-03-02',
            'description' => 'Jurnal company-wide perusahaan A',
            'lines' => [
                ['account_id' => $this->accounts['11110'], 'branch_id' => null, 'debit' => 0, 'credit' => 1000],
                ['account_id' => $this->accounts['52000'], 'branch_id' => null, 'debit' => 1000, 'credit' => 0],
            ],
        ]);
        expect($entry->company_id)->toBe(defaultCompanyId())->and($entry->branch_id)->toBeNull();

        try {
            app(UpdateJournalEntryAction::class)
                ->execute($entry, journalPayload($this, $this->branchB, $this->branchB));
            $this->fail('Seharusnya ditolak.');
        } catch (ApiErrorException $e) {
            expect($e->getStatusCode())->toBe(422)
                ->and($e->errorCode)->toBe('journal_entry.cross_company_branch_mismatch');
        }

        expect($entry->fresh()->company_id)->toBe(defaultCompanyId());
    });

    it('UpdateJournalEntryAction mempertahankan company_id B pada jurnal company-wide tanpa cabang', function () {
        $entry = app(CreateJournalEntryAction::class)->execute([
            'entry_date' => '2026-03-02',
            'description' => 'Jurnal company-wide perusahaan B',
            'company_id' => $this->companyB->id,
            'lines' => [
                ['account_id' => $this->accounts['11110'], 'branch_id' => null, 'debit' => 0, 'credit' => 1000],
                ['account_id' => $this->accounts['52000'], 'branch_id' => null, 'debit' => 1000, 'credit' => 0],
            ],
        ]);
        expect($entry->company_id)->toBe($this->companyB->id);

        $updated = app(UpdateJournalEntryAction::class)->execute($entry, [
            'entry_date' => '2026-03-03',
            'description' => 'Jurnal company-wide perusahaan B (revisi)',
            'lines' => [
                ['account_id' => $this->accounts['11110'], 'branch_id' => null, 'debit' => 0, 'credit' => 2000],
                ['account_id' => $this->accounts['52000'], 'branch_id' => null, 'debit' => 2000, 'credit' => 0],
            ],
        ]);

        expect($updated->company_id)->toBe($this->companyB->id)
            ->and($entry->fresh()->company_id)->toBe($this->companyB->id);
    });

    it('CreateJournalEntryAction menghormati company_id eksplisit terhadap cabang baris', function () {
        $before = JournalEntry::count();

        try {
            app(CreateJournalEntryAction::class)->execute(
                journalPayload($this, $this->branchB, $this->branchB) + ['company_id' => defaultCompanyId()],
            );
            $this->fail('Seharusnya ditolak.');
        } catch (ApiErrorException $e) {
            expect($e->getStatusCode())->toBe(422)
                ->and($e->errorCode)->toBe('journal_entry.cross_company_branch_mismatch');
        }

        expect(JournalEntry::count())->toBe($before);

        $entry = app(CreateJournalEntryAction::class)->execute([
            'entry_date' => '2026-03-02',
            'description' => 'Jurnal eksplisit perusahaan B',
            'company_id' => $this->companyB->id,
            'lines' => [
                ['account_id' => $this->accounts['11110'], 'branch_id' => null, 'debit' => 0, 'credit' => 500],
                ['account_id' => $this->accounts['52000'], 'branch_id' => null, 'debit' => 500, 'credit' => 0],
            ],
        ]);

        expect($entry->company_id)->toBe($this->companyB->id);
    });

    it('menerjemahkan pesan error 1:1 di en dan id', function () {
        foreach (['en', 'id'] as $locale) {
            $translations = translationsAll($locale);
            expect($translations)->toHaveKey('journal_entry.cross_company_branch_mismatch');
        }
    });
});

describe('Rollback migrasi 000005 dan 000004', function () {
    it('down 000005 -> down 000004 -> up 000004 -> up 000005 berjalan bolak-balik tanpa error', function () {
        $m4 = require database_path('migrations/2026_12_30_000004_add_company_id_to_legacy_core_tables.php');
        $m5 = require database_path('migrations/2026_12_30_000005_backfill_company_id_and_update_period_balance_uniques.php');
        $mBooks = require database_path('migrations/2027_05_10_000100_create_accounting_books_and_add_book_code_columns.php');
        $mMasterUniques = require database_path('migrations/2027_05_21_000100_scope_master_uniques_per_company.php');

        // Ditandai di awal: file berikutnya selalu migrasi ulang, juga bila pemulihan skema di bawah gagal.
        RefreshDatabaseState::$migrated = false;
        $failure = null;

        try {
            // Kolom generated `company_scope_key` membaca `company_id`: lepas dulu sebelum `000004` menghapus kolomnya.
            $mMasterUniques->down();
            $mBooks->down();
            $m5->down();
            $m4->down();

            expect(Schema::hasColumn('customers', 'company_id'))->toBeFalse();

            $m4->up();
            $m5->up();

            expect(Schema::hasColumn('customers', 'company_id'))->toBeTrue()
                ->and(Schema::hasIndex('period_closings', 'period_closings_company_unique'))->toBeTrue();
        } catch (Throwable $e) {
            $failure = $e;
        }

        try {
            // Semua `up()` idempoten: jalankan semuanya, karena `down()` bisa berhenti di tabel mana pun.
            foreach ([$m4, $m5, $mBooks, $mMasterUniques] as $migration) {
                $migration->up();
            }
        } catch (Throwable $e) {
            // Kegagalan rollback lebih dulu terjadi, jadi jangan ditutupi error pemulihan.
            $failure ??= $e;
        }

        if ($failure !== null) {
            throw $failure;
        }

        expect(Schema::hasIndex('period_closings', 'period_closings_company_book_unique'))->toBeTrue()
            ->and(Schema::hasIndex('period_closings', 'period_closings_company_unique'))->toBeFalse()
            ->and(Schema::hasColumn('products', 'company_scope_key'))->toBeTrue();
    });
});

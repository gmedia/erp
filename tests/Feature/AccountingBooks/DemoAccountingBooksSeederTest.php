<?php

use App\Models\AccountingBook;
use App\Models\Company;
use App\Models\IntercompanyInventoryLotLedger;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Product;
use Database\Seeders\CoaSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->group('accounting-books');

function demoAccountingBooksSeeder(): Seeder
{
    $seeder = require database_path('seeders/demo/accounting-books.php');

    expect($seeder)->toBeInstanceOf(Seeder::class);

    return $seeder;
}

function demoAccountingBooksDefaultCompany(): Company
{
    return Company::query()
        ->orderByDesc('is_default')
        ->orderBy('id')
        ->firstOrFail();
}

test('returns an anonymous Seeder and seeds STATUTORY, IFRS, and TAX books with balanced posted delta journals', function () {
    $this->seed(CoaSeeder::class);

    $company = demoAccountingBooksDefaultCompany();
    $seeder = require database_path('seeders/demo/accounting-books.php');

    expect($seeder)->toBeInstanceOf(Seeder::class)
        ->and((new ReflectionClass($seeder))->isAnonymous())->toBeTrue();

    $seeder->run();

    $books = AccountingBook::query()
        ->where('company_id', $company->id)
        ->get()
        ->keyBy('code');

    expect($books->keys()->sort()->values()->all())->toContain('STATUTORY', 'IFRS', 'TAX')
        ->and($books['STATUTORY']->standard)->toBe('PSAK')
        ->and($books['STATUTORY']->ledger_mode)->toBe(AccountingBook::MODE_LEADING)
        ->and($books['STATUTORY']->base_book_code)->toBeNull()
        ->and($books['IFRS']->name)->toBe('IFRS Group Reporting Book')
        ->and($books['IFRS']->standard)->toBe('IFRS')
        ->and($books['IFRS']->ledger_mode)->toBe(AccountingBook::MODE_EXTENSION)
        ->and($books['IFRS']->base_book_code)->toBe(AccountingBook::CODE_STATUTORY)
        ->and($books['IFRS']->is_active)->toBeTrue()
        ->and($books['TAX']->name)->toBe('Fiscal Tax Reconciliation Book')
        ->and($books['TAX']->standard)->toBe('TAX')
        ->and($books['TAX']->ledger_mode)->toBe(AccountingBook::MODE_EXTENSION)
        ->and($books['TAX']->base_book_code)->toBe(AccountingBook::CODE_STATUTORY)
        ->and($books['TAX']->is_active)->toBeTrue();

    $deltaEntries = JournalEntry::query()
        ->where('company_id', $company->id)
        ->whereIn('book_code', ['IFRS', 'TAX'])
        ->with('lines')
        ->get();

    foreach (['IFRS', 'TAX'] as $bookCode) {
        $entries = $deltaEntries->where('book_code', $bookCode);

        expect($entries->count())->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(2);

        foreach ($entries as $entry) {
            expect($entry->status)->toBe('posted')
                ->and($entry->entry_number)->toMatch('/^JV-\d{4}-\d{5}$/')
                ->and($entry->lines)->not->toBeEmpty()
                ->and($entry->isBalanced())->toBeTrue();
        }
    }

    $texts = collect()
        ->merge($books->flatMap(fn (AccountingBook $book): array => [
            $book->code,
            $book->name,
            (string) ($book->description ?? ''),
        ]))
        ->merge($deltaEntries->flatMap(fn (JournalEntry $entry): array => [
            (string) ($entry->reference ?? ''),
            $entry->description,
        ]))
        ->merge($deltaEntries->flatMap(fn (JournalEntry $entry) => $entry->lines->pluck('memo')->all()))
        ->filter(fn ($value): bool => is_string($value) && $value !== '');

    foreach ($texts as $text) {
        foreach (['sample', 'dummy', 'test', 'contoh', 'lorem'] as $forbidden) {
            expect(stripos($text, $forbidden))->toBeFalse("Nilai '{$text}' memuat penanda terlarang '{$forbidden}'");
        }
    }
});

test('is idempotent on repeat runs and seeds intercompany inventory lots when a subsidiary and product exist', function () {
    $this->seed(CoaSeeder::class);

    $company = demoAccountingBooksDefaultCompany();
    $subsidiary = Company::factory()->create([
        'parent_company_id' => $company->id,
        'is_default' => false,
        'is_active' => true,
        'ownership_percentage' => '80.00',
        'consolidation_method' => Company::CONSOLIDATION_FULL,
    ]);

    Product::factory()->create();

    demoAccountingBooksSeeder()->run();

    $bookIds = AccountingBook::query()->where('company_id', $company->id)->orderBy('id')->pluck('id')->all();
    $journalIds = JournalEntry::query()->whereIn('book_code', ['IFRS', 'TAX'])->orderBy('id')->pluck('id')->all();
    $lineCount = JournalEntryLine::query()->whereIn('journal_entry_id', $journalIds)->count();
    $lots = IntercompanyInventoryLotLedger::query()
        ->where('parent_company_id', $company->id)
        ->orderBy('lot_code')
        ->get();

    expect($bookIds)->toHaveCount(3)
        ->and($journalIds)->toHaveCount(2)
        ->and($lineCount)->toBe(4)
        ->and($lots)->toHaveCount(2)
        ->and($lots->pluck('lot_code')->all())->toBe([
            'LOT-IC-' . now()->year . '-001',
            'LOT-IC-' . now()->year . '-002',
        ]);

    foreach ($lots as $lot) {
        expect($lot->seller_company_id)->not->toBe($lot->buyer_company_id)
            ->and($lot->seller_company_id)->toBeIn([$company->id, $subsidiary->id])
            ->and($lot->buyer_company_id)->toBeIn([$company->id, $subsidiary->id])
            ->and((float) $lot->buyer_unit_cost_functional)->toBeGreaterThan((float) $lot->seller_unit_cost_functional)
            ->and((float) $lot->quantity_on_hand)->toBeGreaterThan(0.0);
    }

    $lotIds = $lots->pluck('id')->all();

    demoAccountingBooksSeeder()->run();

    expect(AccountingBook::query()->where('company_id', $company->id)->orderBy('id')->pluck('id')->all())->toBe($bookIds)
        ->and(JournalEntry::query()->whereIn('book_code', ['IFRS', 'TAX'])->orderBy('id')->pluck('id')->all())->toBe($journalIds)
        ->and(JournalEntryLine::query()->whereIn('journal_entry_id', $journalIds)->count())->toBe($lineCount)
        ->and(IntercompanyInventoryLotLedger::query()->where('parent_company_id', $company->id)->orderBy('id')->pluck('id')->all())->toBe($lotIds);
});

test('does nothing in production environment', function () {
    $this->seed(CoaSeeder::class);

    $company = demoAccountingBooksDefaultCompany();

    Company::factory()->create([
        'parent_company_id' => $company->id,
        'is_default' => false,
        'is_active' => true,
    ]);

    Product::factory()->create();

    $originalEnvironment = app()->environment();

    try {
        app()->detectEnvironment(fn (): string => 'production');
        demoAccountingBooksSeeder()->run();
    } finally {
        app()->detectEnvironment(fn (): string => $originalEnvironment);
    }

    expect(AccountingBook::query()
        ->where('company_id', $company->id)
        ->whereIn('code', ['IFRS', 'TAX'])
        ->count())->toBe(0)
        ->and(JournalEntry::query()->whereIn('book_code', ['IFRS', 'TAX'])->count())->toBe(0)
        ->and(IntercompanyInventoryLotLedger::query()->count())->toBe(0);
});

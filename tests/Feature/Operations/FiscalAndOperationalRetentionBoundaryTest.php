<?php

use App\Models\ApPayment;
use App\Models\ArReceipt;
use App\Models\CoretaxExportBatch;
use App\Models\CreditNote;
use App\Models\CustomerInvoice;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PeriodClosing;
use App\Models\PosOrder;
use App\Models\PosPayment;
use App\Models\PosRefund;
use App\Models\SecurityLog;
use App\Models\StockMovement;
use App\Models\SupplierBill;
use App\Models\SupplierReturn;
use App\Models\TaxInvoice;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class)->group('operations');

it('keeps statutory fiscal models free from prunable and soft-delete traits', function () {
    $statutoryModels = [
        JournalEntry::class,
        JournalEntryLine::class,
        CustomerInvoice::class,
        SupplierBill::class,
        ArReceipt::class,
        ApPayment::class,
        CreditNote::class,
        SupplierReturn::class,
        TaxInvoice::class,
        CoretaxExportBatch::class,
        PosOrder::class,
        PosPayment::class,
        PosRefund::class,
        StockMovement::class,
        PeriodClosing::class,
    ];

    foreach ($statutoryModels as $model) {
        $traits = class_uses_recursive($model);

        expect($traits)->not->toContain(Prunable::class)
            ->and($traits)->not->toContain(MassPrunable::class)
            ->and($traits)->not->toContain(SoftDeletes::class);
    }
});

it('prunes 365-day operational telemetry while preserving 10-year fiscal records', function () {
    $oldActivity = Activity::query()->create([
        'log_name' => 'finance',
        'description' => 'Perubahan data lama',
        'created_at' => now()->subDays(400),
        'updated_at' => now()->subDays(400),
    ]);
    $recentActivity = Activity::query()->create([
        'log_name' => 'finance',
        'description' => 'Perubahan data baru',
        'created_at' => now()->subDays(10),
        'updated_at' => now()->subDays(10),
    ]);
    $oldSecurityLog = SecurityLog::factory()->create(['created_at' => now()->subDays(400)]);
    $recentSecurityLog = SecurityLog::factory()->create(['created_at' => now()->subDays(10)]);

    $nineYearEntry = JournalEntry::factory()->create([
        'created_at' => now()->subYears(9),
        'updated_at' => now()->subYears(9),
    ]);
    $nineYearLine = JournalEntryLine::factory()->create([
        'journal_entry_id' => $nineYearEntry->id,
        'created_at' => now()->subYears(9),
        'updated_at' => now()->subYears(9),
    ]);
    $tenYearEntry = JournalEntry::factory()->create([
        'created_at' => now()->subYears(10),
        'updated_at' => now()->subYears(10),
    ]);
    $tenYearLine = JournalEntryLine::factory()->create([
        'journal_entry_id' => $tenYearEntry->id,
        'created_at' => now()->subYears(10),
        'updated_at' => now()->subYears(10),
    ]);

    $this->artisan('audit-logs:prune')->assertSuccessful();
    $this->artisan('security-logs:prune')->assertSuccessful();

    expect(Activity::query()->whereKey($oldActivity->id)->exists())->toBeFalse()
        ->and(Activity::query()->whereKey($recentActivity->id)->exists())->toBeTrue()
        ->and(SecurityLog::query()->whereKey($oldSecurityLog->id)->exists())->toBeFalse()
        ->and(SecurityLog::query()->whereKey($recentSecurityLog->id)->exists())->toBeTrue()
        ->and(JournalEntry::query()->whereKey($nineYearEntry->id)->exists())->toBeTrue()
        ->and(JournalEntryLine::query()->whereKey($nineYearLine->id)->exists())->toBeTrue()
        ->and(JournalEntry::query()->whereKey($tenYearEntry->id)->exists())->toBeTrue()
        ->and(JournalEntryLine::query()->whereKey($tenYearLine->id)->exists())->toBeTrue();
});

it('ships an ISO 27001 mapping with resolvable repo paths and no brand strings', function () {
    $path = base_path('docs/operations/iso-27001-control-mapping.md');

    expect(file_exists($path))->toBeTrue();

    $contents = (string) file_get_contents($path);

    preg_match_all('/`([^`]+)`/', $contents, $matches);

    $referencedPaths = collect($matches[1])
        ->filter(fn (string $value): bool => str_contains($value, '/')
            && ! str_contains($value, ' ')
            && preg_match('/\.(php|md|json|ya?ml|xml|tsx?|js)$/', $value) === 1)
        ->unique();

    foreach ($referencedPaths as $referencedPath) {
        expect(file_exists(base_path($referencedPath)) || is_dir(base_path($referencedPath)))
            ->toBeTrue("Referenced path does not exist: {$referencedPath}");
    }

    foreach (['g' . 'media', 'dok' . 'fin', 'dok' . 'pos'] as $brand) {
        expect(stripos($contents, $brand))->toBeFalse("Forbidden brand string found: {$brand}");
    }
});

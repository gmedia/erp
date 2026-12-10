<?php

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('operations');

/** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
function disasterRecoveryFilesystemConfig(array $environment): array
{
    $server = $_SERVER;
    $env = $_ENV;

    try {
        foreach ($environment as $key => $value) {
            $_SERVER[$key] = $value;
            $_ENV[$key] = $value;
        }

        $config = require config_path('filesystems.php');

        return [$config, $config['disks']];
    } finally {
        $_SERVER = $server;
        $_ENV = $env;
    }
}

/** @return array{0: string, 1: string} */
function disasterRecoveryLedgerTotals(): array
{
    $row = DB::selectOne(
        'SELECT COALESCE(SUM(jel.debit), 0) AS total_debit, COALESCE(SUM(jel.credit), 0) AS total_credit
         FROM journal_entry_lines jel
         INNER JOIN journal_entries je ON je.id = jel.journal_entry_id
         WHERE je.status = ?',
        ['posted']
    );

    return [(string) $row->total_debit, (string) $row->total_credit];
}

test('runbook DR lengkap, tautan valid, command terdaftar, dan bebas string terlarang', function () {
    $path = base_path('docs/operations/disaster-recovery-runbook.md');
    expect(is_file($path))->toBeTrue();
    $contents = (string) file_get_contents($path);

    foreach (['RPO', 'RTO', 'APP_KEY', '.env', '--single-transaction', '--routines', '--triggers',
        'backup:run', 'SHA-256', 'scripts/minio-bucket.sh', 'migrate --force', 'optimize:clear',
        'queue:work', 'schedule:work', 'system-health:run', 'object_storage', 'journal_entry_lines',
        'posted', 'bccomp', '2FA', 'Berita Acara'] as $required) {
        expect($contents)->toContain($required);
    }

    preg_match_all('/\[[^\]]*\]\(([^)]+)\)/', $contents, $links);

    foreach ($links[1] as $link) {
        $link = trim($link);

        if ($link === '' || str_starts_with($link, '#') || preg_match('#^https?://#i', $link) === 1) {
            continue;
        }

        $resolved = realpath(dirname($path) . '/' . (string) strtok($link, '#'));
        expect($resolved)->not->toBeFalse("Tautan runbook tidak ditemukan: {$link}");
    }

    preg_match_all('/php artisan ([a-z][a-z0-9:_-]*)/i', $contents, $commands);

    foreach (array_unique($commands[1]) as $command) {
        expect(Artisan::all())->toHaveKey($command);
    }

    expect(preg_match('/' . implode('|', ['g' . 'media', 'dok' . 'fin', 'dok' . 'pos']) . '/i', $contents))->toBe(0);
});

test('disk backup dan artefak privat tidak mewarisi visibilitas publik', function () {
    expect(config('filesystems.disks.s3.visibility'))->toBe('private')
        ->and(config('filesystems.disks.public_assets.visibility'))->toBe('public')
        ->and(config('backup.backup.destination.disks'))->toBe(['backups']);

    [, $disks] = disasterRecoveryFilesystemConfig([
        'FILESYSTEM_DISK' => 's3',
        'AWS_PRIVATE_BUCKET' => 'perusahaan-private',
        'AWS_PUBLIC_BUCKET' => 'perusahaan-public',
    ]);

    expect($disks['backups'])->toBe($disks['s3'])
        ->and($disks['backups']['visibility'])->toBe('private')
        ->and($disks['s3']['bucket'])->toBe('perusahaan-private')
        ->and($disks['public_assets']['bucket'])->toBe('perusahaan-public')
        ->and($disks['public_assets']['bucket'])->not->toBe($disks['backups']['bucket']);
});

test('gate kesehatan dan invarian buku besar mendeteksi restore parsial', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);
    $this->postJson('/api/system-health/run')->assertOk();
    $components = collect($this->getJson('/api/system-health')->assertOk()->json('components'))->keyBy('name');

    expect($components->keys()->all())->toContain('database', 'redis', 'object_storage')
        ->and($components['database']['status'])->toBe('ok')
        ->and($components['object_storage']['status'])->toBe('ok');

    $entry = JournalEntry::factory()->create(['status' => 'posted']);
    $debitAccount = Account::factory()->create();
    $creditAccount = Account::factory()->create();

    JournalEntryLine::factory()->createMany([
        ['journal_entry_id' => $entry->id, 'account_id' => $debitAccount->id, 'debit' => '1250.00', 'credit' => '0.00'],
        ['journal_entry_id' => $entry->id, 'account_id' => $creditAccount->id, 'debit' => '0.00', 'credit' => '1250.00'],
    ]);

    [$debit, $credit] = disasterRecoveryLedgerTotals();
    expect(bccomp($debit, $credit, 2))->toBe(0);

    JournalEntryLine::factory()->create([
        'journal_entry_id' => $entry->id,
        'account_id' => $debitAccount->id,
        'debit' => '1.00',
        'credit' => '0.00',
    ]);

    [$corruptDebit, $corruptCredit] = disasterRecoveryLedgerTotals();
    expect(bccomp($corruptDebit, $corruptCredit, 2))->not->toBe(0);
});

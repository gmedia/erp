<?php

use App\Models\Employee;
use App\Models\Permission;
use App\Models\SecurityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('system-health');

beforeEach(function () {
    config(['filesystems.disks.backups' => [
        'driver' => 'local',
        'root' => storage_path('framework/testing/backups'),
        'throw' => false,
        'report' => false,
    ]]);
    Storage::fake('backups');
});

function systemHealthBackupArchivePath(string $name, string $timestamp = '2026-12-01-01-30-00'): string
{
    return "{$name}/{$timestamp}.zip";
}

test('unauthenticated requests are rejected on backup archive endpoints', function () {
    $this->getJson('/api/system-health/backups')->assertUnauthorized();
    $this->getJson('/api/system-health/backups/' . str_repeat('a', 64) . '/download')
        ->assertUnauthorized();
});

test('user without system_health permission cannot list backup archives', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['admin_setting']), ['*']);

    $this->getJson('/api/system-health/backups')->assertForbidden();
});

test('user with system_health lists archives without disk paths', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    $name = config('backup.backup.name');
    Storage::disk('backups')->put(systemHealthBackupArchivePath($name), str_repeat('x', 2048));
    Storage::disk('backups')->put(
        systemHealthBackupArchivePath($name, '2026-12-02-01-30-00'),
        str_repeat('y', 1024),
    );

    $response = $this->getJson('/api/system-health/backups')->assertOk();

    $response->assertJsonStructure([
        'archives' => [['id', 'created_at', 'size_bytes']],
        'summary' => ['count', 'total_size_bytes', 'newest_at'],
    ]);

    expect($response->json('summary.count'))->toBe(2)
        ->and($response->json('summary.total_size_bytes'))->toBe(3072)
        ->and($response->json('summary.newest_at'))->toStartWith('2026-12-02')
        ->and($response->json('archives.0.created_at'))->toStartWith('2026-12-02')
        ->and($response->json('archives.0.size_bytes'))->toBe(1024);

    $body = (string) $response->getContent();

    expect($body)->not->toContain($name)
        ->not->toContain(storage_path())
        ->not->toContain('framework/testing/backups');
});

test('empty backup destination lists no archives', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    $response = $this->getJson('/api/system-health/backups')->assertOk();

    expect($response->json('archives'))->toBe([])
        ->and($response->json('summary'))->toBe([
            'count' => 0,
            'total_size_bytes' => 0,
            'newest_at' => null,
        ]);
});

test('user with system_health but without backup download permission cannot download', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    $name = config('backup.backup.name');
    $path = systemHealthBackupArchivePath($name);
    Storage::disk('backups')->put($path, 'zip-content');

    $id = $this->getJson('/api/system-health/backups')->json('archives.0.id');

    $this->getJson("/api/system-health/backups/{$id}/download")->assertForbidden();

    expect(SecurityLog::query()->where('event', SecurityLog::EVENT_BACKUP_DOWNLOADED)->count())
        ->toBe(0);
});

test('unknown and path-like archive ids return 404', function () {
    Sanctum::actingAs(
        createTestUserWithPermissions(['system_health', 'system_health.backup_download']),
        ['*'],
    );

    $name = config('backup.backup.name');
    Storage::disk('backups')->put(systemHealthBackupArchivePath($name), 'zip-content');

    $this->getJson('/api/system-health/backups/' . str_repeat('a', 64) . '/download')
        ->assertNotFound();
    $this->getJson('/api/system-health/backups/..%2F..%2F.env/download')
        ->assertNotFound();
    $this->getJson('/api/system-health/backups/' . rawurlencode($name . '/2026-12-01-01-30-00.zip') . '/download')
        ->assertNotFound();
});

test('listed archive id downloads the archive privately and records a security log', function () {
    $user = createTestUserWithPermissions(['system_health', 'system_health.backup_download']);
    Sanctum::actingAs($user, ['*']);

    $name = config('backup.backup.name');
    $path = systemHealthBackupArchivePath($name);
    Storage::disk('backups')->put($path, 'zip-content');

    $id = $this->getJson('/api/system-health/backups')->json('archives.0.id');

    $response = $this->get("/api/system-health/backups/{$id}/download");

    $response->assertOk();

    expect($response->headers->get('content-type'))->toContain('application/zip')
        ->and($response->headers->get('cache-control'))->toContain('private')
        ->and($response->headers->get('cache-control'))->toContain('no-store')
        ->and($response->headers->get('content-disposition'))->toContain('2026-12-01-01-30-00.zip')
        ->and($response->streamedContent())->toBe('zip-content');

    $log = SecurityLog::query()->where('event', SecurityLog::EVENT_BACKUP_DOWNLOADED)->first();

    expect($log)->not->toBeNull()
        ->and($log->user_id)->toBe($user->id)
        ->and($log->ip_address)->toBe('127.0.0.1')
        ->and($log->metadata['archive'])->toBe('2026-12-01-01-30-00.zip')
        ->and($log->metadata['backup_id'])->toBe($id)
        ->and($log->metadata)->not->toHaveKey('path');
});

test('backup download permission migration is idempotent and does not auto-grant', function () {
    $permission = Permission::query()->where('name', 'system_health.backup_download')->first();
    $parent = Permission::query()->where('name', 'system_health')->first();

    expect($permission)->not->toBeNull()
        ->and($parent)->not->toBeNull()
        ->and($permission->parent_id)->toBe($parent->id);

    $employee = Employee::factory()->create();
    $otherPermissionIds = Permission::query()
        ->where('name', '!=', 'system_health.backup_download')
        ->pluck('id')
        ->all();
    $employee->permissions()->sync($otherPermissionIds);

    $migration = require database_path('migrations/2026_12_01_000003_add_backup_download_permission.php');
    $migration->up();
    $migration->up();

    expect(Permission::query()->where('name', 'system_health.backup_download')->count())->toBe(1)
        ->and(DB::table('employee_permission')->where('permission_id', $permission->id)->count())->toBe(0)
        ->and($employee->permissions()->where('permissions.id', $permission->id)->exists())->toBeFalse();
});

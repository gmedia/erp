<?php

use Symfony\Component\Yaml\Yaml;

uses()->group('system-health');

/**
 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
 */
function systemHealthFilesystemConfigWithPrimaryDisk(string $primaryDisk, array $environment = []): array
{
    $server = $_SERVER;
    $env = $_ENV;

    try {
        $_SERVER['FILESYSTEM_DISK'] = $primaryDisk;
        $_ENV['FILESYSTEM_DISK'] = $primaryDisk;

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

test('backups disk mirrors the primary object storage so scheduler and web share a destination', function () {
    [$config, $disks] = systemHealthFilesystemConfigWithPrimaryDisk('s3', [
        'AWS_BUCKET' => 'primary-bucket',
    ]);

    expect($config['default'])->toBe('s3')
        ->and($disks['backups'])->toBe($disks['s3'])
        ->and($disks['backups']['driver'])->toBe('s3')
        ->and($disks['backups']['bucket'])->toBe('primary-bucket');
});

test('backups disk stays local when the primary disk is local', function () {
    [$config, $disks] = systemHealthFilesystemConfigWithPrimaryDisk('local');

    expect($config['default'])->toBe('local')
        ->and($disks['backups']['driver'])->toBe('local')
        ->and($disks['backups']['root'])->toContain('backups');
});

test('backup destination keeps the backups disk and database-only source', function () {
    expect(config('backup.backup.destination.disks'))->toBe(['backups'])
        ->and(config('backup.backup.source.files.include'))->toBe([]);
});

test('production app and scheduler share the same environment file', function () {
    $services = Yaml::parseFile(base_path('docker-compose.dist.yml'))['services'] ?? [];

    expect($services['app']['env_file'])->toBe($services['scheduler']['env_file'])
        ->and($services['app']['env_file'])->toContain('.env.production');
});

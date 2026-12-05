<?php

use Symfony\Component\Yaml\Yaml;

uses()->group('assistant');

// Kontrak antrean Asisten (#915, keputusan O1): koneksi `assistant` di
// config/queue.php dan layanan `assistant-queue` opsional di docker-compose.dist.yml.

it('mendefinisikan koneksi queue assistant dengan retry_after di atas timeout worker', function () {
    $connection = config('queue.connections.assistant');

    expect($connection)->toBeArray()
        ->and($connection['retry_after'])->toBeInt()->toBeGreaterThanOrEqual(180)
        ->and($connection['after_commit'])->toBeTrue()
        ->and($connection['queue'])->toBe('assistant');
});

it('menjadikan driver database sebagai default koneksi assistant', function () {
    $connection = config('queue.connections.assistant');

    expect($connection['driver'])->toBe('database')
        ->and($connection['table'])->toBe('jobs');
});

it('mendefinisikan layanan assistant-queue opsional dengan profil assistant', function () {
    $services = Yaml::parseFile(base_path('docker-compose.dist.yml'))['services'] ?? [];

    expect($services)->toHaveKey('assistant-queue')
        ->and($services['assistant-queue']['profiles'])->toBe(['assistant'])
        ->and($services['assistant-queue']['deploy']['replicas'])->toBe(1);
});

it('menyediakan worker assistant di profil background pada compose dev tanpa ikut sail up biasa', function () {
    $services = Yaml::parseFile(base_path('docker-compose.yml'))['services'] ?? [];

    expect($services)->toHaveKey('assistant-queue')
        ->and($services['assistant-queue']['profiles'])->toBe(['background'])
        ->and($services['assistant-queue']['image'])->toBe($services['queue']['image'])
        ->and($services['assistant-queue']['restart'])->toBe('unless-stopped')
        ->and($services['assistant-queue']['command'])->toContain('queue:work assistant')
        ->and($services['assistant-queue']['command'])->toContain('--queue=assistant');
});

it('menjalankan worker assistant dengan --tries=1 dan --timeout=120 di bawah retry_after', function () {
    $services = Yaml::parseFile(base_path('docker-compose.dist.yml'))['services'] ?? [];
    $command = $services['assistant-queue']['command'] ?? '';

    expect($command)
        ->toBeString()
        ->toContain('queue:work assistant')
        ->toContain('--queue=assistant')
        ->toContain('--tries=1')
        ->toContain('--timeout=120')
        ->toContain('--max-time=3600');
});

<?php

use Symfony\Component\Yaml\Yaml;

// Kontrak deploy produksi: worker antrean & scheduler wajib ada agar cek
// "Queue"/"Scheduler" di /system-health tidak gagal (Refs #652).
beforeEach(function () {
    $this->services = Yaml::parseFile(base_path('docker-compose.dist.yml'))['services'] ?? [];
});

it('menjalankan worker antrean pada stack produksi', function () {
    $hasWorker = collect($this->services)
        ->pluck('command')
        ->contains(fn ($command): bool => is_string($command) && str_contains($command, 'queue:work'));

    expect($hasWorker)->toBeTrue();
})->group('system-health');

it('menjalankan scheduler pada stack produksi', function () {
    $hasScheduler = collect($this->services)
        ->pluck('command')
        ->contains(fn ($command): bool => is_string($command) && str_contains($command, 'schedule:work'));

    expect($hasScheduler)->toBeTrue();
})->group('system-health');

it('memberi worker antrean image aplikasi dan restart policy yang sama', function () {
    $queueService = collect($this->services)->first(
        fn (array $service): bool => is_string($service['command'] ?? null)
            && str_contains($service['command'], 'queue:work'),
    );

    expect($queueService)->not->toBeNull()
        ->and($queueService['image'])->toBe($this->services['app']['image'])
        ->and($queueService['deploy']['restart_policy']['condition'])->toBe('any');
})->group('system-health');

<?php

use App\Console\Commands\GracefulScheduleWorkCommand;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

uses()->group('operations');

beforeEach(function () {
    if (! extension_loaded('pcntl')) {
        $this->markTestSkipped('ekstensi pcntl tidak tersedia di environment ini.');
    }

    $this->workDir = sys_get_temp_dir() . '/schedule-work-' . bin2hex(random_bytes(6));
    File::makeDirectory($this->workDir);
});

afterEach(function () {
    if (isset($this->workDir)) {
        File::deleteDirectory($this->workDir);
    }
});

/**
 * Menjalankan `schedule:work` di proses terpisah dengan jam beku. ARTISAN_BINARY diarahkan
 * ke berkas tiruan agar tidak ada tugas terjadwal sungguhan yang ikut berjalan.
 */
function startScheduleWork(string $workDir, string $frozenNow): Process
{
    File::put($workDir . '/artisan', <<<'PHP'
        <?php
        file_put_contents(__DIR__ . '/marker', "start\n", FILE_APPEND);
        sleep(2);
        file_put_contents(__DIR__ . '/marker', "end\n", FILE_APPEND);
        PHP);

    $script = <<<'PHP'
        use Illuminate\Support\Carbon;
        use Symfony\Component\Console\Input\ArgvInput;

        define('ARTISAN_BINARY', getenv('SCHEDULE_WORK_ARTISAN'));
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        Carbon::setTestNow(getenv('SCHEDULE_WORK_NOW'));
        exit($app->handleCommand(new ArgvInput(['artisan', 'schedule:work'])));
        PHP;

    // Laravel tidak memasang trap sinyal pada APP_ENV=testing.
    $process = new Process([PHP_BINARY, '-r', $script], base_path(), [
        'APP_ENV' => 'local',
        'APP_KEY' => config('app.key'),
        'SCHEDULE_WORK_ARTISAN' => $workDir . '/artisan',
        'SCHEDULE_WORK_NOW' => $frozenNow,
    ], null, 30);

    $process->start();
    $process->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'Running scheduled tasks'));

    return $process;
}

test('schedule:work memakai command yang menangani SIGTERM', function () {
    expect(Artisan::all()['schedule:work'])->toBeInstanceOf(GracefulScheduleWorkCommand::class);
});

test('schedule:work berhenti dengan exit 0 dalam 3 detik setelah SIGTERM saat tidak ada tugas', function () {
    $process = startScheduleWork($this->workDir, '2026-01-01 00:00:30');

    $signaledAt = microtime(true);
    $process->signal(SIGTERM);
    $exitCode = $process->wait();

    expect($exitCode)->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and(microtime(true) - $signaledAt)->toBeLessThan(3.0)
        ->and(File::exists($this->workDir . '/marker'))->toBeFalse();
});

test('schedule:work menunggu tugas yang sedang berjalan sebelum berhenti', function () {
    $process = startScheduleWork($this->workDir, '2026-01-01 00:00:00');
    $marker = $this->workDir . '/marker';

    $deadline = microtime(true) + 10;

    while (! File::exists($marker) && microtime(true) < $deadline) {
        usleep(50_000);
    }

    expect(File::get($marker))->toBe("start\n");

    $process->signal(SIGTERM);
    $exitCode = $process->wait();

    expect($exitCode)->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and(File::get($marker))->toBe("start\nend\n");
});

// Memanggil handler langsung di proses ini, karena pcov tidak mengukur subproses di atas.
test('handler SIGTERM menunggu semua tugas yang masih berjalan lalu mengembalikan exit 0', function () {
    $marker = $this->workDir . '/marker';
    $tasks = [];

    foreach (['0.3', '0.6'] as $seconds) {
        $tasks[] = $task = new Process(['sh', '-c', 'sleep "$1"; echo end >> "$2"', 'sh', $seconds, $marker]);
        $task->start();
    }

    $command = new GracefulScheduleWorkCommand;

    expect($command->getSubscribedSignals())->toBe([SIGTERM])
        ->and(File::exists($marker))->toBeFalse()
        ->and($command->handleSignal(SIGTERM))->toBe(0)
        ->and(File::get($marker))->toBe("end\nend\n")
        ->and(pcntl_waitpid(-1, $status, WNOHANG))->toBe(-1);
});

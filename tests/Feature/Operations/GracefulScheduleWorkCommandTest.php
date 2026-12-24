<?php

use App\Console\Commands\GracefulScheduleWorkCommand;
use Illuminate\Console\Signals;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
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

/**
 * Menjalankan `schedule:work` di dalam proses test ini, karena pcov tidak mengukur subproses.
 * Trap, loop, tugas, dan sinyalnya sungguhan; hanya `exit` yang diganti exception.
 *
 * $clock dipanggil setiap kali loop membaca jam. Nilai null berarti saatnya mengirim SIGTERM.
 *
 * @param  Closure(string $marker): ?string  $clock
 * @return string isi marker tepat saat command hendak keluar
 */
function runScheduleWorkUntilSigterm(string $workDir, Closure $clock): string
{
    File::put($workDir . '/artisan', <<<'PHP'
        <?php
        usleep(300_000);
        file_put_contents(__DIR__ . '/marker', "start\n", FILE_APPEND);
        sleep(1);
        file_put_contents(__DIR__ . '/marker', "end\n", FILE_APPEND);
        PHP);

    $readMarker = fn (): string => File::exists($workDir . '/marker') ? File::get($workDir . '/marker') : '';

    $command = new class($readMarker) extends GracefulScheduleWorkCommand
    {
        public ?string $markerAtExit = null;

        public function __construct(private readonly Closure $readMarker)
        {
            parent::__construct();
        }

        protected function terminate(): never
        {
            $this->markerAtExit = ($this->readMarker)();

            throw new RuntimeException('schedule:work berhenti');
        }
    };

    app(Kernel::class)->registerCommand($command);

    $originalBasePath = base_path();
    $deadline = microtime(true) + 15;
    $now = new DateTimeImmutable('2026-01-01 00:00:30');

    try {
        // Laravel tidak memasang trap sinyal saat unit test, dan `schedule:run` dijalankan dari base path.
        Signals::resolveAvailabilityUsing(fn (): bool => true);
        app()->setBasePath($workDir);

        Carbon::setTestNow(function () use ($clock, $readMarker, $deadline, &$now): DateTimeImmutable {
            if (microtime(true) > $deadline) {
                throw new LogicException('schedule:work tidak berhenti sebelum batas waktu.');
            }

            $next = $clock($readMarker());

            if ($next !== null) {
                return $now = new DateTimeImmutable($next);
            }

            // Tanpa handler terpasang, SIGTERM akan mematikan proses Pest.
            if (! is_callable(pcntl_signal_get_handler(SIGTERM))) {
                throw new LogicException('schedule:work tidak memasang handler SIGTERM.');
            }

            posix_kill(getmypid(), SIGTERM);

            return $now;
        });

        expect(fn () => Artisan::call('schedule:work'))->toThrow(RuntimeException::class, 'schedule:work berhenti');
    } finally {
        Carbon::setTestNow();
        app()->setBasePath($originalBasePath);
        Signals::resolveAvailabilityUsing(fn (): bool => false);
    }

    return $command->markerAtExit;
}

test('handler SIGTERM langsung menghentikan loop saat tidak ada tugas', function () {
    $handlerBefore = pcntl_signal_get_handler(SIGTERM);
    $reads = 0;

    $markerAtExit = runScheduleWorkUntilSigterm(
        $this->workDir,
        function () use (&$reads): ?string {
            return ++$reads > 5 ? null : '2026-01-01 00:00:30';
        },
    );

    expect($markerAtExit)->toBe('')
        ->and($reads)->toBe(6)
        ->and(pcntl_signal_get_handler(SIGTERM))->toBe($handlerBefore);
});

test('handler SIGTERM menunggu semua tugas yang masih berjalan sebelum keluar', function () {
    $markerAtExit = runScheduleWorkUntilSigterm(
        $this->workDir,
        fn (string $marker): ?string => match (substr_count($marker, 'start')) {
            0 => '2026-01-01 00:00:00',
            1 => '2026-01-01 00:01:00',
            default => null,
        },
    );

    expect(substr_count($markerAtExit, 'start'))->toBe(2)
        ->and(substr_count($markerAtExit, 'end'))->toBe(2)
        ->and(pcntl_waitpid(-1, $status, WNOHANG))->toBe(-1);
});

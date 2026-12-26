<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

uses()->group('operations');

const UPGRADE_SCRIPT_RELATIVE_PATH = 'scripts/ops/upgrade-onprem.sh';
const UPGRADE_RUNBOOK_RELATIVE_PATH = 'docs/operations/on-premise-upgrade-rollback.md';

function upgradeOnpremScriptPath(): string
{
    return base_path(UPGRADE_SCRIPT_RELATIVE_PATH);
}

function upgradeOnpremRunbookPath(): string
{
    return base_path(UPGRADE_RUNBOOK_RELATIVE_PATH);
}

function upgradeOnpremBashBinary(): ?string
{
    return (new ExecutableFinder)->find('bash');
}

test('script upgrade on-premise ada, executable, lolos bash -n, dan menolak argumen tidak valid', function () {
    $path = upgradeOnpremScriptPath();

    expect(File::exists($path))->toBeTrue()
        ->and(is_executable($path))->toBeTrue('Script tidak executable: ' . $path);

    $bash = upgradeOnpremBashBinary();

    if ($bash === null) {
        $this->markTestSkipped('bash tidak tersedia di environment ini.');
    }

    $syntax = new Process([$bash, '-n', $path]);
    $syntax->run();

    expect($syntax->getExitCode())->toBe(0, $syntax->getErrorOutput() . $syntax->getOutput());

    $help = new Process([$bash, $path, '--help']);
    $help->run();

    expect($help->getExitCode())->toBe(0)
        ->and($help->getOutput())->toContain('--to')
        ->and($help->getOutput())->toContain('--rollback-to')
        ->and($help->getOutput())->toContain('--env-file')
        ->and($help->getOutput())->toContain('--skip-backup')
        ->and($help->getOutput())->toContain('--allow-local')
        ->and($help->getOutput())->toContain('--with-assistant')
        ->and($help->getOutput())->toContain('--dry-run');

    $missing = new Process([$bash, $path]);
    $missing->run();

    expect($missing->getExitCode())->toBe(1)
        ->and($missing->getErrorOutput())->toContain('--to');

    $both = new Process([
        $bash,
        $path,
        '--to',
        'registry.example.com/erp/app:v1.0.0',
        '--rollback-to',
        'registry.example.com/erp/app:v0.9.0',
    ]);
    $both->run();

    expect($both->getExitCode())->toBe(1)
        ->and($both->getErrorOutput())->toContain('saling eksklusif');
});

test('script upgrade memuat validasi ketat, rolling zero-downtime, heartbeat, dan rollback non-destruktif', function () {
    $script = File::get(upgradeOnpremScriptPath());

    foreach ([
        'set -euo pipefail',
        'umask 077',
        '--to',
        '--rollback-to',
        '--env-file',
        '--skip-backup',
        '--allow-local',
        '--with-assistant',
        '--dry-run',
        '-h|--help',
        'export ERP_ENV_FILE="$ENV_FILE"',
        '^[a-zA-Z0-9][a-zA-Z0-9._/:@-]{0,254}$',
        '*..*',
        'APP_ENV',
        'APP_DEBUG',
        'RUN_MIGRATIONS',
        'CHANGE_ME',
        'BACKUP_ARCHIVE_PASSWORD',
        'docker inspect --format \'{{.Config.Image}}\'',
        'last-upgrade-prev-image',
        'chmod 600',
        'trap \'on_error $?\' ERR',
        'on_error',
        '--rollback-to',
        '--skip-backup',
        'scripts/ops/backup-restore-drill.sh',
        'compose_target()',
        'APP_IMAGE="$TARGET_IMAGE" docker compose',
        'compose ps --services --status running',
        'assistant-queue',
        '--profile assistant',
        'backup:run --only-db --no-interaction',
        'migrate --force --no-interaction',
        'up -d --no-deps --wait --wait-timeout 180 app-1',
        'nginx -s reload',
        'up -d --no-deps --wait --wait-timeout 180 app-2',
        'up -d --no-deps --wait --wait-timeout 120 queue scheduler',
        '--profile assistant up -d --no-deps --wait --wait-timeout 120 assistant-queue',
        'health:queue-check-heartbeat',
        'erp:doctor --json',
        'doctor_check_is_ok queue_heartbeat',
        'health:schedule-check-heartbeat',
        'erp:doctor --strict',
        'curl -sf http://127.0.0.1/up',
        'file_get_contents("http://127.0.0.1/up")',
        'APP_IMAGE=',
        'mktemp "${ENV_FILE}.XXXXXX"',
        'mv "$tmp_env" "$ENV_FILE"',
        'PREV_IMAGE',
        'TARGET_IMAGE',
        'CONTAINERS_UPDATED=0',
        'APP_IMAGE_PERSISTED=0',
        'CONTAINERS_UPDATED=1',
        'APP_IMAGE_PERSISTED=1',
        'SPLIT-BRAIN WARNING',
    ] as $needle) {
        expect($script)->toContain($needle);
    }

    expect($script)->toContain("log \"Rolling recreate app-1...\"\nCONTAINERS_UPDATED=1\ncompose_target up -d --no-deps --wait --wait-timeout 180 app-1")
        ->and(substr_count($script, 'nginx -s reload'))->toBeGreaterThanOrEqual(2);

    foreach ([
        'optimize:clear',
        'migrate:fresh',
        'DatabaseSeeder',
        '--seed',
        'set -x',
        'cat "$ENV_FILE"',
        'migrate:rollback',
    ] as $forbidden) {
        expect($script)->not->toContain($forbidden);
    }
});

test('script upgrade menjaga urutan backup, pull, migrasi, rolling app-1/app-2, worker, heartbeat, doctor, dan persist APP_IMAGE', function () {
    $script = File::get(upgradeOnpremScriptPath());

    $positions = [];

    foreach ([
        'backup' => 'backup:run --only-db --no-interaction',
        'pull' => 'compose_target pull app-1',
        'migrate' => 'artisan migrate --force --no-interaction',
        'app1' => 'up -d --no-deps --wait --wait-timeout 180 app-1',
        'app2' => 'up -d --no-deps --wait --wait-timeout 180 app-2',
        'workers' => 'up -d --no-deps --wait --wait-timeout 120 queue scheduler',
        'queue_heartbeat' => 'health:queue-check-heartbeat',
        'scheduler_heartbeat' => 'health:schedule-check-heartbeat',
        'doctor' => 'erp:doctor --strict',
        'persist' => 'mv "$tmp_env" "$ENV_FILE"',
    ] as $label => $needle) {
        $position = strpos($script, $needle);

        expect($position)->not->toBeFalse("Token tidak ditemukan: {$needle}");
        $positions[$label] = $position;
    }

    expect($positions['backup'])->toBeLessThan($positions['pull'])
        ->and($positions['pull'])->toBeLessThan($positions['migrate'])
        ->and($positions['migrate'])->toBeLessThan($positions['app1'])
        ->and($positions['app1'])->toBeLessThan($positions['app2'])
        ->and($positions['app2'])->toBeLessThan($positions['workers'])
        ->and($positions['workers'])->toBeLessThan($positions['queue_heartbeat'])
        ->and($positions['queue_heartbeat'])->toBeLessThan($positions['scheduler_heartbeat'])
        ->and($positions['scheduler_heartbeat'])->toBeLessThan($positions['doctor'])
        ->and($positions['doctor'])->toBeLessThan($positions['persist']);
});

test('script upgrade mencetak SPLIT-BRAIN WARNING dan tidak menimpa APP_IMAGE saat erp:doctor --strict gagal setelah recreate', function () {
    $bash = upgradeOnpremBashBinary();

    if ($bash === null) {
        $this->markTestSkipped('bash tidak tersedia di environment ini.');
    }

    $tmp = sys_get_temp_dir() . '/erp-upgrade-split-brain-' . bin2hex(random_bytes(6));
    File::makeDirectory($tmp . '/bin', 0755, true);
    File::makeDirectory($tmp . '/state', 0700, true);

    $envPath = $tmp . '/production.env';
    $prevImage = 'registry.example.com/erp/app:v1.0.0';
    $targetImage = 'registry.example.com/erp/app:v2.0.0';

    File::put($envPath, implode("\n", [
        'APP_ENV=production',
        'APP_DEBUG=false',
        'RUN_MIGRATIONS=false',
        'DB_DATABASE=erp_test',
        'DB_USERNAME=erp_user',
        'DB_PASSWORD=strong-db-password-123',
        'DB_ROOT_PASSWORD=strong-root-password-123',
        'REDIS_PASSWORD=strong-redis-password-123',
        'AWS_ACCESS_KEY_ID=access-key-id',
        'AWS_SECRET_ACCESS_KEY=strong-secret-key-123',
        'APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
        'APP_IMAGE=' . $prevImage,
        '',
    ]));
    chmod($envPath, 0600);

    $stub = <<<'BASH'
#!/usr/bin/env bash
case " $* " in
  *" erp:doctor --strict "*)
    echo 'doctor strict failed' >&2
    exit 1
    ;;
  *" erp:doctor --json "*)
    printf '{\n  "code": "queue_heartbeat",\n  "status": "ok"\n}\n'
    exit 0
    ;;
  *" image inspect "*)
    exit 0
    ;;
  *)
    exit 0
    ;;
esac
BASH;

    $stubPath = $tmp . '/bin/docker';
    File::put($stubPath, $stub);
    chmod($stubPath, 0755);

    try {
        $process = new Process(
            [$bash, upgradeOnpremScriptPath(), '--to', $targetImage, '--env-file', $envPath, '--skip-backup', '--allow-local'],
            base_path(),
            [
                'PATH' => $tmp . '/bin' . PATH_SEPARATOR . (string) getenv('PATH'),
                'XDG_STATE_HOME' => $tmp . '/state',
            ],
        );
        $process->run();

        expect($process->getExitCode())->toBe(1)
            ->and($process->getErrorOutput())->toContain('SPLIT-BRAIN WARNING')
            ->and($process->getErrorOutput())->toContain($targetImage)
            ->and($process->getErrorOutput())->toContain($prevImage)
            ->and($process->getErrorOutput())->toContain('--rollback-to "' . $prevImage . '"')
            ->and($process->getErrorOutput())->toContain('APP_IMAGE');

        $envContents = File::get($envPath);

        expect($envContents)->toContain('APP_IMAGE=' . $prevImage)
            ->and($envContents)->not->toContain('APP_IMAGE=' . $targetImage);
    } finally {
        File::deleteDirectory($tmp);
    }
});

test('script upgrade mencetak INFO tanpa SPLIT-BRAIN WARNING saat rollback gagal pasca-abort', function () {
    $bash = upgradeOnpremBashBinary();

    if ($bash === null) {
        $this->markTestSkipped('bash tidak tersedia di environment ini.');
    }

    $tmp = sys_get_temp_dir() . '/erp-upgrade-rollback-abort-' . bin2hex(random_bytes(6));
    File::makeDirectory($tmp . '/bin', 0755, true);
    File::makeDirectory($tmp . '/state', 0700, true);

    $envPath = $tmp . '/production.env';
    $prevRunningImage = 'registry.example.com/erp/app:v2.0.0';
    $rollbackImage = 'registry.example.com/erp/app:v1.0.0';

    File::put($envPath, implode("\n", [
        'APP_ENV=production',
        'APP_DEBUG=false',
        'RUN_MIGRATIONS=false',
        'DB_DATABASE=erp_test',
        'DB_USERNAME=erp_user',
        'DB_PASSWORD=strong-db-password-123',
        'DB_ROOT_PASSWORD=strong-root-password-123',
        'REDIS_PASSWORD=strong-redis-password-123',
        'AWS_ACCESS_KEY_ID=access-key-id',
        'AWS_SECRET_ACCESS_KEY=strong-secret-key-123',
        'APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
        'APP_IMAGE=' . $rollbackImage,
        '',
    ]));
    chmod($envPath, 0600);

    $stub = <<<'BASH'
#!/usr/bin/env bash
case " $* " in
  *" image inspect "*)
    exit 0
    ;;
  *" ps -q app-1 "*)
    echo 'container-app-1'
    exit 0
    ;;
  *" inspect "*)
    echo 'registry.example.com/erp/app:v2.0.0'
    exit 0
    ;;
  *" erp:doctor --strict "*)
    echo 'doctor strict failed' >&2
    exit 1
    ;;
  *" erp:doctor --json "*)
    printf '{\n  "code": "queue_heartbeat",\n  "status": "ok"\n}\n'
    exit 0
    ;;
  *)
    exit 0
    ;;
esac
BASH;

    $stubPath = $tmp . '/bin/docker';
    File::put($stubPath, $stub);
    chmod($stubPath, 0755);

    try {
        $process = new Process(
            [
                $bash,
                upgradeOnpremScriptPath(),
                '--rollback-to',
                $rollbackImage,
                '--env-file',
                $envPath,
                '--skip-backup',
                '--allow-local',
            ],
            base_path(),
            [
                'PATH' => $tmp . '/bin' . PATH_SEPARATOR . (string) getenv('PATH'),
                'XDG_STATE_HOME' => $tmp . '/state',
            ],
        );
        $process->run();

        $errorOutput = $process->getErrorOutput();

        expect($process->getExitCode())->toBe(1)
            ->and($errorOutput)->toContain('INFO:')
            ->and($errorOutput)->not->toContain('SPLIT-BRAIN WARNING')
            ->and($errorOutput)->toContain('APP_IMAGE')
            ->and($errorOutput)->toContain('sudah cocok')
            ->and($errorOutput)->toContain($rollbackImage)
            ->and($errorOutput)->toContain('langkah "doctor"')
            ->and($errorOutput)->not->toContain('--rollback-to "' . $rollbackImage . '"');

        $envContents = File::get($envPath);

        expect($envContents)->toContain('APP_IMAGE=' . $rollbackImage)
            ->and($envContents)->not->toContain('APP_IMAGE=' . $prevRunningImage);
    } finally {
        File::deleteDirectory($tmp);
    }
});

test('script upgrade mencetak SPLIT-BRAIN WARNING dengan APP_IMAGE aktual saat doctor gagal', function () {
    $bash = upgradeOnpremBashBinary();

    if ($bash === null) {
        $this->markTestSkipped('bash tidak tersedia di environment ini.');
    }

    $tmp = sys_get_temp_dir() . '/erp-upgrade-true-split-brain-' . bin2hex(random_bytes(6));
    File::makeDirectory($tmp . '/bin', 0755, true);
    File::makeDirectory($tmp . '/state', 0700, true);

    $envPath = $tmp . '/production.env';
    $prevImage = 'registry.example.com/erp/app:v1.0.0';
    $targetImage = 'registry.example.com/erp/app:v2.0.0';

    File::put($envPath, implode("\n", [
        'APP_ENV=production',
        'APP_DEBUG=false',
        'RUN_MIGRATIONS=false',
        'DB_DATABASE=erp_test',
        'DB_USERNAME=erp_user',
        'DB_PASSWORD=strong-db-password-123',
        'DB_ROOT_PASSWORD=strong-root-password-123',
        'REDIS_PASSWORD=strong-redis-password-123',
        'AWS_ACCESS_KEY_ID=access-key-id',
        'AWS_SECRET_ACCESS_KEY=strong-secret-key-123',
        'APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
        'APP_IMAGE=' . $prevImage,
        '',
    ]));
    chmod($envPath, 0600);

    $stub = <<<'BASH'
#!/usr/bin/env bash
case " $* " in
  *" image inspect "*)
    exit 0
    ;;
  *" ps -q app-1 "*)
    echo 'container-app-1'
    exit 0
    ;;
  *" inspect "*)
    echo 'registry.example.com/erp/app:v1.0.0'
    exit 0
    ;;
  *" erp:doctor --strict "*)
    echo 'doctor strict failed' >&2
    exit 1
    ;;
  *" erp:doctor --json "*)
    printf '{\n  "code": "queue_heartbeat",\n  "status": "ok"\n}\n'
    exit 0
    ;;
  *)
    exit 0
    ;;
esac
BASH;

    $stubPath = $tmp . '/bin/docker';
    File::put($stubPath, $stub);
    chmod($stubPath, 0755);

    try {
        $process = new Process(
            [
                $bash,
                upgradeOnpremScriptPath(),
                '--to',
                $targetImage,
                '--env-file',
                $envPath,
                '--skip-backup',
                '--allow-local',
            ],
            base_path(),
            [
                'PATH' => $tmp . '/bin' . PATH_SEPARATOR . (string) getenv('PATH'),
                'XDG_STATE_HOME' => $tmp . '/state',
            ],
        );
        $process->run();

        $errorOutput = $process->getErrorOutput();

        expect($process->getExitCode())->toBe(1)
            ->and($errorOutput)->toContain('SPLIT-BRAIN WARNING')
            ->and($errorOutput)->toContain('langkah "doctor"')
            ->and($errorOutput)->toContain('APP_IMAGE')
            ->and($errorOutput)->toContain('masih bernilai "' . $prevImage . '"')
            ->and($errorOutput)->toContain('PREV_IMAGE="' . $prevImage . '"')
            ->and($errorOutput)->toContain($targetImage)
            ->and($errorOutput)->toContain('--rollback-to "' . $prevImage . '"');

        $envContents = File::get($envPath);

        expect($envContents)->toContain('APP_IMAGE=' . $prevImage)
            ->and($envContents)->not->toContain('APP_IMAGE=' . $targetImage);
    } finally {
        File::deleteDirectory($tmp);
    }
});

test('opsi --with-assistant memaksa langkah assistant-queue di dry-run dan mode nyata serta mencetak petunjuk bila profil tidak aktif', function () {
    $bash = upgradeOnpremBashBinary();

    if ($bash === null) {
        $this->markTestSkipped('bash tidak tersedia di environment ini.');
    }

    $tmp = sys_get_temp_dir() . '/erp-upgrade-with-assistant-' . bin2hex(random_bytes(6));
    File::makeDirectory($tmp . '/bin', 0755, true);
    File::makeDirectory($tmp . '/state', 0700, true);

    $envPath = $tmp . '/production.env';
    $prevImage = 'registry.example.com/erp/app:v1.0.0';
    $targetImage = 'registry.example.com/erp/app:v2.0.0';
    $callsLog = $tmp . '/docker-calls.log';

    File::put($envPath, implode("\n", [
        'APP_ENV=production',
        'APP_DEBUG=false',
        'RUN_MIGRATIONS=false',
        'DB_DATABASE=erp_test',
        'DB_USERNAME=erp_user',
        'DB_PASSWORD=strong-db-password-123',
        'DB_ROOT_PASSWORD=strong-root-password-123',
        'REDIS_PASSWORD=strong-redis-password-123',
        'AWS_ACCESS_KEY_ID=access-key-id',
        'AWS_SECRET_ACCESS_KEY=strong-secret-key-123',
        'APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
        'APP_IMAGE=' . $prevImage,
        '',
    ]));
    chmod($envPath, 0600);

    $stub = <<<'BASH'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "${DOCKER_CALLS_LOG:?}"
case " $* " in
  *" erp:doctor --json "*)
    printf '{\n  "code": "queue_heartbeat",\n  "status": "ok"\n}\n'
    exit 0
    ;;
  *" ps -q app-1 "*)
    echo 'container-app-1'
    exit 0
    ;;
  *" inspect "*)
    exit 0
    ;;
  *)
    exit 0
    ;;
esac
BASH;

    $stubPath = $tmp . '/bin/docker';
    File::put($stubPath, $stub);
    chmod($stubPath, 0755);

    $run = function (array $extraArgs) use ($bash, $envPath, $targetImage, $tmp, $callsLog) {
        $process = new Process(
            array_merge(
                [$bash, upgradeOnpremScriptPath(), '--to', $targetImage, '--env-file', $envPath, '--skip-backup', '--allow-local'],
                $extraArgs,
            ),
            base_path(),
            [
                'PATH' => $tmp . '/bin' . PATH_SEPARATOR . (string) getenv('PATH'),
                'XDG_STATE_HOME' => $tmp . '/state',
                'DOCKER_CALLS_LOG' => $callsLog,
            ],
        );
        $process->run();

        return $process;
    };

    try {
        $dryDefault = $run(['--dry-run']);
        expect($dryDefault->getExitCode())->toBe(0, $dryDefault->getErrorOutput())
            ->and($dryDefault->getOutput())->toContain('[dry-run] HAS_ASSISTANT: 0')
            ->and($dryDefault->getOutput())->toContain('11. Worker asisten: dilewati');

        $dryForced = $run(['--dry-run', '--with-assistant']);
        expect($dryForced->getExitCode())->toBe(0, $dryForced->getErrorOutput())
            ->and($dryForced->getOutput())->toContain('[dry-run] HAS_ASSISTANT: 1')
            ->and($dryForced->getOutput())->toContain('11. Worker asisten: compose_target --profile assistant up -d --no-deps --wait --wait-timeout 120 assistant-queue');

        File::delete($callsLog);
        $realDefault = $run([]);
        $defaultCalls = File::exists($callsLog) ? File::get($callsLog) : '';
        expect($realDefault->getExitCode())->toBe(0, $realDefault->getErrorOutput())
            ->and($realDefault->getOutput())->toContain('--with-assistant')
            ->and($realDefault->getOutput())->toContain("'llm'")
            ->and($defaultCalls)->not->toContain('--profile assistant up -d');

        File::put($envPath, str_replace('APP_IMAGE=' . $targetImage, 'APP_IMAGE=' . $prevImage, File::get($envPath)));
        File::delete($callsLog);
        $realForced = $run(['--with-assistant']);
        $forcedCalls = File::exists($callsLog) ? File::get($callsLog) : '';
        expect($realForced->getExitCode())->toBe(0, $realForced->getErrorOutput())
            ->and($forcedCalls)->toContain('--profile assistant up -d --no-deps --wait --wait-timeout 120 assistant-queue');
    } finally {
        File::deleteDirectory($tmp);
    }
});

test('checklist pilot go-live mendokumentasikan catatan operasional dan split-brain warning', function () {
    $path = base_path('docs/operations/pilot-go-live-checklist.md');

    expect(File::exists($path))->toBeTrue();

    $contents = File::get($path);

    foreach ([
        'system-health:run',
        'https://',
        '11/12',
        'HTTPS_PORT',
        '`CREATE`/`DROP`',
        'ERROR 1044',
        'SPLIT-BRAIN WARNING',
        '--rollback-to',
        'APP_IMAGE',
        'PREV_IMAGE',
    ] as $needle) {
        expect($contents)->toContain($needle);
    }

    foreach (['g' . 'media', 'dok' . 'fin', 'dok' . 'pos'] as $brand) {
        expect(stripos($contents, $brand))->toBeFalse("Forbidden brand string found: {$brand}");
    }
});

test('script upgrade netral tanpa hardcode brand perusahaan', function () {
    $script = File::get(upgradeOnpremScriptPath());

    foreach (['g' . 'media', 'dok' . 'fin', 'dok' . 'pos'] as $brand) {
        expect(stripos($script, $brand))->toBeFalse("Forbidden brand string found: {$brand}");
    }
});

test('runbook upgrade/rollback lengkap, netral, tautan valid, dan perintah artisan terdaftar', function () {
    $path = upgradeOnpremRunbookPath();

    expect(File::exists($path))->toBeTrue();

    $contents = File::get($path);

    foreach ([
        'scripts/ops/upgrade-onprem.sh',
        '--to',
        '--rollback-to',
        '--env-file',
        '--skip-backup',
        '--allow-local',
        '--with-assistant',
        '--dry-run',
        'APP_IMAGE',
        'PREV_IMAGE',
        'last-upgrade-prev-image',
        'nginx -s reload',
        'upstream',
        'backup:run --only-db --no-interaction',
        'migrate --force --no-interaction',
        'health:queue-check-heartbeat',
        'health:schedule-check-heartbeat',
        'erp:doctor --strict',
        'optimize:clear',
        'start-container.sh',
        'scripts/ops/backup-restore-drill.sh',
        'assistant-queue',
        '--profile assistant',
        'APP_ENV',
        'APP_DEBUG',
        'RUN_MIGRATIONS',
        'BACKUP_ARCHIVE_PASSWORD',
        'rollback',
        'skema database',
        'erp.example.com',
    ] as $needle) {
        expect($contents)->toContain($needle);
    }

    foreach (['g' . 'media', 'dok' . 'fin', 'dok' . 'pos'] as $brand) {
        expect(stripos($contents, $brand))->toBeFalse("Forbidden brand string found: {$brand}");
    }

    preg_match_all('/(?<!!)\[[^\]]*\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', $contents, $matches);

    $base = dirname($path);
    $missing = [];

    foreach (array_unique($matches[1]) as $target) {
        if (preg_match('~^(https?:|mailto:|#)~i', $target) === 1) {
            continue;
        }

        $relative = rawurldecode((string) parse_url($target, PHP_URL_PATH));

        if ($relative === '') {
            continue;
        }

        if (! File::exists($base . DIRECTORY_SEPARATOR . $relative)) {
            $missing[] = $target;
        }
    }

    expect($missing)->toBe([]);

    preg_match_all('/php artisan ([a-z][a-z0-9:_-]*)/i', $contents, $commands);

    foreach (array_unique($commands[1]) as $command) {
        expect(Artisan::all())->toHaveKey($command);
    }
});

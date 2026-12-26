<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

uses()->group('operations');

const PRE_UPGRADE_CHECK_SCRIPT_RELATIVE_PATH = 'scripts/ops/pre-upgrade-check.sh';

function preUpgradeCheckScriptPath(): string
{
    return base_path(PRE_UPGRADE_CHECK_SCRIPT_RELATIVE_PATH);
}

function preUpgradeCheckBashBinary(): ?string
{
    return (new ExecutableFinder)->find('bash');
}

function preUpgradeCheckRunScript(array $args, array $env = []): Process
{
    $bash = preUpgradeCheckBashBinary() ?? 'bash';
    $process = new Process(array_merge([$bash, preUpgradeCheckScriptPath()], $args), base_path(), $env);
    $process->setTimeout(30);
    $process->run();

    return $process;
}

/**
 * @return array{binDir: string, marker: string}
 */
function preUpgradeCheckCreateDockerTrap(): array
{
    $tmp = sys_get_temp_dir() . '/erp-pre-upgrade-trap-' . bin2hex(random_bytes(6));
    File::makeDirectory($tmp . '/bin', 0755, true);

    $marker = $tmp . '/docker-called';
    $stubPath = $tmp . '/bin/docker';
    File::put($stubPath, "#!/usr/bin/env bash\nprintf 'called' >> '" . $marker . "'\nexit 99\n");
    chmod($stubPath, 0755);

    return ['binDir' => $tmp . '/bin', 'marker' => $marker, 'root' => $tmp];
}

function preUpgradeCheckStripComments(string $script): string
{
    $lines = preg_split('/\R/', $script) ?: [];
    $kept = array_filter($lines, fn (string $line): bool => preg_match('/^\s*#/', $line) !== 1);

    return implode("\n", $kept);
}

test('pre-upgrade script ada, executable, dan lolos bash -n', function () {
    $path = preUpgradeCheckScriptPath();

    expect(File::exists($path))->toBeTrue()
        ->and(is_executable($path))->toBeTrue('Script tidak executable: ' . $path);

    $bash = preUpgradeCheckBashBinary();
    if ($bash === null) {
        $this->markTestSkipped('bash tidak tersedia di environment ini.');
    }

    $syntax = new Process([$bash, '-n', $path]);
    $syntax->run();

    expect($syntax->getExitCode())->toBe(0, $syntax->getErrorOutput() . $syntax->getOutput());
});

test('opsi --help exit 0 tanpa docker, menyatakan read-only, tanpa rahasia, dan mendokumentasikan exit code', function () {
    $trap = preUpgradeCheckCreateDockerTrap();

    try {
        $process = preUpgradeCheckRunScript(['--help'], [
            'PATH' => $trap['binDir'] . PATH_SEPARATOR . (string) getenv('PATH'),
        ]);

        expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
            ->and(File::exists($trap['marker']))->toBeFalse('Mode --help tidak boleh memanggil docker.');

        $out = $process->getOutput();
        foreach ([
            'read-only',
            '--env-file',
            '--root',
            '--output',
            '--force-output',
            '--dry-run',
            '--self-test',
            '--help',
            '600',
            'email',
            'rahasia',
            '[WARN]',
        ] as $needle) {
            expect($out)->toContain($needle);
        }

        expect($out)->toContain('0')
            ->and($out)->toContain('1')
            ->and($out)->toContain('2')
            ->and($out)->toMatch('/exit\s+code|kode\s+exit|Exit codes/i');
    } finally {
        File::deleteDirectory($trap['root']);
    }
});

test('opsi --self-test exit 0 tanpa docker dan tanpa env produksi', function () {
    $trap = preUpgradeCheckCreateDockerTrap();

    try {
        $process = preUpgradeCheckRunScript(['--self-test'], [
            'PATH' => $trap['binDir'] . PATH_SEPARATOR . (string) getenv('PATH'),
        ]);

        expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
            ->and(File::exists($trap['marker']))->toBeFalse('Mode --self-test tidak boleh memanggil docker.');
    } finally {
        File::deleteDirectory($trap['root']);
    }
});

test('opsi --dry-run memvalidasi argumen dan mencetak rencana tanpa docker, tanpa membaca env, dan tanpa menulis output', function () {
    $trap = preUpgradeCheckCreateDockerTrap();

    try {
        $envPath = $trap['root'] . '/synthetic.env';
        $secretSentinel = 'super-secret-value-that-must-never-be-printed-98765';
        File::put($envPath, implode("\n", [
            'APP_IMAGE=registry.example.com/erp/app:v3.8.0',
            'APP_KEY=' . $secretSentinel,
            'DB_PASSWORD=' . $secretSentinel,
            '',
        ]));

        $outputPath = $trap['root'] . '/report.txt';
        $missingEnv = $trap['root'] . '/does-not-exist.env';

        $process = preUpgradeCheckRunScript([
            '--dry-run',
            '--root', $trap['root'],
            '--env-file', $missingEnv,
            '--output', $outputPath,
        ], [
            'PATH' => $trap['binDir'] . PATH_SEPARATOR . (string) getenv('PATH'),
        ]);

        expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
            ->and(File::exists($trap['marker']))->toBeFalse('Mode --dry-run tidak boleh memanggil docker.')
            ->and(File::exists($outputPath))->toBeFalse('Mode --dry-run tidak boleh menulis berkas --output.');

        $out = $process->getOutput();
        foreach ([$trap['root'], $missingEnv, 'app-1', 'app-2', 'docker-compose.prod.yml'] as $needle) {
            expect($out)->toContain($needle);
        }

        $synthetic = preUpgradeCheckRunScript([
            '--dry-run',
            '--root', $trap['root'],
            '--env-file', $envPath,
        ]);

        expect($synthetic->getExitCode())->toBe(0)
            ->and($synthetic->getOutput())->not->toContain($secretSentinel);
    } finally {
        File::deleteDirectory($trap['root']);
    }
});

test('argumen CLI tidak valid dan output sudah ada tanpa force ditolak dengan exit 2', function () {
    $tmp = sys_get_temp_dir() . '/erp-pre-upgrade-cli-' . bin2hex(random_bytes(6));
    File::makeDirectory($tmp, 0755, true);

    try {
        foreach ([
            ['--opsi-tidak-ada'],
            ['--env-file'],
            ['--root'],
            ['--output'],
            ['--output', $tmp . '/a.txt', '--output', $tmp . '/b.txt'],
            ['--force-output'],
        ] as $args) {
            $process = preUpgradeCheckRunScript($args);

            expect($process->getExitCode())->toBe(2, 'Args: ' . implode(' ', $args) . ' stderr: ' . $process->getErrorOutput());
        }

        $existing = $tmp . '/existing-report.txt';
        File::put($existing, 'konten lama');
        chmod($existing, 0644);

        $refused = preUpgradeCheckRunScript(['--dry-run', '--output', $existing, '--force-output']);
        expect($refused->getExitCode())->toBe(0);

        $refusedWithoutDryRun = preUpgradeCheckRunScript(['--output', $existing, '--root', $tmp]);
        expect($refusedWithoutDryRun->getExitCode())->toBe(2)
            ->and(File::get($existing))->toBe('konten lama');
    } finally {
        File::deleteDirectory($tmp);
    }
});

test('kontrak read-only dan sanitasi terjaga di baris kode script', function () {
    $script = File::get(preUpgradeCheckScriptPath());
    $code = preUpgradeCheckStripComments($script);

    expect($code)->toContain('set -euo pipefail')
        ->and($code)->toContain('compose() {')
        ->and($code)->toContain('config --quiet')
        ->and($code)->toContain('chmod 600')
        ->and($code)->toContain('docker inspect --format');

    foreach ([
        'migrate --force',
        'db:seed',
        'migrate:fresh',
        'migrate:rollback',
        'compose up',
        'up -d',
        'compose down',
        'restart',
        'pull',
        'backup:run',
        'nginx -s reload',
        'customer_down_payments',
        'customer_down_payment_allocations',
        'CustomerDownPayment::',
        'DB::table(\'customer_down_payments\')',
        'DB_PASSWORD',
        'APP_KEY',
        'AWS_SECRET_ACCESS_KEY',
        'BACKUP_ARCHIVE_PASSWORD',
        'set -x',
    ] as $forbidden) {
        expect($script)->not->toContain($forbidden, "Forbidden pattern ditemukan: {$forbidden}");
    }

    expect(preg_match_all('/compose\s+exec\s+(?!-T\b)/', $code))->toBe(0, 'Semua pemanggilan compose exec wajib memakai -T.');
    expect(preg_match_all('/compose\s+config(?! --quiet)/', $code))->toBe(0);

    preg_match_all('/\benv_value\s+([A-Za-z0-9_]+)/', $code, $envCalls);
    foreach ($envCalls[1] as $key) {
        expect($key)->toBe('APP_IMAGE');
    }

    foreach (['g' . 'media', 'dok' . 'fin', 'dok' . 'pos'] as $brand) {
        expect(stripos($script, $brand))->toBeFalse("Forbidden brand string found: {$brand}");
    }
});

/**
 * @return array{root: string, envFile: string, env: array<string, string>}
 */
function preUpgradeCheckStubbedStack(string $stubMode = 'ok'): array
{
    $tmp = sys_get_temp_dir() . '/erp-pre-upgrade-stub-' . bin2hex(random_bytes(6));
    File::makeDirectory($tmp . '/bin', 0755, true);
    File::makeDirectory($tmp . '/docker/compose', 0755, true);
    File::put($tmp . '/docker/compose/docker-compose.prod.yml', "services:\n  app-1:\n    image: placeholder\n");
    $envFile = $tmp . '/prod.env';
    File::put($envFile, "APP_IMAGE=registry.example.com/erp/app:v3.8.0\n");

    $stub = <<<'BASH'
#!/usr/bin/env bash
mode="${STUB_MODE:-ok}"

while [ $# -gt 0 ]; do
  case "$1" in
    compose) shift ;;
    -f|--env-file) shift 2 ;;
    *) break ;;
  esac
done

cmd="${1:-}"
case "$cmd" in
  config)
    [ "$mode" = "bad_config" ] && exit 1
    exit 0
    ;;
  ps)
    if [ "$mode" = "no_app1" ]; then
      exit 0
    fi
    echo 'container-app-1'
    exit 0
    ;;
  inspect)
    case "$*" in
      *State.Running*) echo 'true' ;;
      *Config.Image*) echo 'registry.example.com/erp/app:v3.8.0' ;;
    esac
    exit 0
    ;;
  exec)
    service="$3"
    shift 3
    case "$*" in
      *tinker*)
        case "$*" in
          *migrations_count=*)
            if [ "$mode" = "db_down" ]; then
              printf 'SQLSTATE connection refused (raw error yang harus disaring)\n'
            else
              printf '[INFO] migrations_count=391 — jumlah migrasi terpasang pada tabel migrations\n'
            fi
            ;;
          *two_factor_confirmed_at*)
            printf '[WARN] Ada 1 akun dengan 2FA terkonfirmasi\n[INFO]   Email akun 2FA terkonfirmasi: operator@example.com\n'
            ;;
          *user.reset_two_factor*)
            printf '[WARN] Izin user.reset_two_factor belum ada di database\n'
            ;;
          *)
            printf '[INFO] kelompok lain ok untuk uji\n'
            ;;
        esac
        exit 0
        ;;
      *file_get_contents*)
        printf '200'
        exit 0
        ;;
    esac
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

    return [
        'root' => $tmp,
        'envFile' => $envFile,
        'env' => [
            'PATH' => $tmp . '/bin' . PATH_SEPARATOR . (string) getenv('PATH'),
            'STUB_MODE' => $stubMode,
        ],
    ];
}

test('mode laporan penuh dengan docker stub: exit 0 walau ada [WARN], ringkasan dihitung, dan --output mode 600', function () {
    $stack = preUpgradeCheckStubbedStack('ok');

    try {
        $outputPath = $stack['root'] . '/laporan.txt';
        $process = preUpgradeCheckRunScript([
            '--root', $stack['root'],
            '--env-file', $stack['envFile'],
            '--output', $outputPath,
        ], $stack['env']);

        expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
            ->and(File::exists($outputPath))->toBeTrue()
            ->and(sprintf('%o', fileperms($outputPath) & 0777))->toBe('600');

        $report = File::get($outputPath);
        expect($report)->toContain('Ringkasan: 2 peringatan,')
            ->and($report)->toContain('peringatan, ')
            ->and($report)->toContain('info — baca panduan yang dirujuk sebelum upgrade')
            ->and($report)->toContain('operator@example.com')
            ->and($report)->toContain('migrations_count=391')
            ->and($report)->toContain('HTTP /up pada app-2 merespons status 200')
            ->and($report)->not->toContain('SQLSTATE');

        chmod($outputPath, 0644);
        $refused = preUpgradeCheckRunScript(['--root', $stack['root'], '--output', $outputPath], $stack['env']);
        expect($refused->getExitCode())->toBe(2)
            ->and(sprintf('%o', fileperms($outputPath) & 0777))->toBe('644');

        $forced = preUpgradeCheckRunScript(['--root', $stack['root'], '--env-file', $stack['envFile'], '--output', $outputPath, '--force-output'], $stack['env']);
        expect($forced->getExitCode())->toBe(0, $forced->getErrorOutput())
            ->and(sprintf('%o', fileperms($outputPath) & 0777))->toBe('600');
    } finally {
        File::deleteDirectory($stack['root']);
    }
});

test('mode laporan penuh mengembalikan exit 1 bila konfigurasi compose invalid, app-1 berhenti, atau DB unreachable', function () {
    foreach (['bad_config', 'no_app1', 'db_down'] as $mode) {
        $stack = preUpgradeCheckStubbedStack($mode);
        try {
            $outputPath = $stack['root'] . '/laporan-gagal.txt';
            $process = preUpgradeCheckRunScript([
                '--root', $stack['root'],
                '--env-file', $stack['envFile'],
                '--output', $outputPath,
            ], $stack['env']);

            expect($process->getExitCode())->toBe(1, "Mode {$mode} harus exit 1: " . $process->getOutput())
                ->and(File::exists($outputPath))->toBeFalse('Berkas laporan tidak boleh ditulis bila pemeriksaan utama gagal.');
        } finally {
            File::deleteDirectory($stack['root']);
        }
    }
});

test('snippet PHP di dalam script lolos pemeriksaan sintaks php -l', function () {
    $script = File::get(preUpgradeCheckScriptPath());

    preg_match_all("/cat <<'PHP'\n(.*?)\nPHP/s", $script, $matches);

    expect(count($matches[1]))->toBeGreaterThanOrEqual(7, 'Snippet tinker PHP tidak ditemukan lengkap.');

    $tmp = sys_get_temp_dir() . '/erp-pre-upgrade-lint-' . bin2hex(random_bytes(6));
    File::makeDirectory($tmp, 0755, true);

    try {
        foreach ($matches[1] as $index => $snippet) {
            $file = $tmp . '/snippet-' . $index . '.php';
            File::put($file, "<?php\n" . $snippet);

            $lint = new Process([PHP_BINARY, '-l', $file]);
            $lint->run();

            expect($lint->getExitCode())->toBe(0, "Snippet {$index}: " . $lint->getErrorOutput() . $lint->getOutput());
        }
    } finally {
        File::deleteDirectory($tmp);
    }
});

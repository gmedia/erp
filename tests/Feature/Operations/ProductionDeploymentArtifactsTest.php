<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

uses()->group('operations');

const PRODUCTION_COMPOSE_RELATIVE_PATH = 'docker/compose/docker-compose.prod.yml';
const PRODUCTION_NGINX_RELATIVE_PATH = 'docker/compose/nginx-prod.conf';
const PRODUCTION_ENV_EXAMPLE_RELATIVE_PATH = '.env.production.example';
const PRODUCTION_INSTALL_DOC_RELATIVE_PATH = 'docs/operations/on-premise-production-install.md';
const DR_WORKFLOW_RELATIVE_PATH = '.github/workflows/dr-backup-restore.yml';
const PRODUCTION_BASE_DOCKERFILE_RELATIVE_PATH = 'docker/dist/base/Dockerfile';
const PRODUCTION_HTTP_DOCKERFILE_RELATIVE_PATH = 'docker/dist/http/Dockerfile';

/**
 * @return array<string, mixed>
 */
function productionDeploymentCompose(): array
{
    $path = base_path(PRODUCTION_COMPOSE_RELATIVE_PATH);

    expect(File::exists($path))->toBeTrue();

    $parsed = Yaml::parseFile($path);

    expect($parsed)->toBeArray()
        ->and($parsed['services'] ?? null)->toBeArray();

    return $parsed;
}

/**
 * @return array<string, string>
 */
function productionDeploymentEnvExample(): array
{
    $path = base_path(PRODUCTION_ENV_EXAMPLE_RELATIVE_PATH);

    expect(File::exists($path))->toBeTrue();

    $env = [];

    foreach (preg_split('/\R/', File::get($path)) ?: [] as $line) {
        if (preg_match('/^[A-Z0-9_]+=/', $line) !== 1) {
            continue;
        }

        [$key, $value] = explode('=', $line, 2);
        $env[$key] = $value;
    }

    return $env;
}

test('compose produksi mem-parse dan memuat seluruh service dengan image yang dipin', function () {
    $compose = productionDeploymentCompose();
    $services = $compose['services'];

    foreach (['app-1', 'app-2', 'nginx', 'queue', 'scheduler', 'assistant-queue', 'mariadb', 'valkey', 'minio'] as $service) {
        expect($services)->toHaveKey($service);
    }

    expect($services['assistant-queue']['profiles'] ?? null)->toBe(['assistant']);

    $appImage = '${APP_IMAGE:-ghcr.io/' . 'gmedia/erp/app:v3.10.2}';

    foreach (['app-1', 'app-2', 'queue', 'scheduler', 'assistant-queue'] as $appService) {
        expect($services[$appService]['image'] ?? null)->toBe($appImage, $appService);
    }

    expect($services['nginx']['image'] ?? null)->toBe('nginx:1.27-alpine')
        ->and($services['mariadb']['image'] ?? null)->toBe('mariadb:11.4')
        ->and($services['valkey']['image'] ?? null)->toBe('valkey/valkey:alpine')
        ->and($services['minio']['image'] ?? null)->toBe('pgsty/minio:RELEASE.2026-08-04T00-00-00Z');
});

test('compose produksi menegakkan invarian keamanan jaringan, migrasi, dan kredensial', function () {
    $compose = productionDeploymentCompose();
    $services = $compose['services'];
    $raw = File::get(base_path(PRODUCTION_COMPOSE_RELATIVE_PATH));

    $appServices = ['app-1', 'app-2', 'queue', 'scheduler', 'assistant-queue'];

    foreach ($appServices as $name) {
        expect($services[$name]['environment']['RUN_MIGRATIONS'] ?? null)
            ->toBe('false', "{$name} harus meng-hardcode RUN_MIGRATIONS false");
        expect(array_key_exists('ports', $services[$name]))->toBeFalse("{$name} tidak boleh mem-publish port");
    }

    expect(substr_count($raw, 'RUN_MIGRATIONS: "false"'))->toBe(count($appServices));

    foreach (['mariadb', 'valkey', 'minio'] as $statefulService) {
        expect(array_key_exists('ports', $services[$statefulService]))->toBeFalse("{$statefulService} tidak boleh mem-publish port");
    }

    $publishingServices = [];

    foreach ($services as $name => $service) {
        if (isset($service['ports']) && $service['ports'] !== []) {
            $publishingServices[] = $name;
        }
    }

    expect($publishingServices)->toBe(['nginx']);

    $nginxPorts = $services['nginx']['ports'];
    expect($nginxPorts)->not->toBeEmpty();

    foreach ($nginxPorts as $port) {
        $portString = is_array($port) ? (string) ($port['published'] ?? '') : (string) $port;

        expect($portString)->toMatch(
            '/^\$\{HOST_IP:-127\.0\.0\.1\}:\$\{(?:HTTP_PORT:-8080|HTTPS_PORT:-8443)\}:(?:80|443)$/'
        );
    }

    expect($raw)->not->toContain('MYSQL_ALLOW_EMPTY_PASSWORD')
        ->and($raw)->not->toContain('MYSQL_ROOT_HOST');

    $mariadbEnv = $services['mariadb']['environment'];
    expect($mariadbEnv['MARIADB_ROOT_PASSWORD'] ?? null)->toContain('${DB_ROOT_PASSWORD:?')
        ->and($mariadbEnv['MARIADB_PASSWORD'] ?? null)->toContain('${DB_PASSWORD:?');

    $valkeyCommand = $services['valkey']['command'] ?? '';
    $valkeyCommandString = is_array($valkeyCommand) ? implode(' ', $valkeyCommand) : (string) $valkeyCommand;

    expect($valkeyCommandString)->toContain('--requirepass')
        ->and($valkeyCommandString)->toContain('${REDIS_PASSWORD:?REDIS_PASSWORD is required}');

    foreach (['mariadb', 'valkey', 'minio', 'app-1', 'app-2', 'nginx'] as $healthcheckedService) {
        expect($services[$healthcheckedService]['healthcheck']['test'] ?? null)
            ->not->toBeEmpty("{$healthcheckedService} wajib memiliki healthcheck");
    }

    expect(implode(' ', (array) $services['app-1']['healthcheck']['test']))->toContain('http://127.0.0.1/up')
        ->and(implode(' ', (array) $services['app-2']['healthcheck']['test']))->toContain('http://127.0.0.1/up')
        ->and(implode(' ', (array) $services['nginx']['healthcheck']['test']))->toContain('/nginx-health');
});

test('storage/logs produksi berada di volume bersama yang bisa ditulis semua service aplikasi', function () {
    $compose = productionDeploymentCompose();

    expect($compose['volumes'] ?? [])->toHaveKey('app_logs');

    foreach (['app-1', 'app-2', 'queue', 'scheduler', 'assistant-queue'] as $name) {
        $service = $compose['services'][$name];

        expect($service['volumes'] ?? [])->toContain('app_logs:/var/www/html/storage/logs')
            ->and(array_key_exists('user', $service))->toBeFalse("{$name} harus memakai user yang sama agar laravel.log bisa ditulis");
    }

    $dockerfile = File::get(base_path(PRODUCTION_HTTP_DOCKERFILE_RELATIVE_PATH));

    expect($dockerfile)->toContain('ENV APPDIR=/var/www/html')
        ->and($dockerfile)->toContain('storage/logs')
        ->and($dockerfile)->not->toMatch('/^\s*USER\s/mi');
});

test('scheduler produksi menerima SIGTERM langsung dari docker stop', function () {
    $scheduler = productionDeploymentCompose()['services']['scheduler'];

    // Tanpa pembungkus shell: entrypoint meng-exec command ini sehingga PHP menerima sinyalnya,
    // lalu GracefulScheduleWorkCommand menunggu tugas berjalan selama stop_grace_period.
    expect($scheduler['command'] ?? null)->toBe('php artisan schedule:work')
        ->and($scheduler['stop_grace_period'] ?? null)->toBe('30s')
        ->and(File::get(base_path('docker/dist/scripts/start-container.sh')))->toMatch('/^exec "\$@"\s*$/m')
        ->and(File::get(base_path(PRODUCTION_BASE_DOCKERFILE_RELATIVE_PATH)))->toMatch('/docker-php-ext-install[^&]*\bpcntl\b/s');
});

test('assistant-queue produksi punya stop_grace_period di atas timeout job 120s', function () {
    $service = productionDeploymentCompose()['services']['assistant-queue'];

    expect($service['stop_grace_period'] ?? null)->toBe('130s')
        ->and($service['command'] ?? null)->toContain('--timeout=120');
});

test('image dasar produksi membangun gd dengan webp dan jpeg lalu memeriksanya setelah paket build dihapus', function () {
    $dockerfile = File::get(base_path(PRODUCTION_BASE_DOCKERFILE_RELATIVE_PATH));

    expect($dockerfile)->toContain('libwebp-dev')
        ->and($dockerfile)->toContain('libjpeg-turbo-dev')
        ->and($dockerfile)->toMatch('/docker-php-ext-configure gd --with-webp --with-jpeg\s+\\\\\s+&& docker-php-ext-install\b/')
        ->and($dockerfile)->toMatch('/apk del \$PHPIZE_DEPS.*gd_info\(\).*"WebP Support", "JPEG Support", "PNG Support".*exit\(1\)/s')
        ->and(File::get(base_path(PRODUCTION_HTTP_DOCKERFILE_RELATIVE_PATH)))->not->toContain('docker-php-ext-install');
});

test('konfigurasi nginx produksi aman dan tidak membocorkan upstream internal', function () {
    $path = base_path(PRODUCTION_NGINX_RELATIVE_PATH);

    expect(File::exists($path))->toBeTrue();

    $contents = File::get($path);

    foreach ([
        'upstream octane_app',
        'server app-1:80',
        'server app-2:80',
        'server_tokens off;',
        'proxy_hide_header X-Content-Type-Options;',
        'add_header X-Content-Type-Options "nosniff" always;',
        'add_header X-Frame-Options "DENY" always;',
        'add_header Referrer-Policy "strict-origin-when-cross-origin" always;',
        'location = /nginx-health',
        'return 200 "ok\n";',
        'client_max_body_size 64m;',
        'proxy_set_header Host $http_host;',
        'X-Forwarded-For',
        'X-Forwarded-Proto',
    ] as $needle) {
        expect($contents)->toContain($needle);
    }

    expect($contents)->not->toContain('X-Octane-Upstream')
        ->and($contents)->not->toMatch('/add_header\s+Content-Security-Policy/i');

    $hideHeaderAt = strpos($contents, 'proxy_hide_header X-Content-Type-Options;');
    $addHeaderAt = strpos($contents, 'add_header X-Content-Type-Options "nosniff" always;');

    expect($hideHeaderAt)->not->toBeFalse()
        ->and($addHeaderAt)->not->toBeFalse()
        ->and($hideHeaderAt)->toBeLessThan($addHeaderAt);
});

test('.env.production.example netral dan memuat konfigurasi produksi wajib', function () {
    $path = base_path(PRODUCTION_ENV_EXAMPLE_RELATIVE_PATH);

    expect(File::exists($path))->toBeTrue();

    $contents = File::get($path);
    $env = productionDeploymentEnvExample();

    expect($env['APP_ENV'] ?? null)->toBe('production')
        ->and($env['APP_DEBUG'] ?? null)->toBe('false')
        ->and($env['HOST_IP'] ?? null)->toBe('127.0.0.1')
        ->and($env['RUN_MIGRATIONS'] ?? null)->toBe('false')
        ->and($env['QUEUE_CONNECTION'] ?? null)->toBe('redis')
        ->and($env['SESSION_DRIVER'] ?? null)->toBe('redis')
        ->and($env['CACHE_STORE'] ?? null)->toBe('redis')
        ->and($env['EXPORT_DISK'] ?? null)->toBe('s3')
        ->and($env['OTEL_ENABLED'] ?? null)->toBe('false')
        ->and($env['BACKUP_ARCHIVE_PASSWORD'] ?? null)->toBe('CHANGE_ME_BACKUP_ENCRYPTION_KEY')
        ->and(array_key_exists('APP_KEY', $env))->toBeTrue()
        ->and($env['APP_KEY'])->toBe('');

    expect($contents)->toContain('erp.example.com')
        ->and($contents)->toContain('admin@example.com');

    foreach (['g' . 'media', 'dok' . 'fin', 'dok' . 'pos'] as $brand) {
        expect(stripos($contents, $brand))->toBeFalse("Forbidden brand string found: {$brand}");
    }
});

test('script ops lolos bash -n serta mematuhi aturan migrasi, seed, dan rahasia', function () {
    $installPath = base_path('scripts/ops/install-onprem.sh');
    $drillPath = base_path('scripts/ops/backup-restore-drill.sh');

    foreach ([$installPath, $drillPath] as $path) {
        expect(File::exists($path))->toBeTrue()
            ->and(is_executable($path))->toBeTrue("Script tidak executable: {$path}");
    }

    $bash = (new ExecutableFinder)->find('bash');

    if ($bash === null) {
        $this->markTestSkipped('bash tidak tersedia di environment ini.');
    }

    $process = new Process([$bash, '-n', $installPath, $drillPath]);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput());

    $drillHelp = new Process([$bash, $drillPath, '--help']);
    $drillHelp->run();

    expect($drillHelp->getExitCode())->toBe(0)
        ->and($drillHelp->getOutput())->toContain('--user')
        ->and($drillHelp->getOutput())->toContain('CREATE/DROP')
        ->and($drillHelp->getOutput())->toContain('ERROR 1044');

    $install = File::get($installPath);

    foreach ([
        'set -euo pipefail',
        'CHANGE_ME',
        'APP_DEBUG',
        'DB_PASSWORD',
        'REDIS_PASSWORD',
        'APP_KEY',
        'migrate --force',
        '--init-reference',
        '--env-file',
        'AWS_PRIVATE_BUCKET',
        'health:queue-check-heartbeat',
        'health:schedule-check-heartbeat',
        'backup:run --only-db',
        'PermissionSeeder',
        'MenuSeeder',
        'erp:bootstrap-company',
        'erp:doctor --strict',
        '/up',
    ] as $needle) {
        expect($install)->toContain($needle);
    }

    foreach (['migrate:fresh', 'DatabaseSeeder', '--seed', 'set -x'] as $forbidden) {
        expect($install)->not->toContain($forbidden);
    }

    expect($install)->not->toContain('cat "$ENV_FILE"');

    expect($install)
        ->toContain('for seeder in PermissionSeeder MenuSeeder PermissionPresetSeeder; do')
        ->not->toContain('CoaSeeder')
        ->toContain('php artisan erp:bootstrap-company');

    $drill = File::get($drillPath);

    foreach ([
        'set -euo pipefail',
        'MYSQL_PWD',
        'DRILL_ENC_PASS',
        'openssl enc -aes-256-cbc -pbkdf2 -iter 600000 -pass env:DRILL_ENC_PASS',
        '^[a-zA-Z0-9_]+$',
        'DRILL_DB',
        'DB_DATABASE',
        'erp_restore_drill',
        'chmod 700',
        'mktemp -d',
        'trap',
        'EXIT',
        'INT',
        'TERM',
        '--host',
        '--user',
        'CREATE/DROP',
        'ERROR 1044',
        'MYSQL_HOST',
        'information_schema.tables',
        'migrations',
    ] as $needle) {
        expect($drill)->toContain($needle);
    }

    foreach (['set -x', '7z', 'migrate:fresh', 'DatabaseSeeder'] as $forbidden) {
        expect($drill)->not->toContain($forbidden);
    }

    expect($drill)->not->toContain('-p$')
        ->and($drill)->not->toMatch('/\s-k\s/')
        ->and($drill)->toContain('DRILL_DB harus berbeda dari DB_DATABASE')
        ->and($drill)->toContain('validate_identifier "$DRILL_DB" "DRILL_DB"')
        ->and(substr_count($drill, 'db_shell mariadb --user="$DB_USER"'))->toBe(3)
        ->and(substr_count($drill, 'db_shell mariadb-dump --user="$DB_USER"'))->toBe(1);
});

test('image produksi dasar memasang klien MariaDB untuk backup:run', function () {
    $path = base_path(PRODUCTION_BASE_DOCKERFILE_RELATIVE_PATH);

    expect(File::exists($path))->toBeTrue();

    $contents = File::get($path);

    expect($contents)->toMatch('/apk add --no-cache.*\bmariadb-client\b/s');
});

test('installer produksi memprioritaskan AWS_PRIVATE_BUCKET dan menjalankan bootstrap kesiapan hari pertama', function () {
    $path = base_path('scripts/ops/install-onprem.sh');

    expect(File::exists($path))->toBeTrue();

    $install = File::get($path);
    $privateBucketAt = strpos($install, 'env_value AWS_PRIVATE_BUCKET');
    $fallbackBucketAt = strpos($install, 'PRIVATE_BUCKET="$(env_value AWS_BUCKET)"');
    $doctorAt = strpos($install, 'php artisan erp:doctor --strict');
    $queueBootstrapAt = strpos($install, 'bootstrap_queue_heartbeat');
    $backupBootstrapAt = strpos($install, 'php artisan backup:run --only-db --no-interaction');
    $systemHealthAt = strpos($install, 'php artisan system-health:run');
    preg_match_all('/^\s*bootstrap_system_health\s*$/m', $install, $systemHealthCalls, PREG_OFFSET_CAPTURE);
    $systemHealthCallAt = $systemHealthCalls[0][0][1] ?? false;

    expect($privateBucketAt)->not->toBeFalse()
        ->and($fallbackBucketAt)->not->toBeFalse()
        ->and($privateBucketAt)->toBeLessThan($fallbackBucketAt)
        ->and($queueBootstrapAt)->not->toBeFalse()
        ->and($backupBootstrapAt)->not->toBeFalse()
        ->and($systemHealthAt)->not->toBeFalse()
        ->and($systemHealthCallAt)->not->toBeFalse()
        ->and($doctorAt)->not->toBeFalse()
        ->and($queueBootstrapAt)->toBeLessThan($doctorAt)
        ->and($backupBootstrapAt)->toBeLessThan($doctorAt)
        ->and($backupBootstrapAt)->toBeLessThan($systemHealthAt)
        ->and($systemHealthAt)->toBeLessThan($doctorAt)
        ->and($systemHealthCallAt)->toBeLessThan($doctorAt)
        ->and($install)->toContain('health:queue-check-heartbeat')
        ->and($install)->toContain('health:schedule-check-heartbeat')
        ->and($install)->toContain('--env-file')
        ->and($install)->toContain('export ERP_ENV_FILE="$ENV_FILE"')
        ->and($install)->toContain('erp:doctor --json')
        ->and($install)->toContain('doctor_check_is_ok queue_heartbeat');

    $compose = File::get(base_path(PRODUCTION_COMPOSE_RELATIVE_PATH));

    expect($compose)->toContain('${ERP_ENV_FILE:-../../.env.production}');
});

test('dokumen instalasi produksi on-premise lengkap, netral, dan semua tautan valid', function () {
    $path = base_path(PRODUCTION_INSTALL_DOC_RELATIVE_PATH);

    expect(File::exists($path))->toBeTrue();

    $contents = File::get($path);

    foreach ([
        'install-onprem.sh',
        '--init-reference',
        'backup-restore-drill.sh',
        '--encrypt',
        'TLS',
        'X-Forwarded-Proto',
        'HOST_IP',
        'RUN_MIGRATIONS',
        'Upgrade Tanpa Downtime',
        'migrate --force',
        'APP_IMAGE',
        'erp.example.com',
        'system-health:run',
        'HTTPS_PORT',
        '`CREATE`/`DROP`',
        'ERROR 1044',
        '11/12',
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
});

test('workflow DR backup/restore terjadwal dan manual menjalankan drill terenkripsi terhadap MariaDB 11.4', function () {
    $path = base_path(DR_WORKFLOW_RELATIVE_PATH);

    expect(File::exists($path))->toBeTrue();

    $contents = File::get($path);

    foreach ([
        'workflow_dispatch',
        'schedule',
        "cron: '0 20 * * 0'",
        'mariadb:11.4',
        'scripts/ops/backup-restore-drill.sh',
        '--host 127.0.0.1',
        '--port 3306',
        '--database erp_dr_source',
        '--user root',
        '--drill-db erp_dr_drill',
        '--encrypt',
        'php artisan migrate --force',
        'information_schema.tables',
    ] as $needle) {
        expect($contents)->toContain($needle);
    }

    expect($contents)->not->toContain('--seed');

    $parsed = Yaml::parse($contents);

    expect($parsed)->toBeArray()
        ->and($parsed['name'] ?? null)->toBe('DR Backup & Restore Drill')
        ->and($parsed['permissions']['contents'] ?? null)->toBe('read')
        ->and($parsed['jobs']['dr-drill']['runs-on'] ?? null)->toBe('ubuntu-latest')
        ->and($parsed['jobs']['dr-drill']['timeout-minutes'] ?? null)->toBe(25)
        ->and($parsed['jobs']['dr-drill']['services']['mariadb']['image'] ?? null)->toBe('mariadb:11.4')
        ->and($parsed['jobs']['dr-drill']['services']['mariadb']['ports'] ?? null)->toBe(['3306:3306']);
});

test('semua action pada workflow DR dipin ke commit SHA 40 karakter', function () {
    $path = base_path(DR_WORKFLOW_RELATIVE_PATH);

    expect(File::exists($path))->toBeTrue();

    $contents = File::get($path);

    preg_match_all('/^\s*uses:\s*(\S+)/m', $contents, $matches);

    expect($matches[1])->not->toBeEmpty();

    foreach ($matches[1] as $action) {
        expect($action)->toMatch('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+@[0-9a-f]{40}$/');
    }
});

test('workflow DR netral tanpa hardcode brand perusahaan', function () {
    $path = base_path(DR_WORKFLOW_RELATIVE_PATH);

    expect(File::exists($path))->toBeTrue();

    $contents = File::get($path);

    foreach (['g' . 'media', 'dok' . 'fin', 'dok' . 'pos'] as $brand) {
        expect(stripos($contents, $brand))->toBeFalse("Forbidden brand string found: {$brand}");
    }
});

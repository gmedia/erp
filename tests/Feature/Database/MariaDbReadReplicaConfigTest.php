<?php

use Illuminate\Database\Connectors\MySqlConnector;
use Illuminate\Database\MariaDbConnection;
use Illuminate\Support\Facades\DB;

uses()->group('database');

/*
 * T5D-PR2 (#1282): konfigurasi opsional replika baca MariaDB.
 * Fokus: paritas single-host (default), resolusi read/write + sticky dari env,
 * dan pembuktian routing PDO pada Connection aktif. Tanpa menulis data bisnis.
 */

/**
 * Muat ulang config/database.php dengan override env sementara, lalu pulihkan.
 *
 * @param  array<string, string|null>  $overrides
 * @return array<string, mixed>
 */
function loadDatabaseConfigWithEnv(array $overrides): array
{
    $previous = [];

    foreach ($overrides as $key => $value) {
        $previous[$key] = [
            'env' => array_key_exists($key, $_ENV) ? $_ENV[$key] : null,
            'server' => array_key_exists($key, $_SERVER) ? $_SERVER[$key] : null,
            'hadEnv' => array_key_exists($key, $_ENV),
            'hadServer' => array_key_exists($key, $_SERVER),
        ];

        if ($value === null) {
            unset($_ENV[$key], $_SERVER[$key]);

            continue;
        }

        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    try {
        return require base_path('config/database.php');
    } finally {
        foreach ($previous as $key => $state) {
            if ($state['hadEnv']) {
                $_ENV[$key] = $state['env'];
            } else {
                unset($_ENV[$key]);
            }

            if ($state['hadServer']) {
                $_SERVER[$key] = $state['server'];
            } else {
                unset($_SERVER[$key]);
            }
        }
    }
}

/**
 * Connection MariaDB aktif dengan PDO tulis (koneksi aplikasi) dan PDO baca
 * terpisah (sesi/connection baru ke database testing).
 *
 * @return array{0: MariaDbConnection, 1: PDO, 2: PDO}
 */
function mariaDbReplicaConnection(): array
{
    $config = DB::connection()->getConfig();
    $writePdo = DB::connection()->getPdo();
    $readPdo = (new MySqlConnector)->connect($config);

    $connection = new MariaDbConnection(
        $writePdo,
        $config['database'],
        $config['prefix'] ?? '',
        array_merge($config, [
            'read' => ['host' => ['db-replica-1.internal']],
            'write' => ['host' => [$config['host']]],
            'sticky' => true,
        ]),
    );

    $connection->setReadPdo($readPdo);

    return [$connection, $writePdo, $readPdo];
}

/**
 * Nilai session variable `@replica_probe` dari connection yang dieksekusi.
 * Setiap PDO punya sesi sendiri, jadi nilai membuktikan PDO mana yang dipakai.
 */
function replicaProbe(MariaDbConnection $connection): int
{
    return (int) $connection->selectOne('SELECT @replica_probe AS v')->v;
}

test('tanpa DB_READ_HOST koneksi tetap single-host dan aman untuk config:cache', function (?string $readHost) {
    $config = loadDatabaseConfigWithEnv([
        'DB_READ_HOST' => $readHost,
        'DB_STICKY' => null,
    ]);

    foreach (['mariadb', 'mysql'] as $name) {
        $connection = $config['connections'][$name];
        $live = config("database.connections.{$name}");

        expect($connection['host'])->toBe($live['host'])
            ->and($connection)->not->toHaveKey('read')
            ->and($connection)->not->toHaveKey('write')
            ->and($connection)->not->toHaveKey('sticky');
    }

    $exported = var_export($config['connections']['mariadb'], true);
    $live = var_export(config('database.connections.mariadb'), true);

    expect($exported)->toBeString()
        ->and($exported)->not->toContain('Closure')
        ->and($live)->toBeString()
        ->and($live)->not->toContain('Closure');
})->with([
    'unset' => [null],
    'empty' => [''],
    'whitespace' => ['   '],
    'separators only' => [' , , '],
]);

test('DB_READ_HOST tunggal menghasilkan read/write split dengan sticky default true', function () {
    $config = loadDatabaseConfigWithEnv([
        'DB_READ_HOST' => 'db-replica-1.internal',
        'DB_STICKY' => null,
    ]);

    foreach (['mariadb', 'mysql'] as $name) {
        $connection = $config['connections'][$name];
        $live = config("database.connections.{$name}");

        expect($connection['read'])->toBe(['host' => ['db-replica-1.internal']])
            ->and($connection['write'])->toBe(['host' => [$live['host']]])
            ->and($connection['sticky'])->toBeTrue()
            ->and($connection['host'])->toBe($live['host'])
            ->and($connection['port'])->toBe($live['port'])
            ->and($connection['database'])->toBe($live['database'])
            ->and($connection['username'])->toBe($live['username'])
            ->and($connection['charset'])->toBe($live['charset']);
    }
});

test('DB_READ_HOST berdelimiter koma dipangkas dan entri kosong dibuang', function () {
    $config = loadDatabaseConfigWithEnv([
        'DB_READ_HOST' => ' db-replica-1.internal ,, db-replica-2.internal , ',
    ]);

    expect($config['connections']['mariadb']['read']['host'])
        ->toBe(['db-replica-1.internal', 'db-replica-2.internal']);
});

test('DB_STICKY=false mematikan sticky saat replika aktif', function () {
    $config = loadDatabaseConfigWithEnv([
        'DB_READ_HOST' => 'db-replica-1.internal',
        'DB_STICKY' => 'false',
    ]);

    expect($config['connections']['mariadb']['sticky'])->toBeFalse();
});

test('sticky mengarahkan baca sebelum tulis ke replika dan setelah tulis ke primary', function () {
    [$connection, $writePdo, $readPdo] = mariaDbReplicaConnection();

    expect($connection->getReadPdo())->toBe($readPdo)
        ->and(replicaProbe($connection))->toBe(0);

    $connection->statement('SET @replica_probe = 42');

    expect($connection->getReadPdo())->toBe($writePdo)
        ->and(replicaProbe($connection))->toBe(42);
});

test('transaction dan lockForUpdate memakai koneksi tulis walau replika aktif', function () {
    [$connection, $writePdo, $readPdo] = mariaDbReplicaConnection();

    $connection->statement('SET @replica_probe = 42');
    $connection->forgetRecordModificationState();

    expect($connection->getReadPdo())->toBe($readPdo);

    $connection->useWriteConnectionWhenReading();

    expect($connection->getReadPdo())->toBe($writePdo);

    $connection->useWriteConnectionWhenReading(false);

    expect($connection->getReadPdo())->toBe($readPdo);

    [$fresh] = mariaDbReplicaConnection();

    $fresh->statement('CREATE TEMPORARY TABLE _replica_lock_probe (id TINYINT PRIMARY KEY) ENGINE=InnoDB');
    $fresh->statement('INSERT INTO _replica_lock_probe VALUES (1)');
    $fresh->forgetRecordModificationState();

    $locked = $fresh->table('_replica_lock_probe')->select(DB::raw('@replica_probe AS v'))->lockForUpdate();

    expect($locked->useWritePdo)->toBeTrue()
        ->and((int) $locked->first()->v)->toBe(42);

    $value = $connection->transaction(function () use ($connection, $writePdo): int {
        expect($connection->getReadPdo())->toBe($writePdo);

        return replicaProbe($connection);
    });

    expect($value)->toBe(42);
});

test('ConnectionFactory merakit PDO tulis dan baca terpisah dari config replika', function () {
    $live = config('database.connections.mariadb');
    $replicaConfig = loadDatabaseConfigWithEnv([
        'DB_READ_HOST' => $live['host'],
    ])['connections']['mariadb'];

    $connection = app('db.factory')->make($replicaConfig, 'mariadb');

    try {
        expect($connection)->toBeInstanceOf(MariaDbConnection::class)
            ->and($connection->getPdo())->not->toBe($connection->getReadPdo());
    } finally {
        $connection->disconnect();
    }
});

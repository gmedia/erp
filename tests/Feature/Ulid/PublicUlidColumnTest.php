<?php

namespace Tests\Feature\Ulid;

use App\Support\Database\PublicUlidColumn;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class)->group('ulid');

beforeEach(function () {
    Schema::create('ulid_backfill_probes', function (Blueprint $table) {
        $table->id();
        $table->string('label');
        $table->timestamps();
    });
});

afterEach(function () {
    Schema::dropIfExists('ulid_backfill_probes');
});

function seedUlidProbeRows(int $count): void
{
    $rows = [];
    for ($i = 1; $i <= $count; $i++) {
        $rows[] = [
            'label' => "baris-{$i}",
            'created_at' => now()->subDays($i)->toDateTimeString(),
            'updated_at' => now()->subDays($i)->toDateTimeString(),
        ];
    }
    DB::table('ulid_backfill_probes')->insert($rows);
}

test('add mengisi ulid unik untuk setiap baris lama', function () {
    seedUlidProbeRows(25);

    PublicUlidColumn::add('ulid_backfill_probes');

    $ulids = DB::table('ulid_backfill_probes')->pluck('ulid');

    expect($ulids)->toHaveCount(25)
        ->and($ulids->filter(fn ($u) => $u === null))->toHaveCount(0)
        ->and($ulids->unique())->toHaveCount(25)
        ->and($ulids->every(fn ($u) => strlen($u) === 26 && $u === strtolower($u)))->toBeTrue();
});

test('add menjadikan kolom ulid not null dan unique', function () {
    seedUlidProbeRows(3);

    PublicUlidColumn::add('ulid_backfill_probes');

    expect(Schema::hasIndex('ulid_backfill_probes', ['ulid'], 'unique'))->toBeTrue();

    expect(fn () => DB::table('ulid_backfill_probes')->insert([
        'label' => 'null-ulid',
        'ulid' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

test('add idempoten bila kolom sudah ada dan sudah terisi', function () {
    seedUlidProbeRows(4);

    PublicUlidColumn::add('ulid_backfill_probes');
    $first = DB::table('ulid_backfill_probes')->orderBy('id')->pluck('ulid')->all();

    PublicUlidColumn::add('ulid_backfill_probes');
    $second = DB::table('ulid_backfill_probes')->orderBy('id')->pluck('ulid')->all();

    expect($second)->toBe($first);
});

test('backfill mengisi hanya baris yang masih null dan menghormati chunk', function () {
    seedUlidProbeRows(7);

    Schema::table('ulid_backfill_probes', function (Blueprint $table) {
        $table->char('ulid', 26)->nullable()->after('id');
    });
    DB::table('ulid_backfill_probes')
        ->whereIn('id', [1, 2, 3])
        ->update(['ulid' => 'aaaaaaaaaaaaaaaaaaaaaaaaaa']);

    $filled = PublicUlidColumn::backfill('ulid_backfill_probes', 'ulid', 3);

    expect($filled)->toBe(4)
        ->and(DB::table('ulid_backfill_probes')->whereNull('ulid')->count())->toBe(0)
        ->and(DB::table('ulid_backfill_probes')->whereIn('id', [1, 2, 3])->pluck('ulid')->unique()->all())
        ->toBe(['aaaaaaaaaaaaaaaaaaaaaaaaaa']);
});

test('ulid hasil backfill mengikuti urutan created_at', function () {
    seedUlidProbeRows(3);

    PublicUlidColumn::add('ulid_backfill_probes');

    $byCreated = DB::table('ulid_backfill_probes')
        ->orderBy('created_at')
        ->pluck('ulid')
        ->all();
    $sortedUlids = $byCreated;
    sort($sortedUlids);

    expect($byCreated)->toBe($sortedUlids);
});

test('drop menghapus unique index dan kolom ulid', function () {
    seedUlidProbeRows(3);
    PublicUlidColumn::add('ulid_backfill_probes');

    PublicUlidColumn::drop('ulid_backfill_probes');

    expect(Schema::hasColumn('ulid_backfill_probes', 'ulid'))->toBeFalse()
        ->and(DB::table('ulid_backfill_probes')->count())->toBe(3);
});

test('drop menghapus kolom ulid yang belum punya unique index', function () {
    seedUlidProbeRows(2);
    Schema::table('ulid_backfill_probes', function (Blueprint $table) {
        $table->char('ulid', 26)->nullable()->after('id');
    });

    PublicUlidColumn::drop('ulid_backfill_probes');

    expect(Schema::hasColumn('ulid_backfill_probes', 'ulid'))->toBeFalse()
        ->and(DB::table('ulid_backfill_probes')->count())->toBe(2);
});

test('drop idempoten bila kolom ulid sudah tidak ada', function () {
    seedUlidProbeRows(2);

    PublicUlidColumn::drop('ulid_backfill_probes');
    PublicUlidColumn::drop('ulid_backfill_probes');

    expect(Schema::hasColumn('ulid_backfill_probes', 'ulid'))->toBeFalse()
        ->and(DB::table('ulid_backfill_probes')->count())->toBe(2);
});

test('add dapat dijalankan ulang setelah drop', function () {
    seedUlidProbeRows(3);
    PublicUlidColumn::add('ulid_backfill_probes');
    PublicUlidColumn::drop('ulid_backfill_probes');

    PublicUlidColumn::add('ulid_backfill_probes');

    expect(DB::table('ulid_backfill_probes')->pluck('ulid')->unique())->toHaveCount(3)
        ->and(Schema::hasIndex('ulid_backfill_probes', ['ulid'], 'unique'))->toBeTrue();
});

<?php

use App\Models\Account;
use App\Models\CoaVersion;
use App\Models\Permission;
use App\Models\ReportConfiguration;
use App\Models\ReportSection;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ReportConfigurationSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;
use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('manufacturing');

const MANUFACTURING_GL_SETTING_KEYS = [
    'manufacturing_wip_account_id',
    'manufacturing_overhead_applied_account_id',
    'manufacturing_variance_account_id',
];

/**
 * @return list<string>
 */
function manufacturingPermissionNames(): array
{
    return [
        'bom', 'bom.create', 'bom.edit', 'bom.delete',
        'production_order', 'production_order.create', 'production_order.edit', 'production_order.delete',
        'production_order.release', 'production_order.approve', 'production_order.consume',
        'production_order.complete', 'production_order.reverse',
        'mrp_run', 'mrp_run.create', 'mrp_run.generate',
    ];
}

function manufacturingMigration(string $file): Migration
{
    return require database_path("migrations/{$file}.php");
}

function activeCoaVersion(): CoaVersion
{
    return CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
}

function manufacturingCogsSection(): ReportSection
{
    $config = ReportConfiguration::query()->where('code', 'income_statement')->firstOrFail();

    return ReportSection::query()
        ->where('report_configuration_id', $config->id)
        ->where('code', 'cost_of_goods_sold')
        ->firstOrFail();
}

describe('COA manufaktur', function () {
    test('CoaSeeder membuat 11320, 51100, dan 51200 dengan parent serta atribut yang benar', function () {
        seed(CoaSeeder::class);
        $version = activeCoaVersion();

        $wip = Account::query()->where('coa_version_id', $version->id)->where('code', '11320')->firstOrFail();
        $overhead = Account::query()->where('coa_version_id', $version->id)->where('code', '51100')->firstOrFail();
        $variance = Account::query()->where('coa_version_id', $version->id)->where('code', '51200')->firstOrFail();

        expect($wip->parent->code)->toBe('11000')
            ->and($wip->level)->toBe(3)
            ->and($wip->type)->toBe('asset')
            ->and($wip->sub_type)->toBe('current_asset')
            ->and($wip->normal_balance)->toBe('debit')
            ->and($overhead->parent->code)->toBe('50000')
            ->and($overhead->level)->toBe(2)
            ->and($overhead->type)->toBe('expense')
            ->and($overhead->normal_balance)->toBe('debit')
            ->and($variance->parent->code)->toBe('50000')
            ->and($variance->level)->toBe(2)
            ->and($variance->type)->toBe('expense')
            ->and($variance->normal_balance)->toBe('debit');
    });

    test('akun beban manufaktur bukan anak akun daun aktif 51000/52000', function () {
        seed(CoaSeeder::class);
        $version = activeCoaVersion();

        $parentCodes = Account::query()
            ->where('coa_version_id', $version->id)
            ->whereIn('code', ['51100', '51200'])
            ->with('parent')
            ->get()
            ->map(fn (Account $account) => $account->parent->code)
            ->unique()
            ->values()
            ->all();

        expect($parentCodes)->toBe(['50000']);
    });

    test('CoaSeeder mengisi setting GL manufaktur bila kosong dan idempoten saat dijalankan ulang', function () {
        seed(CoaSeeder::class);
        $version = activeCoaVersion();

        $expected = [
            'manufacturing_wip_account_id' => '11320',
            'manufacturing_overhead_applied_account_id' => '51100',
            'manufacturing_variance_account_id' => '51200',
        ];

        foreach ($expected as $key => $code) {
            $accountId = Account::query()->where('coa_version_id', $version->id)->where('code', $code)->value('id');

            expect((string) Setting::query()->where('key', $key)->value('value'))->toBe((string) $accountId);
        }

        $accountCount = Account::query()->where('coa_version_id', $version->id)->count();

        seed(CoaSeeder::class);

        expect(Account::query()->where('coa_version_id', $version->id)->count())->toBe($accountCount)
            ->and(Account::query()->where('coa_version_id', $version->id)->whereIn('code', array_values($expected))->count())->toBe(3)
            ->and(Setting::query()->whereIn('key', array_keys($expected))->count())->toBe(3);
    });

    test('CoaSeeder tidak menimpa setting GL manufaktur yang sudah diatur admin', function () {
        seed(CoaSeeder::class);
        $custom = Account::query()
            ->where('coa_version_id', activeCoaVersion()->id)
            ->where('code', '11300')
            ->value('id');

        Setting::query()->where('key', 'manufacturing_wip_account_id')->update(['value' => (string) $custom]);

        seed(CoaSeeder::class);

        expect((string) Setting::query()->where('key', 'manufacturing_wip_account_id')->value('value'))->toBe((string) $custom);
    });

    test('migrasi permission/setting membuat tiga setting GL manufaktur kosong secara idempoten', function () {
        Setting::query()->whereIn('key', MANUFACTURING_GL_SETTING_KEYS)->delete();

        $migration = manufacturingMigration('2026_12_30_000040_add_manufacturing_permissions_and_settings');
        $migration->up();
        $migration->up();

        foreach (MANUFACTURING_GL_SETTING_KEYS as $key) {
            $setting = Setting::query()->where('key', $key)->get();

            expect($setting)->toHaveCount(1)
                ->and($setting->first()->value)->toBeNull()
                ->and($setting->first()->group)->toBe('accounting');
        }
    });
});

describe('Pengaturan GL manufaktur (admin)', function () {
    test('endpoint pengaturan menerima akun daun aktif dan menolak akun yang tidak ada', function () {
        seed(CoaSeeder::class);
        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']));

        $wip = Account::query()->where('coa_version_id', activeCoaVersion()->id)->where('code', '11320')->value('id');

        postJson('/api/admin-settings', ['manufacturing_wip_account_id' => $wip])->assertSuccessful();

        expect((string) Setting::query()->where('key', 'manufacturing_wip_account_id')->value('value'))->toBe((string) $wip);

        postJson('/api/admin-settings', ['manufacturing_variance_account_id' => 99999999])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['manufacturing_variance_account_id']);

        postJson('/api/admin-settings', ['manufacturing_overhead_applied_account_id' => [1, [2]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['manufacturing_overhead_applied_account_id']);
    });
});

describe('Section HPP laporan laba rugi', function () {
    test('ReportConfigurationSeeder memasukkan 51100 dan 51200 ke section HPP', function () {
        seed(ReportConfigurationSeeder::class);

        expect(manufacturingCogsSection()->account_codes)->toBe(['51000', '51100', '51200', '51900']);
    });

    test('migrasi menambah 51100 dan 51200 tanpa menimpa kustomisasi pengguna', function () {
        seed(ReportConfigurationSeeder::class);
        $section = manufacturingCogsSection();
        $section->update(['account_codes' => ['51000', '51900', '59999']]);

        $migration = manufacturingMigration('2026_12_30_000041_add_manufacturing_coa_and_report_sections');
        $migration->up();

        expect($section->fresh()->account_codes)->toBe(['51000', '51900', '59999', '51100', '51200']);
    });

    test('migrasi idempoten: dijalankan dua kali tidak menggandakan kode', function () {
        seed(ReportConfigurationSeeder::class);
        $section = manufacturingCogsSection();
        $section->update(['account_codes' => ['51000']]);

        $migration = manufacturingMigration('2026_12_30_000041_add_manufacturing_coa_and_report_sections');
        $migration->up();
        $migration->up();

        expect($section->fresh()->account_codes)->toBe(['51000', '51100', '51200']);
    });

    test('migrasi tidak mengubah section HPP yang memakai filter tipe (account_codes null)', function () {
        seed(ReportConfigurationSeeder::class);
        $section = manufacturingCogsSection();
        $section->update(['account_codes' => null]);

        manufacturingMigration('2026_12_30_000041_add_manufacturing_coa_and_report_sections')->up();

        expect($section->fresh()->account_codes)->toBeNull();
    });

    test('down() hanya mencabut 51100/51200 dan menjaga kode lain', function () {
        seed(ReportConfigurationSeeder::class);
        $section = manufacturingCogsSection();
        $section->update(['account_codes' => ['51000', '51100', '51200', '59999']]);

        manufacturingMigration('2026_12_30_000041_add_manufacturing_coa_and_report_sections')->down();

        expect($section->fresh()->account_codes)->toBe(['51000', '59999']);
    });
});

describe('Enum movement_type produksi', function () {
    test('daftar konstanta StockMovement berisi 21 nilai unik termasuk dua reversal produksi', function () {
        expect(StockMovement::MOVEMENT_TYPES)->toHaveCount(21)
            ->and(array_unique(StockMovement::MOVEMENT_TYPES))->toHaveCount(21)
            ->and(StockMovement::MOVEMENT_TYPES)->toContain('production_consume_reversal', 'production_output_reversal')
            ->and(StockMovement::MOVEMENT_TYPES)->toContain('landed_cost_adjustment', 'landed_cost_reversal', 'goods_receipt');
    });

    test('tabel stock_movements menyimpan kedua tipe reversal produksi', function () {
        foreach (['production_consume_reversal', 'production_output_reversal'] as $type) {
            $movement = StockMovement::factory()->create(['movement_type' => $type]);

            expect($movement->fresh()->movement_type)->toBe($type);
        }
    });

    test('tipe lama (19 nilai) tetap dapat disimpan', function () {
        foreach (['landed_cost_reversal', 'sales_return_reversal', 'production_output'] as $type) {
            expect(StockMovement::factory()->create(['movement_type' => $type])->fresh()->movement_type)->toBe($type);
        }
    });

    test('listing stock movement menerima tipe reversal produksi dan menolak tipe tidak valid', function () {
        Sanctum::actingAs(createTestUserWithPermissions(['stock_movement']));

        foreach (['production_consume_reversal', 'production_output_reversal', 'sales_return_reversal'] as $type) {
            getJson('/api/stock-movements?movement_type=' . $type)->assertOk();
        }

        getJson('/api/stock-movements?movement_type=production_unknown')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['movement_type']);
    });

    test('filter listing mengembalikan hanya movement bertipe reversal yang diminta', function () {
        Sanctum::actingAs(createTestUserWithPermissions(['stock_movement']));
        StockMovement::factory()->create(['movement_type' => 'production_output_reversal']);
        StockMovement::factory()->create(['movement_type' => 'production_consume_reversal']);

        $response = getJson('/api/stock-movements?movement_type=production_output_reversal')->assertOk();

        expect(collect($response->json('data'))->pluck('movement_type')->unique()->all())->toBe(['production_output_reversal']);
    });

    test('migrasi enum idempoten saat dijalankan ulang dan down() mengembalikan 19 nilai', function () {
        $migration = manufacturingMigration('2026_12_30_000042_add_production_reversal_movement_types');
        $migration->up();

        StockMovement::factory()->create(['movement_type' => 'production_output_reversal']);

        $migration->down();

        expect(StockMovement::query()->whereIn('movement_type', ['production_consume_reversal', 'production_output_reversal'])->count())->toBe(0);

        $migration->up();

        expect(StockMovement::factory()->create(['movement_type' => 'production_consume_reversal'])->fresh()->movement_type)
            ->toBe('production_consume_reversal');
    });

    test('terjemahan label movement reversal produksi tersedia di en dan id', function () {
        foreach (['en', 'id'] as $locale) {
            $lang = json_decode(file_get_contents(base_path("lang/{$locale}.json")), true);

            expect($lang['filter']['movement_production_consume_reversal'] ?? null)->toBeString()->not->toBe('')
                ->and($lang['filter']['movement_production_output_reversal'] ?? null)->toBeString()->not->toBe('');
        }
    });
});

describe('Upload purpose bom_attachment', function () {
    beforeEach(function () {
        config()->set('uploads.disk', 'local');
        config()->set('uploads.chunks_disk', 'local');
        config()->set('uploads.chunk_size', 8);
        Storage::fake('local');

        Sanctum::actingAs(User::factory()->create());
    });

    test('purpose terdaftar dengan folder, ekstensi, dan batas ukuran sesuai spesifikasi', function () {
        $purpose = config('uploads.purposes.bom_attachment');

        expect($purpose)->not->toBeNull()
            ->and($purpose['folder'])->toBe('manufacturing/boms')
            ->and($purpose['extensions'])->toBe(['pdf', 'png', 'jpg', 'jpeg', 'webp', 'dxf', 'csv', 'xlsx'])
            ->and($purpose['max_kb'])->toBe(10240)
            ->and($purpose['mimes'])->toContain('application/pdf', 'image/png', 'image/jpeg', 'image/webp', 'text/csv');
    });

    test('inisialisasi upload bom_attachment diterima untuk PDF dan DXF', function () {
        postJson('/api/uploads', ['purpose' => 'bom_attachment', 'file_name' => 'gambar-kerja.pdf', 'file_size' => 16])
            ->assertCreated()
            ->assertJsonPath('data.purpose', 'bom_attachment');

        postJson('/api/uploads', ['purpose' => 'bom_attachment', 'file_name' => 'rangka.dxf', 'file_size' => 16])
            ->assertCreated();
    });

    test('isi biner tak dikenal ditolak saat complete walau bernama .pdf', function () {
        $binary = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f";
        $created = postJson('/api/uploads', [
            'purpose' => 'bom_attachment',
            'file_name' => 'palsu.pdf',
            'file_size' => strlen($binary),
        ])->assertCreated()->json('data');

        for ($index = 0; $index < $created['total_chunks']; $index++) {
            putJson("/api/uploads/{$created['upload_id']}/chunks/{$index}", [
                'chunk' => UploadedFile::fake()->createWithContent("chunk-{$index}", substr($binary, $index * 8, 8)),
            ])->assertOk();
        }

        postJson("/api/uploads/{$created['upload_id']}/complete")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['upload']);
    });

    test('ukuran melebihi 10 MB ditolak', function () {
        postJson('/api/uploads', ['purpose' => 'bom_attachment', 'file_name' => 'besar.pdf', 'file_size' => 10240 * 1024 + 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file_size']);
    });

    test('alur chunked lengkap: PDF diunggah per potongan dan selesai dengan MIME application/pdf', function () {
        $content = "%PDF-1.4\n%%EOF\n";
        $created = postJson('/api/uploads', [
            'purpose' => 'bom_attachment',
            'file_name' => 'gambar-kerja.pdf',
            'file_size' => strlen($content),
        ])->assertCreated()->json('data');

        for ($index = 0; $index < $created['total_chunks']; $index++) {
            $part = substr($content, $index * 8, 8);
            putJson("/api/uploads/{$created['upload_id']}/chunks/{$index}", [
                'chunk' => UploadedFile::fake()->createWithContent("chunk-{$index}", $part),
            ])->assertOk();
        }

        postJson("/api/uploads/{$created['upload_id']}/complete")
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.mime_type', 'application/pdf');
    });
});

describe('Izin manufaktur', function () {
    test('migrasi membuat seluruh izin manufaktur dengan parent yang benar dan idempoten', function () {
        $migration = manufacturingMigration('2026_12_30_000040_add_manufacturing_permissions_and_settings');
        $migration->up();

        $before = Permission::query()->whereIn('name', manufacturingPermissionNames())->count();

        expect($before)->toBe(count(manufacturingPermissionNames()));

        foreach (['bom', 'production_order', 'mrp_run'] as $parentName) {
            $parent = Permission::query()->where('name', $parentName)->firstOrFail();

            expect($parent->parent_id)->toBeNull();
            Permission::query()
                ->where('name', 'like', $parentName . '.%')
                ->each(fn (Permission $child) => expect($child->parent_id)->toBe($parent->id)->and($child->display_name)->not->toBeEmpty());
        }

        $migration->up();

        expect(Permission::query()->whereIn('name', manufacturingPermissionNames())->count())->toBe($before);
    });

    test('PermissionSeeder memuat seluruh izin manufaktur', function () {
        Permission::query()->whereIn('name', manufacturingPermissionNames())->delete();

        seed(PermissionSeeder::class);

        $names = Permission::query()->whereIn('name', manufacturingPermissionNames())->pluck('name')->all();

        expect($names)->toEqualCanonicalizing(manufacturingPermissionNames());
    });

    test('down() menghapus izin dan setting manufaktur', function () {
        $migration = manufacturingMigration('2026_12_30_000040_add_manufacturing_permissions_and_settings');
        $migration->up();
        $migration->down();

        expect(Permission::query()->whereIn('name', manufacturingPermissionNames())->count())->toBe(0)
            ->and(Setting::query()->whereIn('key', MANUFACTURING_GL_SETTING_KEYS)->count())->toBe(0);

        $migration->up();
    });
});

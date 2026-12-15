<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\CrmLead;
use App\Models\Customer;
use App\Models\FieldSalesVisit;
use App\Models\FieldSalesVisitPhoto;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

use function Pest\Laravel\assertDatabaseHas;

uses(RefreshDatabase::class)->group('field-sales');

const FIELD_SALES_TABLES = ['field_sales_visits', 'field_sales_visit_photos'];

const FIELD_SALES_PERMISSION_NAMES = [
    'field_sales_visit',
    'field_sales_visit.create',
    'field_sales_visit.edit',
    'field_sales_visit.delete',
];

const FIELD_SALES_SCHEMA_MIGRATION = '2027_03_04_000001_create_field_sales_visits_tables.php';

const FIELD_SALES_PERMISSION_MIGRATION = '2027_03_04_000002_add_field_sales_visit_permissions.php';

/**
 * Memuat instance migrasi anonim dari berkas, supaya up()/down() bisa diuji langsung.
 */
function fieldSalesMigration(string $file): Migration
{
    return require database_path('migrations/' . $file);
}

describe('Skema Field Sales', function () {
    it('membuat tabel field_sales_visits dan field_sales_visit_photos beserta kolom ulid', function () {
        foreach (FIELD_SALES_TABLES as $table) {
            expect(Schema::hasTable($table))->toBeTrue()
                ->and(Schema::hasColumn($table, 'ulid'))->toBeTrue();
        }
    });

    it('memiliki kolom inti kunjungan dan foto sesuai spesifikasi T6C-FS-PR1', function () {
        $expected = [
            'field_sales_visits' => [
                'company_id', 'branch_id', 'sales_user_id', 'customer_id', 'crm_lead_id',
                'check_in_at', 'check_in_lat', 'check_in_lng', 'check_in_accuracy_m',
                'check_out_at', 'check_out_lat', 'check_out_lng', 'status', 'purpose',
                'notes', 'consent_given_at', 'retention_until',
            ],
            'field_sales_visit_photos' => [
                'field_sales_visit_id', 'path', 'original_name', 'mime_type', 'size_bytes',
                'taken_at', 'lat', 'lng',
            ],
        ];

        foreach ($expected as $table => $columns) {
            foreach ($columns as $column) {
                expect(Schema::hasColumn($table, $column))->toBeTrue("{$table}.{$column} harus ada");
            }
        }
    });

    it('membuat indeks pada kolom filter dan relasi utama', function () {
        foreach (['company_id', 'branch_id', 'sales_user_id', 'status', 'check_in_at', 'customer_id', 'crm_lead_id'] as $column) {
            expect(Schema::hasIndex('field_sales_visits', [$column]))->toBeTrue("indeks {$column} harus ada");
        }

        expect(Schema::hasIndex('field_sales_visit_photos', ['field_sales_visit_id']))->toBeTrue();
    });

    it('menolak ulid duplikat pada kedua tabel', function () {
        $visit = FieldSalesVisit::factory()->create();
        $photo = FieldSalesVisitPhoto::factory()->forVisit($visit)->create();

        expect(fn () => FieldSalesVisit::factory()->create(['ulid' => $visit->ulid]))->toThrow(QueryException::class)
            ->and(fn () => FieldSalesVisitPhoto::factory()->create([
                'ulid' => $photo->ulid,
                'field_sales_visit_id' => $visit->id,
            ]))->toThrow(QueryException::class);
    });

    it('menghapus foto saat kunjungan induknya dihapus (cascade)', function () {
        $visit = FieldSalesVisit::factory()->create();
        $photo = FieldSalesVisitPhoto::factory()->forVisit($visit)->create();

        $visit->delete();

        expect(FieldSalesVisitPhoto::query()->whereKey($photo->id)->exists())->toBeFalse();
    });

    it('menolak menghapus cabang dan sales user yang masih punya kunjungan (restrictOnDelete)', function () {
        $visit = FieldSalesVisit::factory()->create();

        expect(fn () => DB::table('branches')->where('id', $visit->branch_id)->delete())
            ->toThrow(QueryException::class)
            ->and(fn () => DB::table('users')->where('id', $visit->sales_user_id)->delete())
            ->toThrow(QueryException::class);
    });

    it('melepas tautan pelanggan dan prospek saat keduanya dihapus (nullOnDelete)', function () {
        $customer = Customer::factory()->create();
        $lead = CrmLead::factory()->create();
        $visit = FieldSalesVisit::factory()->create([
            'customer_id' => $customer->id,
            'crm_lead_id' => $lead->id,
        ]);

        $customer->delete();
        $lead->delete();

        expect($visit->fresh()->customer_id)->toBeNull()
            ->and($visit->fresh()->crm_lead_id)->toBeNull();
    });
});

describe('Rute ULID Field Sales', function () {
    it('memakai kolom ulid sebagai route key pada kedua model', function () {
        expect((new FieldSalesVisit)->getRouteKeyName())->toBe('ulid')
            ->and((new FieldSalesVisitPhoto)->getRouteKeyName())->toBe('ulid');
    });

    it('mengisi ulid valid 26 karakter lowercase saat dibuat', function () {
        $visit = FieldSalesVisit::factory()->create();
        $photo = FieldSalesVisitPhoto::factory()->forVisit($visit)->create();

        expect(Str::isUlid($visit->ulid))->toBeTrue()
            ->and(strlen($visit->ulid))->toBe(26)
            ->and($visit->ulid)->toBe(strtolower($visit->ulid))
            ->and(Str::isUlid($photo->ulid))->toBeTrue()
            ->and(strlen($photo->ulid))->toBe(26);
    });

    it('menemukan kunjungan dan foto lewat ulid pada route binding', function () {
        $visit = FieldSalesVisit::factory()->create();
        $photo = FieldSalesVisitPhoto::factory()->forVisit($visit)->create();

        expect((new FieldSalesVisit)->resolveRouteBinding($visit->ulid)?->is($visit))->toBeTrue()
            ->and((new FieldSalesVisitPhoto)->resolveRouteBinding($photo->ulid)?->is($photo))->toBeTrue();
    });
});

describe('Model Field Sales: relasi dan casts', function () {
    it('mendefinisikan relasi kunjungan dan foto', function () {
        $visit = new FieldSalesVisit;
        $photo = new FieldSalesVisitPhoto;

        expect($visit->company())->toBeInstanceOf(BelongsTo::class)
            ->and($visit->branch())->toBeInstanceOf(BelongsTo::class)
            ->and($visit->salesUser())->toBeInstanceOf(BelongsTo::class)
            ->and($visit->customer())->toBeInstanceOf(BelongsTo::class)
            ->and($visit->crmLead())->toBeInstanceOf(BelongsTo::class)
            ->and($visit->photos())->toBeInstanceOf(HasMany::class)
            ->and($photo->visit())->toBeInstanceOf(BelongsTo::class)
            ->and($photo->fieldSalesVisit())->toBeInstanceOf(BelongsTo::class);
    });

    it('menghubungkan kunjungan ke cabang, sales user, pelanggan, prospek, dan foto', function () {
        $branch = Branch::factory()->create();
        $salesUser = User::factory()->create();
        $customer = Customer::factory()->create();
        $lead = CrmLead::factory()->create();

        $visit = FieldSalesVisit::factory()->create([
            'branch_id' => $branch->id,
            'sales_user_id' => $salesUser->id,
            'customer_id' => $customer->id,
            'crm_lead_id' => $lead->id,
        ]);
        $photo = FieldSalesVisitPhoto::factory()->forVisit($visit)->create();

        expect($visit->branch->is($branch))->toBeTrue()
            ->and($visit->company)->toBeInstanceOf(Company::class)
            ->and($visit->salesUser->is($salesUser))->toBeTrue()
            ->and($visit->customer->is($customer))->toBeTrue()
            ->and($visit->crmLead->is($lead))->toBeTrue()
            ->and($visit->photos->pluck('id')->all())->toContain($photo->id)
            ->and($photo->visit->is($visit))->toBeTrue()
            ->and($photo->fieldSalesVisit->is($visit))->toBeTrue();
    });

    it('mengubah koordinat menjadi desimal 7 digit dan timestamp menjadi Carbon', function () {
        $visit = FieldSalesVisit::factory()->create([
            'check_in_at' => '2026-12-15 08:30:00',
            'check_in_lat' => -6.2,
            'check_in_lng' => 106.8166667,
            'check_in_accuracy_m' => 12.5,
            'check_out_at' => '2026-12-15 10:00:00',
            'check_out_lat' => -6.21,
            'check_out_lng' => 106.82,
            'consent_given_at' => '2026-12-15 08:28:00',
            'retention_until' => '2028-12-31',
        ])->fresh();

        $photo = FieldSalesVisitPhoto::factory()->forVisit($visit)->create([
            'size_bytes' => 1024000,
            'taken_at' => '2026-12-15 08:45:00',
            'lat' => -6.2000001,
            'lng' => 106.8166668,
        ])->fresh();

        expect($visit->check_in_at)->toBeInstanceOf(Carbon::class)
            ->and($visit->check_out_at)->toBeInstanceOf(Carbon::class)
            ->and($visit->consent_given_at)->toBeInstanceOf(Carbon::class)
            ->and($visit->retention_until)->toBeInstanceOf(Carbon::class)
            ->and($visit->retention_until->format('Y-m-d'))->toBe('2028-12-31')
            ->and($visit->check_in_lat)->toBe('-6.2000000')
            ->and($visit->check_in_lng)->toBe('106.8166667')
            ->and($visit->check_in_accuracy_m)->toBe('12.50')
            ->and($visit->check_out_lat)->toBe('-6.2100000')
            ->and($visit->check_out_lng)->toBe('106.8200000')
            ->and($photo->size_bytes)->toBeInt()
            ->and($photo->taken_at)->toBeInstanceOf(Carbon::class)
            ->and($photo->lat)->toBe('-6.2000001')
            ->and($photo->lng)->toBe('106.8166668');
    });

    it('mengekspos konstanta status yang menjadi sumber kebenaran', function () {
        expect(FieldSalesVisit::STATUSES)->toBe(['planned', 'checked_in', 'completed', 'cancelled']);
    });

    it('menyediakan state factory checked_in, completed, dan cancelled', function () {
        $checkedIn = FieldSalesVisit::factory()->checkedIn()->create();
        $completed = FieldSalesVisit::factory()->completed()->create();
        $cancelled = FieldSalesVisit::factory()->cancelled()->create();

        expect($checkedIn->status)->toBe(FieldSalesVisit::STATUS_CHECKED_IN)
            ->and($checkedIn->check_out_at)->toBeNull()
            ->and($completed->status)->toBe(FieldSalesVisit::STATUS_COMPLETED)
            ->and($completed->check_out_at)->not->toBeNull()
            ->and($completed->check_out_lat)->not->toBeNull()
            ->and($cancelled->status)->toBe(FieldSalesVisit::STATUS_CANCELLED)
            ->and($cancelled->check_out_at)->toBeNull();
    });
});

describe('Izin Field Sales', function () {
    it('mendaftarkan izin induk dan tiga anak field_sales_visit secara idempoten', function () {
        expect(Permission::query()->whereIn('name', FIELD_SALES_PERMISSION_NAMES)->count())->toBe(4);

        $migration = fieldSalesMigration(FIELD_SALES_PERMISSION_MIGRATION);
        $migration->up();

        expect(Permission::query()->whereIn('name', FIELD_SALES_PERMISSION_NAMES)->count())->toBe(4);

        assertDatabaseHas('permissions', [
            'name' => 'field_sales_visit',
            'display_name' => 'Field Sales Visit',
            'parent_id' => null,
        ]);
    });

    it('menautkan izin anak ke induknya', function () {
        $parent = Permission::query()->where('name', 'field_sales_visit')->firstOrFail();

        foreach (['create', 'edit', 'delete'] as $action) {
            $child = Permission::query()->where('name', "field_sales_visit.{$action}")->firstOrFail();

            expect($child->parent_id)->toBe($parent->id)
                ->and($child->display_name)->not->toBeEmpty();
        }
    });

    it('down() migrasi izin menghapus seluruh izin field sales lalu up() memulihkannya', function () {
        $migration = fieldSalesMigration(FIELD_SALES_PERMISSION_MIGRATION);

        try {
            $migration->down();

            expect(Permission::query()->whereIn('name', FIELD_SALES_PERMISSION_NAMES)->count())->toBe(0);
        } finally {
            $migration->up();
        }

        expect(Permission::query()->whereIn('name', FIELD_SALES_PERMISSION_NAMES)->count())->toBe(4);
    });

    it('down() migrasi izin mempertahankan induk bila masih ada anak lain', function () {
        $migration = fieldSalesMigration(FIELD_SALES_PERMISSION_MIGRATION);
        $migration->up();

        $parent = Permission::query()->where('name', 'field_sales_visit')->firstOrFail();
        Permission::query()->create([
            'name' => 'field_sales_visit.custom_extra',
            'display_name' => 'Custom Extra',
            'parent_id' => $parent->id,
        ]);

        try {
            $migration->down();

            expect(Permission::query()->where('name', 'field_sales_visit')->exists())->toBeTrue()
                ->and(Permission::query()->where('name', 'field_sales_visit.custom_extra')->exists())->toBeTrue()
                ->and(Permission::query()->where('name', 'field_sales_visit.create')->exists())->toBeFalse();
        } finally {
            Permission::query()->where('name', 'field_sales_visit.custom_extra')->delete();
            $migration->up();
        }
    });
});

describe('Rollback migrasi skema Field Sales', function () {
    it('down() menghapus tabel field sales lalu up() memulihkannya', function () {
        $migration = fieldSalesMigration(FIELD_SALES_SCHEMA_MIGRATION);

        try {
            $migration->down();

            foreach (FIELD_SALES_TABLES as $table) {
                expect(Schema::hasTable($table))->toBeFalse();
            }
        } finally {
            if (! Schema::hasTable('field_sales_visits')) {
                $migration->up();
            }
        }

        foreach (FIELD_SALES_TABLES as $table) {
            expect(Schema::hasTable($table))->toBeTrue();
        }
    });
});

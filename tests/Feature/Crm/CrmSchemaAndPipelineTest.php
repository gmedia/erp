<?php

use App\Models\Branch;
use App\Models\CrmActivity;
use App\Models\CrmLead;
use App\Models\CrmOpportunity;
use App\Models\Customer;
use App\Models\Permission;
use App\Models\Pipeline;
use App\Models\PipelineEntityState;
use App\Models\PipelineState;
use App\Models\PipelineTransition;
use App\Models\SalesQuotation;
use Database\Seeders\CrmPipelineSeeder;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('crm');

const CRM_MIGRATION_TABLES = ['crm_leads', 'crm_opportunities', 'crm_activities'];

/**
 * Seluruh nama izin CRM (induk dan anak) yang didaftarkan migrasi izin.
 */
const CRM_PERMISSION_NAMES = [
    'crm_lead', 'crm_lead.create', 'crm_lead.edit', 'crm_lead.delete', 'crm_lead.convert',
    'crm_opportunity', 'crm_opportunity.create', 'crm_opportunity.edit', 'crm_opportunity.delete', 'crm_opportunity.convert',
    'crm_activity', 'crm_activity.create', 'crm_activity.edit', 'crm_activity.delete',
];

/**
 * Memuat instance migrasi anonim dari berkas, supaya up()/down() bisa diuji langsung.
 */
function crmMigration(string $file): Migration
{
    return require database_path('migrations/' . $file);
}

describe('Skema CRM', function () {
    it('membuat tabel crm_leads, crm_opportunities, dan crm_activities beserta kolom ulid unik', function () {
        foreach (CRM_MIGRATION_TABLES as $table) {
            expect(Schema::hasTable($table))->toBeTrue();
            expect(Schema::hasColumn($table, 'ulid'))->toBeTrue();
        }
    });

    it('menambahkan kolom nullable crm_opportunity_id ke sales_quotations', function () {
        expect(Schema::hasColumn('sales_quotations', 'crm_opportunity_id'))->toBeTrue();
    });

    it('menolak ulid duplikat pada crm_leads', function () {
        $branch = Branch::factory()->create();
        $ulid = (string) Str::ulid();

        CrmLead::factory()->create(['branch_id' => $branch->id, 'ulid' => $ulid]);

        expect(fn () => CrmLead::factory()->create(['branch_id' => $branch->id, 'ulid' => $ulid]))
            ->toThrow(QueryException::class);
    });
});

describe('HasPublicUlid pada entitas CRM', function () {
    it('memakai ulid sebagai route key pada ketiga model', function () {
        expect((new CrmLead)->getRouteKeyName())->toBe('ulid')
            ->and((new CrmOpportunity)->getRouteKeyName())->toBe('ulid')
            ->and((new CrmActivity)->getRouteKeyName())->toBe('ulid');
    });

    it('mengisi ulid otomatis saat membuat prospek tanpa ulid eksplisit', function () {
        $lead = CrmLead::query()->create([
            'lead_name' => 'Peluang Kemasan Kardus',
            'source' => CrmLead::SOURCE_WEBSITE,
            'status' => CrmLead::STATUS_NEW,
            'branch_id' => Branch::factory()->create()->id,
        ]);

        expect($lead->ulid)->toHaveLength(26)
            ->and(Str::isUlid($lead->ulid))->toBeTrue();
    });

    it('menemukan prospek lewat ulid pada route binding', function () {
        $lead = CrmLead::factory()->create();

        expect((new CrmLead)->resolveRouteBinding($lead->ulid)?->is($lead))->toBeTrue();
    });
});

describe('HasPipeline pada CrmOpportunity', function () {
    it('menyediakan relasi pipelineEntityState dan pipelineStateLogs', function () {
        $opportunity = CrmOpportunity::factory()->create();

        expect($opportunity->pipelineEntityState())->toBeInstanceOf(MorphOne::class)
            ->and($opportunity->allPipelineEntityStates())->toBeInstanceOf(MorphMany::class)
            ->and($opportunity->pipelineStateLogs())->toBeInstanceOf(MorphMany::class);
    });

    it('mengaitkan state peluang ke entity_type CrmOpportunity', function () {
        seed(CrmPipelineSeeder::class);

        $opportunity = CrmOpportunity::factory()->create();
        $pipeline = Pipeline::query()->where('code', CrmOpportunity::PIPELINE_CODE)->firstOrFail();
        $initial = PipelineState::query()
            ->where('pipeline_id', $pipeline->id)
            ->where('code', CrmOpportunity::STAGE_QUALIFICATION)
            ->firstOrFail();

        PipelineEntityState::query()->create([
            'pipeline_id' => $pipeline->id,
            'entity_type' => CrmOpportunity::class,
            'entity_id' => $opportunity->id,
            'current_state_id' => $initial->id,
            'branch_id' => $opportunity->branch_id,
        ]);

        expect($opportunity->pipelineEntityState()->first()?->current_state_id)->toBe($initial->id);
    });
});

describe('CrmPipelineSeeder', function () {
    it('membuat pipeline crm_opportunity_lifecycle dengan enam state', function () {
        seed(CrmPipelineSeeder::class);

        $pipeline = Pipeline::query()->where('code', CrmOpportunity::PIPELINE_CODE)->firstOrFail();

        expect($pipeline->entity_type)->toBe(CrmOpportunity::class)
            ->and($pipeline->states()->pluck('code')->all())->toEqualCanonicalizing(CrmOpportunity::STAGES);
    });

    it('menandai qualification sebagai initial dan won serta lost sebagai final', function () {
        seed(CrmPipelineSeeder::class);

        $pipeline = Pipeline::query()->where('code', CrmOpportunity::PIPELINE_CODE)->firstOrFail();

        assertDatabaseHas('pipeline_states', ['pipeline_id' => $pipeline->id, 'code' => 'qualification', 'type' => 'initial']);
        assertDatabaseHas('pipeline_states', ['pipeline_id' => $pipeline->id, 'code' => 'won', 'type' => 'final']);
        assertDatabaseHas('pipeline_states', ['pipeline_id' => $pipeline->id, 'code' => 'lost', 'type' => 'final']);
    });

    it('membuat transisi valid antar-tahap dari kualifikasi hingga menang', function () {
        seed(CrmPipelineSeeder::class);

        $pipeline = Pipeline::query()->where('code', CrmOpportunity::PIPELINE_CODE)->firstOrFail();
        $transition = PipelineTransition::query()
            ->where('pipeline_id', $pipeline->id)
            ->where('code', 'negotiation_to_won')
            ->with(['fromState', 'toState'])
            ->firstOrFail();

        expect($transition->fromState->code)->toBe(CrmOpportunity::STAGE_NEGOTIATION)
            ->and($transition->toState->code)->toBe(CrmOpportunity::STAGE_WON);
    });

    it('idempoten: menjalankan ulang tidak menduplikasi pipeline, state, atau transisi', function () {
        seed(CrmPipelineSeeder::class);
        $countsFirst = [
            'pipelines' => Pipeline::query()->where('code', CrmOpportunity::PIPELINE_CODE)->count(),
            'states' => PipelineState::query()->count(),
            'transitions' => PipelineTransition::query()->count(),
        ];

        seed(CrmPipelineSeeder::class);

        expect(Pipeline::query()->where('code', CrmOpportunity::PIPELINE_CODE)->count())->toBe($countsFirst['pipelines'])
            ->and(PipelineState::query()->count())->toBe($countsFirst['states'])
            ->and(PipelineTransition::query()->count())->toBe($countsFirst['transitions']);
    });
});

describe('Relasi model CRM', function () {
    it('menghubungkan prospek ke cabang, pemilik, dan aktivitas', function () {
        $lead = CrmLead::factory()->create();
        $activity = CrmActivity::factory()->forLead($lead)->create();

        expect($lead->branch)->toBeInstanceOf(Branch::class)
            ->and($lead->owner)->not->toBeNull()
            ->and($lead->activities->pluck('id')->all())->toContain($activity->id)
            ->and($activity->subject->is($lead))->toBeTrue();
    });

    it('menghubungkan prospek yang sudah dikonversi ke pelanggan dan peluang', function () {
        $customer = Customer::factory()->create();
        $opportunity = CrmOpportunity::factory()->create();
        $lead = CrmLead::factory()->create([
            'converted_customer_id' => $customer->id,
            'converted_opportunity_id' => $opportunity->id,
            'status' => CrmLead::STATUS_CONVERTED,
        ]);

        expect($lead->convertedCustomer->is($customer))->toBeTrue()
            ->and($lead->convertedOpportunity->is($opportunity))->toBeTrue();
    });

    it('menghubungkan peluang ke prospek asal, pelanggan, dan aktivitas', function () {
        $lead = CrmLead::factory()->create();
        $customer = Customer::factory()->create();
        $opportunity = CrmOpportunity::factory()->create([
            'crm_lead_id' => $lead->id,
            'customer_id' => $customer->id,
            'branch_id' => $lead->branch_id,
        ]);
        $activity = CrmActivity::factory()->forOpportunity($opportunity)->create();

        expect($opportunity->lead->is($lead))->toBeTrue()
            ->and($opportunity->customer->is($customer))->toBeTrue()
            ->and($opportunity->activities->pluck('id')->all())->toContain($activity->id);
    });

    it('menyimpan expected_value sebagai desimal dan probability_percent sebagai integer', function () {
        $opportunity = CrmOpportunity::factory()->create([
            'expected_value' => 125000000,
            'probability_percent' => 60,
        ])->fresh();

        expect($opportunity->expected_value)->toBe('125000000.00')
            ->and($opportunity->probability_percent)->toBeInt();
    });
});

describe('SalesQuotation dan CrmOpportunity', function () {
    it('membuat penawaran standalone dengan crm_opportunity_id null (backward compatibility)', function () {
        $quotation = SalesQuotation::factory()->create();

        expect($quotation->crm_opportunity_id)->toBeNull()
            ->and($quotation->crmOpportunity)->toBeNull();
    });

    it('menautkan penawaran ke peluang CRM dan menyediakan relasi balik', function () {
        $opportunity = CrmOpportunity::factory()->create();
        $quotation = SalesQuotation::factory()->create([
            'crm_opportunity_id' => $opportunity->id,
        ]);

        expect($quotation->crmOpportunity->is($opportunity))->toBeTrue()
            ->and($opportunity->salesQuotation->is($quotation))->toBeTrue();
    });

    it('melepas tautan penawaran saat peluang dihapus (nullOnDelete)', function () {
        $opportunity = CrmOpportunity::factory()->create();
        $quotation = SalesQuotation::factory()->create([
            'crm_opportunity_id' => $opportunity->id,
        ]);

        $opportunity->delete();

        expect($quotation->fresh()->crm_opportunity_id)->toBeNull();
    });
});

describe('Izin CRM', function () {
    it('mendaftarkan izin induk dan anak CRM secara idempoten', function () {
        $migration = crmMigration('2026_12_20_000041_add_crm_permissions.php');

        $migration->up();
        $firstCount = Permission::query()->whereIn('name', CRM_PERMISSION_NAMES)->count();

        $migration->up();

        // 3 induk (crm_lead, crm_opportunity, crm_activity) + 4 + 4 + 3 anak = 14.
        expect(Permission::query()->whereIn('name', CRM_PERMISSION_NAMES)->count())->toBe($firstCount)
            ->and($firstCount)->toBe(14);

        assertDatabaseHas('permissions', ['name' => 'crm_lead.convert']);
        assertDatabaseHas('permissions', ['name' => 'crm_opportunity.convert']);
        assertDatabaseHas('permissions', ['name' => 'crm_activity.delete']);
    });

    it('menautkan izin anak ke induknya', function () {
        crmMigration('2026_12_20_000041_add_crm_permissions.php')->up();

        $parent = Permission::query()->where('name', 'crm_lead')->firstOrFail();
        $child = Permission::query()->where('name', 'crm_lead.create')->firstOrFail();

        expect($child->parent_id)->toBe($parent->id)
            ->and($parent->parent_id)->toBeNull();
    });
});

describe('Rollback migrasi', function () {
    it('down() migrasi izin menghapus seluruh izin CRM yang didaftarkan', function () {
        $migration = crmMigration('2026_12_20_000041_add_crm_permissions.php');
        $migration->up();

        $migration->down();

        expect(Permission::query()->whereIn('name', CRM_PERMISSION_NAMES)->count())->toBe(0);
    });

    it('down() migrasi izin mempertahankan induk bila masih ada anak lain', function () {
        $migration = crmMigration('2026_12_20_000041_add_crm_permissions.php');
        $migration->up();

        $parent = Permission::query()->where('name', 'crm_lead')->firstOrFail();
        Permission::query()->create([
            'name' => 'crm_lead.custom_extra',
            'display_name' => 'Custom Extra',
            'parent_id' => $parent->id,
        ]);

        $migration->down();

        expect(Permission::query()->where('name', 'crm_lead')->exists())->toBeTrue()
            ->and(Permission::query()->where('name', 'crm_lead.custom_extra')->exists())->toBeTrue()
            ->and(Permission::query()->where('name', 'crm_lead.create')->exists())->toBeFalse();
    });

    it('memuat migrasi skema CRM sebagai objek migrasi dengan up() dan down()', function () {
        // Rollback DDL sungguhan tidak dijalankan di dalam test: DDL memicu commit implisit di MariaDB
        // dan merusak isolasi RefreshDatabase. Rollback nyata sudah diverifikasi dengan
        // `migrate:rollback --step=2` lalu `migrate` ulang pada DB testing (lihat laporan #994).
        $migration = crmMigration('2026_12_20_000040_create_crm_tables.php');

        expect($migration)->toBeObject()
            ->and(method_exists($migration, 'up'))->toBeTrue()
            ->and(method_exists($migration, 'down'))->toBeTrue();
    });
});

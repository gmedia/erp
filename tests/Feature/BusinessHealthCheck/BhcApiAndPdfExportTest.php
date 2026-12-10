<?php

use App\Actions\BusinessHealthCheck\ExportBusinessHealthCheckPdfAction;
use App\Models\Branch;
use App\Models\BusinessHealthCheck;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\Permission;
use App\Models\Setting;
use App\Models\User;
use App\Support\BrandingStorage;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('business-health-check');

const BHC_API_PERMISSIONS = [
    'business_health_check.view',
    'business_health_check.create',
    'business_health_check.export',
];

/**
 * @param  list<string>  $permissions
 */
function bhcApiUser(array $permissions, ?Branch $branch = null): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    if ($branch !== null) {
        Employment::factory()->create([
            'employee_id' => $employee->id,
            'company_id' => $branch->company_id,
            'branch_id' => $branch->id,
            'is_current' => true,
            'employment_status' => 'active',
        ]);
    }

    $ids = array_map(fn (string $name): int => Permission::firstOrCreate(['name' => $name], ['display_name' => $name])->id, $permissions);
    $employee->permissions()->sync($ids);

    return $user->refresh();
}

/**
 * @return array{a: Company, b: Company, a1: Branch, a2: Branch, b1: Branch}
 */
function bhcApiWorld(): array
{
    $a = Company::factory()->create(['is_default' => true, 'name' => 'Perusahaan Contoh Satu']);
    $b = Company::factory()->create(['name' => 'Perusahaan Contoh Dua']);
    FiscalYear::factory()->create(['start_date' => '2026-01-01', 'end_date' => '2026-12-31']);

    return [
        'a' => $a,
        'b' => $b,
        'a1' => Branch::factory()->create(['company_id' => $a->id]),
        'a2' => Branch::factory()->create(['company_id' => $a->id]),
        'b1' => Branch::factory()->create(['company_id' => $b->id]),
    ];
}

function bhcApiSnapshot(Company $company, ?Branch $branch, User $author, string $score = '55.00'): BusinessHealthCheck
{
    $check = new BusinessHealthCheck([
        'branch_id' => $branch?->id,
        'fiscal_year_id' => FiscalYear::query()->value('id') ?? FiscalYear::factory()->create()->id,
        'title' => 'Snapshot ' . $score,
        'period_start' => '2026-01-01',
        'period_end' => '2026-06-30',
        'overall_score' => $score,
        'health_grade' => 'watch',
        'data_completeness_pct' => '100.00',
        'narrative_source' => 'deterministic',
        'executive_summary' => ['narrative' => 'Ringkasan.', 'positive_highlights' => [], 'warning_highlights' => []],
        'dimensions_payload' => [],
        'priority_recommendations' => [],
        'industry_benchmark_profile' => 'general_trading',
        'generated_by' => $author->id,
        'generated_at' => now(),
    ]);
    $check->company_id = $company->id;
    $check->save();

    return $check;
}

/**
 * @return array<string, mixed>
 */
function bhcApiPayload(array $overrides = []): array
{
    return array_merge([
        'title' => 'Pemeriksaan Semester Satu',
        'period_start' => '2026-01-01',
        'period_end' => '2026-06-30',
        'industry_benchmark_profile' => 'general_trading',
        'locale' => 'id',
    ], $overrides);
}

test('store -> index -> show -> pdf berjalan via ULID untuk user view_all_branches', function () {
    $world = bhcApiWorld();
    $user = bhcApiUser([...BHC_API_PERMISSIONS, 'view_all_branches'], $world['a1']);
    Sanctum::actingAs($user);

    $created = $this->postJson('/api/business-health-checks', bhcApiPayload(['branch_id' => $world['a1']->id]))
        ->assertCreated()
        ->assertJsonPath('data.branch_id', $world['a1']->id)
        ->assertJsonPath('data.company_id', $world['a']->id);
    $ulid = $created->json('data.ulid');
    expect($ulid)->toHaveLength(26);
    // Periode pembanding otomatis: 181 hari tepat sebelum 2026-01-01.
    expect($created->json('data.comparison_end'))->toBe('2025-12-31');

    $this->getJson('/api/business-health-checks')
        ->assertOk()
        ->assertJsonPath('data.0.ulid', $ulid);

    $this->getJson("/api/business-health-checks/{$ulid}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $ulid)
        ->assertJsonStructure(['data' => ['executive_summary', 'dimensions_payload', 'priority_recommendations']]);

    $pdf = $this->get("/api/business-health-checks/{$ulid}/pdf");
    $pdf->assertOk();
    expect($pdf->headers->get('Content-Type'))->toContain('application/pdf');
    expect($pdf->headers->get('Content-Disposition'))->toBe('attachment; filename="business-health-check-' . $ulid . '.pdf"');
    $content = $pdf->getContent();
    expect(substr($content, 0, 5))->toBe('%PDF-');
    expect(strlen($content))->toBeGreaterThan(1024);
});

test('store memakai snapshot sebelumnya sebagai previous_overall_score dan konsolidasi tidak tercampur cabang', function () {
    $world = bhcApiWorld();
    $user = bhcApiUser([...BHC_API_PERMISSIONS, 'view_all_branches'], $world['a1']);
    bhcApiSnapshot($world['a'], $world['a1'], $user, '12.34')->forceFill(['period_end' => '2025-12-31'])->save();
    bhcApiSnapshot($world['a'], null, $user, '77.77')->forceFill(['period_end' => '2025-12-31'])->save();
    Sanctum::actingAs($user);

    $this->postJson('/api/business-health-checks', bhcApiPayload(['branch_id' => $world['a1']->id]))
        ->assertCreated()
        ->assertJsonPath('data.previous_overall_score', '12.34');

    $this->postJson('/api/business-health-checks', bhcApiPayload())
        ->assertCreated()
        ->assertJsonPath('data.branch_id', null)
        ->assertJsonPath('data.previous_overall_score', '77.77');
});

test('store tanpa tahun fiskal yang cocok menghasilkan 422 terlokalisasi', function () {
    $world = bhcApiWorld();
    $user = bhcApiUser([...BHC_API_PERMISSIONS, 'view_all_branches'], $world['a1']);
    Sanctum::actingAs($user);

    $this->postJson('/api/business-health-checks', bhcApiPayload(['period_start' => '2031-01-01', 'period_end' => '2031-03-31']))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'business_health_check.fiscal_year_missing');
});

test('user cabang tunggal ditolak 403 untuk konsolidasi (store, show, pdf) dan index tidak membocorkannya', function () {
    $world = bhcApiWorld();
    $author = bhcApiUser([...BHC_API_PERMISSIONS, 'view_all_branches'], $world['a1']);
    $consolidated = bhcApiSnapshot($world['a'], null, $author, '11.11');
    $own = bhcApiSnapshot($world['a'], $world['a1'], $author, '22.22');
    $other = bhcApiSnapshot($world['a'], $world['a2'], $author, '33.33');

    $user = bhcApiUser(BHC_API_PERMISSIONS, $world['a1']);
    Sanctum::actingAs($user);

    $this->postJson('/api/business-health-checks', bhcApiPayload())->assertForbidden();
    $this->postJson('/api/business-health-checks', bhcApiPayload(['branch_id' => $world['a2']->id]))->assertForbidden();
    $this->postJson('/api/business-health-checks', bhcApiPayload(['branch_id' => $world['a1']->id]))->assertCreated();

    $this->getJson("/api/business-health-checks/{$consolidated->ulid}")->assertForbidden();
    $this->get("/api/business-health-checks/{$consolidated->ulid}/pdf")->assertForbidden();
    $this->getJson("/api/business-health-checks/{$other->ulid}")->assertForbidden();
    $this->get("/api/business-health-checks/{$other->ulid}/pdf")->assertForbidden();
    $this->getJson("/api/business-health-checks/{$own->ulid}")->assertOk();

    $listed = $this->getJson('/api/business-health-checks')->assertOk()->json('data');
    expect(collect($listed)->pluck('branch_id')->unique()->all())->toBe([$world['a1']->id]);
    expect(collect($listed)->pluck('ulid')->all())->not->toContain($consolidated->ulid, $other->ulid);

    $this->getJson('/api/business-health-checks?consolidated=1')->assertForbidden();
    $this->getJson('/api/business-health-checks?branch_id=' . $world['a2']->id)->assertForbidden();
});

test('user tanpa penempatan cabang aktif ditolak 403 pada store, index, show, dan pdf', function () {
    $world = bhcApiWorld();
    $author = bhcApiUser([...BHC_API_PERMISSIONS, 'view_all_branches'], $world['a1']);
    $check = bhcApiSnapshot($world['a'], $world['a1'], $author, '22.22');

    // Punya izin API BHC dan employment aktif di perusahaan A, tetapi tanpa cabang (branch: null)
    // dan tanpa view_all_branches: strict resolver wajib fail-closed 403, bukan membuka semua cabang.
    $unassigned = bhcApiUser(BHC_API_PERMISSIONS);
    Employment::factory()->create([
        'employee_id' => $unassigned->employee->id,
        'company_id' => $world['a']->id,
        'branch_id' => null,
        'is_current' => true,
        'employment_status' => 'active',
    ]);
    Sanctum::actingAs($unassigned->refresh());

    $this->postJson('/api/business-health-checks', bhcApiPayload(['branch_id' => $world['a1']->id]))->assertForbidden();
    $this->getJson('/api/business-health-checks')->assertForbidden();
    $this->getJson("/api/business-health-checks/{$check->ulid}")->assertForbidden();
    $this->get("/api/business-health-checks/{$check->ulid}/pdf")->assertForbidden();
});

test('index memfilter branch_id dan health_grade; konsolidasi eksplisit untuk view_all_branches', function () {
    $world = bhcApiWorld();
    $user = bhcApiUser([...BHC_API_PERMISSIONS, 'view_all_branches'], $world['a1']);
    bhcApiSnapshot($world['a'], null, $user, '11.11');
    bhcApiSnapshot($world['a'], $world['a1'], $user, '22.22');
    bhcApiSnapshot($world['a'], $world['a2'], $user, '33.33')->forceFill(['health_grade' => 'critical'])->save();
    bhcApiSnapshot($world['b'], $world['b1'], $user, '44.44');
    Sanctum::actingAs($user);

    expect($this->getJson('/api/business-health-checks')->assertOk()->json('data'))->toHaveCount(3);
    expect($this->getJson('/api/business-health-checks?consolidated=1')->json('data'))->toHaveCount(1);
    expect($this->getJson('/api/business-health-checks?branch_id=' . $world['a1']->id)->json('data'))->toHaveCount(1);
    expect($this->getJson('/api/business-health-checks?health_grade=critical')->json('data'))->toHaveCount(1);
    $this->getJson('/api/business-health-checks?branch_id=' . $world['b1']->id)->assertForbidden();
    $this->getJson('/api/business-health-checks?health_grade=bukan-grade')->assertStatus(422);
});

test('anti-IDOR lintas perusahaan: ULID valid milik perusahaan lain ditolak pada show dan pdf', function () {
    $world = bhcApiWorld();
    $authorB = bhcApiUser([...BHC_API_PERMISSIONS, 'view_all_branches'], $world['b1']);
    $foreign = bhcApiSnapshot($world['b'], $world['b1'], $authorB, '44.44');
    $foreignConsolidated = bhcApiSnapshot($world['b'], null, $authorB, '45.45');

    $user = bhcApiUser([...BHC_API_PERMISSIONS, 'view_all_branches'], $world['a1']);
    Sanctum::actingAs($user);

    foreach ([$foreign, $foreignConsolidated] as $record) {
        expect($this->getJson("/api/business-health-checks/{$record->ulid}")->status())->toBeIn([403, 404]);
        expect($this->get("/api/business-health-checks/{$record->ulid}/pdf")->status())->toBeIn([403, 404]);
    }

    expect(collect($this->getJson('/api/business-health-checks')->json('data'))->pluck('company_id')->unique()->all())->not->toContain($world['b']->id);
    $this->postJson('/api/business-health-checks', bhcApiPayload(['branch_id' => $world['b1']->id]))->assertForbidden();
});

test('endpoint menolak 403 tanpa izin yang sesuai', function () {
    $world = bhcApiWorld();
    $author = bhcApiUser([...BHC_API_PERMISSIONS, 'view_all_branches'], $world['a1']);
    $check = bhcApiSnapshot($world['a'], $world['a1'], $author);

    Sanctum::actingAs(bhcApiUser(['business_health_check.view', 'view_all_branches'], $world['a1']));
    $this->postJson('/api/business-health-checks', bhcApiPayload())->assertForbidden()->assertJsonPath('error_code', 'permission.denied');
    $this->get("/api/business-health-checks/{$check->ulid}/pdf")->assertForbidden()->assertJsonPath('error_code', 'permission.denied');

    Sanctum::actingAs(bhcApiUser(['business_health_check.export'], $world['a1']));
    $this->getJson('/api/business-health-checks')->assertForbidden();
    $this->getJson("/api/business-health-checks/{$check->ulid}")->assertForbidden();
});

test('opsi Dompdf terkunci: remote, PHP dimatikan dan chroot ke public', function () {
    $options = ExportBusinessHealthCheckPdfAction::makeOptions();

    expect($options->getIsRemoteEnabled())->toBeFalse();
    expect($options->getIsPhpEnabled())->toBeFalse();
    expect($options->getChroot())->toBe([base_path('public')]);
});

test('judul berisi payload SSRF ter-escape dan PDF tetap sukses tanpa koneksi keluar', function () {
    Http::preventStrayRequests();
    $world = bhcApiWorld();
    $user = bhcApiUser([...BHC_API_PERMISSIONS, 'view_all_branches'], $world['a1']);
    Sanctum::actingAs($user);

    $title = '<img src="http://169.254.169.254/latest/meta-data/"><script>alert(1)</script>';
    $ulid = $this->postJson('/api/business-health-checks', bhcApiPayload(['title' => $title, 'branch_id' => $world['a1']->id]))
        ->assertCreated()
        ->json('data.ulid');

    $pdf = $this->get("/api/business-health-checks/{$ulid}/pdf");
    $pdf->assertOk();
    expect(substr($pdf->getContent(), 0, 5))->toBe('%PDF-');
    Http::assertNothingSent();
});

test('logo svg, webp, korup, dan tanpa logo semuanya menghasilkan PDF 200 tanpa 500', function (string $variant) {
    Storage::fake(BrandingStorage::diskName());
    $world = bhcApiWorld();
    $user = bhcApiUser([...BHC_API_PERMISSIONS, 'view_all_branches'], $world['a1']);
    Sanctum::actingAs($user);
    $check = bhcApiSnapshot($world['a'], $world['a1'], $user);
    $disk = BrandingStorage::disk();

    switch ($variant) {
        case 'svg':
            $disk->put('branding/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40"><rect width="40" height="40" fill="#123456"/></svg>');
            $world['a']->forceFill(['logo_path' => 'branding/logo.svg'])->save();
            break;
        case 'webp':
            if (! function_exists('imagewebp')) {
                $this->markTestSkipped('GD tanpa dukungan WebP.');
            }
            $image = imagecreatetruecolor(40, 40);
            ob_start();
            imagewebp($image);
            $disk->put('branding/logo.webp', (string) ob_get_clean());
            imagedestroy($image);
            $world['a']->forceFill(['logo_path' => 'branding/logo.webp'])->save();
            break;
        case 'corrupt':
            $disk->put('branding/logo.webp', 'corrupt-bytes');
            $disk->put('branding/logo2.png', 'corrupt-bytes');
            $world['a']->forceFill(['logo_path' => 'branding/logo.webp'])->save();
            break;
        case 'corrupt-svg':
            // Bukan XML well-formed: root <svg> ada tetapi tag <rect> tidak ditutup dengan benar.
            $disk->put('branding/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><rect width="40" height="40"></svg>');
            $world['a']->forceFill(['logo_path' => 'branding/logo.svg'])->save();
            break;
        case 'setting-corrupt':
            $disk->put('branding/logo2.png', 'corrupt-bytes');
            Setting::set('company_logo_path', 'branding/logo2.png');
            break;
        default:
            // Tanpa logo sama sekali.
            break;
    }

    $response = $this->get("/api/business-health-checks/{$check->ulid}/pdf");
    $response->assertOk();
    expect(substr($response->getContent(), 0, 5))->toBe('%PDF-');
})->with(['svg', 'webp', 'corrupt', 'corrupt-svg', 'setting-corrupt', 'none']);

test('migrasi izin business_health_check.* idempoten dan selaras dengan seeder', function () {
    $migration = require database_path('migrations/2026_12_31_000301_add_business_health_check_create_export_permissions.php');
    $migration->up();
    $migration->up();

    foreach (BHC_API_PERMISSIONS as $name) {
        expect(DB::table('permissions')->where('name', $name)->count())->toBe(1);
    }

    $parentId = DB::table('permissions')->where('name', 'business_health_check')->value('id');
    expect(DB::table('permissions')->whereIn('name', BHC_API_PERMISSIONS)->pluck('parent_id')->unique()->all())->toBe([$parentId]);

    $this->seed(PermissionSeeder::class);
    foreach (BHC_API_PERMISSIONS as $name) {
        expect(DB::table('permissions')->where('name', $name)->count())->toBe(1);
    }
});

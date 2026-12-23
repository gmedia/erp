<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\PublicHoliday;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('hr');

/**
 * Pengelola absensi tanpa batas cabang di perusahaan $company.
 */
function phcsManager(Company $company): User
{
    return createCompanyUser($company, [
        'hr_attendance', 'hr_attendance.create', 'hr_attendance.edit', 'hr_attendance.delete', 'view_all_branches',
    ]);
}

function phcsBranchHoliday(Branch $branch, string $name): PublicHoliday
{
    return PublicHoliday::factory()->create([
        'name' => $name,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'is_national' => false,
    ]);
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->branchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $this->branchB = Branch::factory()->create(['company_id' => $this->companyB->id]);
    $this->national = PublicHoliday::factory()->create(['name' => 'Hari Kemerdekaan']);
    $this->holidayA = phcsBranchHoliday($this->branchA, 'Hari Jadi Kota Bandung');
    $this->holidayB = phcsBranchHoliday($this->branchB, 'Hari Jadi Kota Surabaya');
});

test('daftar memuat libur nasional dan libur cabang perusahaan aktif saja', function () {
    Sanctum::actingAs(phcsManager($this->companyA));
    expect(collect(getJson('/api/public-holidays?per_page=100')->assertOk()->json('data'))->pluck('name'))
        ->toContain('Hari Kemerdekaan', 'Hari Jadi Kota Bandung')->not->toContain('Hari Jadi Kota Surabaya');

    Sanctum::actingAs(phcsManager($this->companyB));
    expect(collect(getJson('/api/public-holidays?per_page=100')->assertOk()->json('data'))->pluck('name'))
        ->toContain('Hari Kemerdekaan', 'Hari Jadi Kota Surabaya')->not->toContain('Hari Jadi Kota Bandung');
    getJson("/api/public-holidays/{$this->national->ulid}")->assertOk();
});

test('libur cabang perusahaan lain dijawab 404 dan tidak berubah', function () {
    Sanctum::actingAs(phcsManager($this->companyA));
    $path = "/api/public-holidays/{$this->holidayB->ulid}";

    getJson($path)->assertNotFound();
    putJson($path, ['name' => 'Diubah'])->assertNotFound();
    putJson($path, ['name' => ''])->assertNotFound();
    deleteJson($path)->assertNotFound();

    expect($this->holidayB->fresh()?->name)->toBe('Hari Jadi Kota Surabaya');
});

test('libur tidak bisa dibuat atau dipindahkan ke perusahaan lain', function () {
    Sanctum::actingAs(phcsManager($this->companyA));
    $count = PublicHoliday::query()->count();

    foreach ([['branch_id' => $this->branchB->id], ['company_id' => $this->companyB->id]] as $target) {
        postJson('/api/public-holidays', ['holiday_date' => '2028-05-02', 'name' => 'Libur Titipan', ...$target])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        putJson("/api/public-holidays/{$this->holidayA->ulid}", $target)
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect(PublicHoliday::query()->count())->toBe($count)
        ->and($this->holidayA->fresh()->branch_id)->toBe($this->branchA->id);
});

test('libur cabang tersimpan di perusahaan aktif', function () {
    Sanctum::actingAs(phcsManager($this->companyB));

    postJson('/api/public-holidays', [
        'holiday_date' => '2028-05-02',
        'name' => 'Hari Jadi Provinsi',
        'branch_id' => $this->branchB->id,
    ])->assertCreated();

    expect(PublicHoliday::query()->where('name', 'Hari Jadi Provinsi')->firstOrFail()->company_id)
        ->toBe($this->companyB->id);
});

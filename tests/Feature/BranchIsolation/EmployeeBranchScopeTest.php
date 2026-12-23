<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\Position;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('branch-isolation');

const EMBS_PERMISSIONS = ['employee', 'employee.create', 'employee.edit', 'employee.delete', 'user', 'user.edit'];

dataset('pengguna karyawan semua cabang', ['view_all_branches', 'tanpa cabang']);

function embsEmployee(Company $company, ?Branch $branch, array $attributes = []): Employee
{
    $employee = Employee::factory()->create($attributes);
    Employment::factory()->create([
        'employee_id' => $employee->id, 'company_id' => $company->id, 'branch_id' => $branch?->id, 'is_current' => true,
    ]);

    return $employee;
}

function embsActingAsAllBranches(string $kind): void
{
    Sanctum::actingAs($kind === 'view_all_branches'
        ? CreatesBranchScopedUser::make(test()->branchA->id, EMBS_PERMISSIONS, ['view_all_branches'])
        : createCompanyUser(test()->company, EMBS_PERMISSIONS));
}

/**
 * @return list<int>
 */
function embsListedIds(string $query = ''): array
{
    return collect(getJson("/api/employees?per_page=100{$query}")->assertOk()->json('data'))->pluck('id')->all();
}

/**
 * @return list<int>
 */
function embsExportedIds(array $filters = []): array
{
    Excel::fake();
    $filename = postJson('/api/employees/export', $filters)->assertOk()->json('filename');
    $ids = [];
    Excel::assertStored("exports/{$filename}", 'public', function (object $export) use (&$ids): bool {
        $ids = $export->query()->pluck('employees.id')->all();

        return true;
    });

    return $ids;
}

/**
 * @return array<string, mixed>
 */
function embsPayload(Branch $branch): array
{
    return [
        'employee_id' => 'EMP-2026-0101',
        'name' => 'Rina Kartika',
        'email' => 'rina.kartika@example.com',
        'current_employment' => [
            'department_id' => Department::factory()->create()->id,
            'position_id' => Position::factory()->create()->id,
            'branch_id' => $branch->id,
            'company_id' => $branch->company_id,
            'hire_date' => '2026-01-05',
            'employment_status' => 'regular',
        ],
    ];
}

beforeEach(function () {
    $this->company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->branchA = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Cabang Semarang']);
    $this->branchB = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Cabang Surabaya']);
    $this->own = embsEmployee($this->company, $this->branchA, ['name' => 'Sari Wulandari', 'employee_id' => 'EMP-2026-0001']);
    $this->other = embsEmployee($this->company, $this->branchB, ['name' => 'Budi Santoso', 'employee_id' => 'EMP-2026-0002']);
});

describe('Pengguna satu cabang', function () {
    beforeEach(function () {
        $this->user = CreatesBranchScopedUser::make($this->branchA->id, EMBS_PERMISSIONS);
        Sanctum::actingAs($this->user);
    });

    test('daftar dan ekspor mengikuti penempatan yang sedang berlaku', function () {
        // Pernah di cabang A, sekarang di cabang B.
        Employment::factory()->create([
            'employee_id' => $this->other->id, 'company_id' => $this->company->id, 'branch_id' => $this->branchA->id, 'is_current' => false,
        ]);
        $withoutBranch = embsEmployee($this->company, null);
        $expected = [$this->own->id, $this->user->employee->id];

        expect(embsListedIds())->toEqualCanonicalizing($expected)->not->toContain($withoutBranch->id)
            ->and(embsListedIds("&branch_id={$this->branchB->id}"))->toEqualCanonicalizing($expected)
            ->and(embsListedIds('&search=Budi Santoso'))->toBe([])
            ->and(embsListedIds("&id={$this->other->id}"))->toBe([])
            ->and(embsExportedIds())->toEqualCanonicalizing($expected)
            ->and(embsExportedIds(['branch_id' => $this->branchB->id]))->toEqualCanonicalizing($expected);
    });

    test('karyawan cabang lain dijawab 404 di semua endpoint dan tidak berubah', function (string $method, string $suffix, array $payload) {
        Permission::firstOrCreate(['name' => 'employee'], ['display_name' => 'Employee']);
        $before = $this->other->fresh()->getAttributes();

        $this->json($method, "/api/employees/{$this->other->ulid}{$suffix}", $payload)->assertNotFound();

        expect($this->other->fresh()?->getAttributes())->toBe($before)
            ->and($this->other->permissions()->count())->toBe(0);
    })->with([
        'detail' => ['GET', '', []],
        'ubah' => ['PUT', '', ['name' => 'Nama Diubah']],
        'hapus' => ['DELETE', '', []],
        'lihat izin' => ['GET', '/permissions', []],
        'ubah izin' => ['POST', '/permissions', ['permissions' => []]],
        'lihat akun' => ['GET', '/user', []],
        'ubah akun' => ['POST', '/user', ['name' => 'Budi', 'email' => 'budi.santoso@example.com', 'password' => 'Rahasia-2026!']],
        'profil HR' => ['GET', '/hr-profile', []],
    ]);

    test('karyawan cabangnya bisa dibuka, diubah tanpa pindah cabang, dan dihapus', function () {
        $url = "/api/employees/{$this->own->ulid}";

        getJson($url)->assertOk()->assertJsonPath('data.id', $this->own->id);
        getJson("{$url}/permissions")->assertOk();
        putJson($url, ['name' => 'Sari Wulandari Putri', 'current_employment' => ['branch_id' => $this->branchB->id, 'salary' => 7500000]])->assertOk();

        $employment = $this->own->currentEmployment()->first();
        expect($this->own->fresh()->name)->toBe('Sari Wulandari Putri')
            ->and($employment->branch_id)->toBe($this->branchA->id)
            ->and((float) $employment->salary)->toBe(7500000.0);

        deleteJson($url)->assertNoContent();
    });

    test('karyawan baru selalu masuk ke cabangnya', function () {
        $ulid = postJson('/api/employees', embsPayload($this->branchB))->assertCreated()->json('data.ulid');

        $employment = Employee::query()->where('ulid', $ulid)->firstOrFail()->currentEmployment;
        expect($employment->branch_id)->toBe($this->branchA->id)
            ->and($employment->company_id)->toBe($this->company->id);
    });

    test('impor menolak baris cabang lain dan tidak menimpa karyawan cabang lain', function () {
        config()->set('uploads.disk', 'local');
        config()->set('uploads.chunks_disk', 'local');
        Storage::fake('local');
        Department::factory()->create(['name' => 'Operasional']);
        Position::factory()->create(['name' => 'Staf Gudang']);
        $row = fn (string $code, string $name, string $email, string $branch): string => implode(',', [
            $code, $name, $email, '08123456789', 'Operasional', 'Staf Gudang', $branch, '2026-01-05', 'regular',
        ]);
        $csv = implode("\n", [
            'employee_id,name,email,phone,department,position,branch,hire_date,employment_status',
            $row('EMP-2026-0201', 'Dewi Lestari', 'dewi.lestari@example.com', 'Cabang Semarang'),
            $row('EMP-2026-0202', 'Agus Pratama', 'agus.pratama@example.com', 'Cabang Surabaya'),
            $row('EMP-2026-0203', 'Nama Ditimpa', $this->other->email, 'Cabang Semarang'),
        ]);

        $response = postJson('/api/employees/import', [
            'upload_id' => completedChunkedUpload($this->user, 'import_spreadsheet', 'karyawan.csv', 'text/plain', $csv)->id,
        ])->assertOk();

        expect($response->json('imported'))->toBe(1)
            ->and($response->json('errors'))->toHaveCount(2)
            ->and(Employee::query()->where('email', 'dewi.lestari@example.com')->firstOrFail()->currentEmployment->branch_id)->toBe($this->branchA->id)
            ->and(Employee::query()->where('email', 'agus.pratama@example.com')->exists())->toBeFalse()
            ->and($this->other->fresh()->name)->toBe('Budi Santoso')
            ->and($this->other->currentEmployment()->first()->branch_id)->toBe($this->branchB->id);
    });
});

test('pemegang view_all_branches dan pengguna tanpa cabang mengelola karyawan semua cabang', function (string $kind) {
    embsActingAsAllBranches($kind);
    $url = "/api/employees/{$this->other->ulid}";

    expect(embsListedIds())->toContain($this->own->id, $this->other->id)
        ->and(embsListedIds("&branch_id={$this->branchB->id}"))->toBe([$this->other->id])
        ->and(embsExportedIds())->toContain($this->own->id, $this->other->id)
        ->and(embsExportedIds(['branch_id' => $this->branchB->id]))->toBe([$this->other->id]);

    getJson($url)->assertOk();
    getJson("{$url}/permissions")->assertOk();
    getJson("{$url}/user")->assertOk();
    putJson($url, ['current_employment' => ['branch_id' => $this->branchA->id]])->assertOk();
    expect($this->other->currentEmployment()->first()->branch_id)->toBe($this->branchA->id);
    deleteJson($url)->assertNoContent();

    $ulid = postJson('/api/employees', embsPayload($this->branchB))->assertCreated()->json('data.ulid');
    expect(Employee::query()->where('ulid', $ulid)->firstOrFail()->currentEmployment->branch_id)->toBe($this->branchB->id);
})->with('pengguna karyawan semua cabang');

describe('Pilihan karyawan GET /api/employees/options', function () {
    $options = fn (string $query = ''): array => getJson("/api/employees/options?{$query}")->assertOk()->json('data');

    test('pengguna satu cabang bisa memilih karyawan cabang lain, hanya id, NIK, dan nama', function () use ($options) {
        Sanctum::actingAs(CreatesBranchScopedUser::make($this->branchA->id, ['employee']));

        $rows = collect($options());

        expect($rows->pluck('id')->all())->toContain($this->own->id, $this->other->id)
            ->and($rows->firstWhere('id', $this->other->id))->toBe([
                'id' => $this->other->id,
                'employee_id' => 'EMP-2026-0002',
                'name' => 'Budi Santoso',
            ])
            ->and($rows->map(fn (array $row): array => array_keys($row))->unique()->values()->all())->toBe([['id', 'employee_id', 'name']]);
    });

    test('karyawan perusahaan lain tidak ikut, termasuk lewat id dan pencarian', function () use ($options) {
        $foreign = embsEmployee(Company::factory()->create(), null, ['name' => 'Joko Susilo']);
        Sanctum::actingAs(CreatesBranchScopedUser::make($this->branchA->id, ['employee'], ['view_all_branches']));

        expect(collect($options())->pluck('id')->all())->not->toContain($foreign->id)
            ->and($options("id={$foreign->id}"))->toBe([])
            ->and($options('search=Joko'))->toBe([]);
    });

    test('mencari pada NIK dan nama saja, dan memuat satu karyawan lewat id', function () use ($options) {
        Sanctum::actingAs(CreatesBranchScopedUser::make($this->branchA->id, ['employee']));
        $ids = fn (string $query): array => collect($options($query))->pluck('id')->all();

        expect($ids('search=Budi'))->toBe([$this->other->id])
            ->and($ids('search=EMP-2026-0002'))->toBe([$this->other->id])
            ->and($ids("id={$this->other->id}"))->toBe([$this->other->id])
            // Email tidak ditampilkan, jadi tidak boleh bisa ditebak lewat pencarian.
            ->and($ids('search=' . urlencode($this->other->email)))->toBe([])
            ->and($ids('search=%25'))->toBe([]);
    });

    test('butuh login dan izin employee', function () {
        getJson('/api/employees/options')->assertUnauthorized();

        /** @var User $user */
        $user = CreatesBranchScopedUser::make($this->branchA->id, ['asset_movement']);
        Sanctum::actingAs($user);
        getJson('/api/employees/options')->assertForbidden();
    });
});

<?php

use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\JobApplicant;
use App\Models\JobOffer;
use App\Models\JobVacancy;
use App\Models\Permission;
use App\Models\Position;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('recruitment');

/**
 * Izin recruitment penuh untuk pengguna uji.
 *
 * @return list<string>
 */
function recruitmentFullPermissions(): array
{
    return [
        'recruitment',
        'recruitment.vacancy.create', 'recruitment.vacancy.edit', 'recruitment.vacancy.delete',
        'recruitment.applicant.create', 'recruitment.applicant.edit', 'recruitment.applicant.delete',
        'recruitment.offer.create', 'recruitment.offer.edit', 'recruitment.offer.delete',
    ];
}

/**
 * Pengguna HR dengan izin recruitment dan karyawan ber-employment di perusahaan `$company`.
 *
 * @param  list<string>  $permissions
 */
function recruitmentUser(Company $company, ?Branch $branch = null, array $permissions = []): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'is_current' => true,
    ]);

    $ids = [];

    foreach ($permissions as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id;
    }

    $employee->permissions()->sync($ids);

    return $user;
}

function recruitmentVacancy(Company $company, array $attributes = []): JobVacancy
{
    return JobVacancy::factory()->create(array_merge(['company_id' => $company->id], $attributes));
}

function recruitmentApplicant(JobVacancy $vacancy, array $attributes = []): JobApplicant
{
    return JobApplicant::factory()->create(array_merge([
        'company_id' => $vacancy->company_id,
        'job_vacancy_id' => $vacancy->id,
    ], $attributes));
}

describe('lowongan kerja (job vacancy)', function () {
    test('CRUD lowongan tersimpan di perusahaan aktif dan kode unik per perusahaan', function () {
        $company = Company::factory()->create();
        $user = recruitmentUser($company, null, recruitmentFullPermissions());
        Sanctum::actingAs($user);

        $payload = [
            'code' => 'LWG-2026-0101',
            'title' => 'Staf Akuntansi',
            'employment_type' => 'permanent',
            'headcount' => 2,
        ];

        $created = postJson('/api/job-vacancies', $payload)->assertCreated();
        $ulid = $created->json('data.ulid');

        expect($created->json('data.company_id'))->toBe($company->id)
            ->and($created->json('data.status'))->toBe('draft');

        // Kode duplikat dalam perusahaan yang sama -> 422.
        postJson('/api/job-vacancies', $payload)->assertUnprocessable();

        getJson("/api/job-vacancies/{$ulid}")->assertOk()->assertJsonPath('data.ulid', $ulid);

        putJson("/api/job-vacancies/{$ulid}", ['title' => 'Staf Akuntansi Senior'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Staf Akuntansi Senior');
    });

    test('status tidak dapat dikirim lewat CRUD (hanya lewat aksi)', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, recruitmentFullPermissions()));

        postJson('/api/job-vacancies', [
            'code' => 'LWG-2026-0102',
            'title' => 'Admin Gudang',
            'employment_type' => 'contract',
            'status' => 'open',
        ])->assertUnprocessable();
    });

    test('lowongan yang masih punya pelamar tidak dapat dihapus (422 localized)', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, recruitmentFullPermissions()));

        $vacancy = recruitmentVacancy($company);
        recruitmentApplicant($vacancy);

        deleteJson("/api/job-vacancies/{$vacancy->ulid}")
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'recruitment.vacancy_in_use');
    });

    test('lowongan tanpa pelamar dapat dihapus', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, recruitmentFullPermissions()));

        $vacancy = recruitmentVacancy($company);

        deleteJson("/api/job-vacancies/{$vacancy->ulid}")->assertNoContent();
    });
});

describe('transisi status lowongan (job vacancy)', function () {
    test('draft -> open -> closed mencatat opened_at dan closed_at', function () {
        $company = Company::factory()->create();
        $user = recruitmentUser($company, null, recruitmentFullPermissions());
        Sanctum::actingAs($user);
        $vacancy = recruitmentVacancy($company, ['status' => JobVacancy::STATUS_DRAFT]);

        postJson("/api/job-vacancies/{$vacancy->ulid}/transition", ['status' => 'open'])
            ->assertOk()
            ->assertJsonPath('data.status', 'open');

        expect($vacancy->refresh()->opened_at)->not->toBeNull();

        postJson("/api/job-vacancies/{$vacancy->ulid}/transition", ['status' => 'closed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'closed');

        expect($vacancy->refresh()->closed_at)->not->toBeNull();
    });

    test('transisi di luar matriks ditolak 422 dan status tidak berubah', function () {
        $company = Company::factory()->create();
        $user = recruitmentUser($company, null, recruitmentFullPermissions());
        Sanctum::actingAs($user);
        $vacancy = recruitmentVacancy($company, ['status' => JobVacancy::STATUS_CLOSED]);

        postJson("/api/job-vacancies/{$vacancy->ulid}/transition", ['status' => 'open'])->assertUnprocessable();

        expect($vacancy->refresh()->status)->toBe(JobVacancy::STATUS_CLOSED);
    });

    test('status di luar daftar ditolak 422 dan tanpa izin edit ditolak 403', function () {
        $company = Company::factory()->create();
        $vacancy = recruitmentVacancy($company, ['status' => JobVacancy::STATUS_DRAFT]);

        Sanctum::actingAs(recruitmentUser($company, null, recruitmentFullPermissions()));
        postJson("/api/job-vacancies/{$vacancy->ulid}/transition", ['status' => 'bogus'])->assertUnprocessable();

        Sanctum::actingAs(recruitmentUser($company, null, ['recruitment', 'recruitment.vacancy.create']));
        postJson("/api/job-vacancies/{$vacancy->ulid}/transition", ['status' => 'open'])->assertForbidden();
    });
});

describe('transisi tahap pelamar', function () {
    test('transisi valid mengikuti matriks dan tahap terminal tidak berubah', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, recruitmentFullPermissions()));
        $applicant = recruitmentApplicant(recruitmentVacancy($company));

        postJson("/api/job-applicants/{$applicant->ulid}/transition", ['stage' => 'screening'])
            ->assertOk()
            ->assertJsonPath('data.stage', 'screening');

        postJson("/api/job-applicants/{$applicant->ulid}/transition", ['stage' => 'interview'])
            ->assertOk();

        // Matriks: interview hanya boleh mundur ke screening, bukan langsung ke applied.
        postJson("/api/job-applicants/{$applicant->ulid}/transition", ['stage' => 'applied'])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'recruitment.applicant_stage_invalid');

        postJson("/api/job-applicants/{$applicant->ulid}/transition", ['stage' => 'rejected'])
            ->assertOk()
            ->assertJsonPath('data.stage', 'rejected');

        postJson("/api/job-applicants/{$applicant->ulid}/transition", ['stage' => 'screening'])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'recruitment.applicant_stage_terminal');
    });

    test('tahap hired tidak dapat dicapai lewat transisi (hanya konversi)', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, recruitmentFullPermissions()));
        $applicant = recruitmentApplicant(recruitmentVacancy($company), ['stage' => 'offer']);

        postJson("/api/job-applicants/{$applicant->ulid}/transition", ['stage' => 'hired'])
            ->assertUnprocessable();
    });
});

describe('konversi pelamar menjadi karyawan', function () {
    test('konversi membuat karyawan, riwayat kerja, dan menandai pelamar hired', function () {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $department = Department::factory()->create();
        $position = Position::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, recruitmentFullPermissions()));

        $vacancy = recruitmentVacancy($company, [
            'branch_id' => $branch->id,
            'department_id' => $department->id,
            'position_id' => $position->id,
        ]);
        $applicant = recruitmentApplicant($vacancy, ['stage' => 'offer', 'email' => 'budi.santoso@example.com', 'name' => 'Budi Santoso']);

        $response = postJson("/api/job-applicants/{$applicant->ulid}/convert")->assertOk();

        $employee = Employee::query()->where('email', 'budi.santoso@example.com')->firstOrFail();

        expect($response->json('employee.id'))->toBe($employee->id)
            ->and($response->json('data.stage'))->toBe('hired')
            ->and($applicant->refresh()->stage)->toBe(JobApplicant::STAGE_HIRED)
            ->and($applicant->converted_employee_id)->toBe($employee->id)
            ->and(Employment::query()->where('employee_id', $employee->id)->where('company_id', $company->id)->value('branch_id'))->toBe($branch->id);
    });

    test('konversi idempoten: pemanggilan kedua mengembalikan karyawan yang sama', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, recruitmentFullPermissions()));
        $applicant = recruitmentApplicant(recruitmentVacancy($company), ['stage' => 'offer', 'email' => 'siti.rahayu@example.com']);

        postJson("/api/job-applicants/{$applicant->ulid}/convert")->assertOk();
        $first = Employee::query()->where('email', 'siti.rahayu@example.com')->value('id');

        postJson("/api/job-applicants/{$applicant->ulid}/convert")->assertOk();

        expect(Employee::query()->where('email', 'siti.rahayu@example.com')->count())->toBe(1)
            ->and($applicant->refresh()->converted_employee_id)->toBe($first);
    });

    test('email yang sudah dipakai karyawan lain menolak konversi (422)', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, recruitmentFullPermissions()));

        Employee::factory()->create(['email' => 'dewi.lestari@example.com']);
        $applicant = recruitmentApplicant(recruitmentVacancy($company), ['stage' => 'offer', 'email' => 'dewi.lestari@example.com']);

        postJson("/api/job-applicants/{$applicant->ulid}/convert")
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'recruitment.applicant_email_taken');
    });

    test('pelamar yang ditolak tidak dapat dikonversi', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, recruitmentFullPermissions()));
        $applicant = recruitmentApplicant(recruitmentVacancy($company), ['stage' => 'rejected']);

        postJson("/api/job-applicants/{$applicant->ulid}/convert")
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'recruitment.applicant_not_convertible');
    });
});

describe('anti-IDOR lintas perusahaan', function () {
    test('lowongan perusahaan lain tidak dapat dibaca (404 seragam)', function () {
        $companyA = Company::factory()->create();
        $companyB = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($companyA, null, recruitmentFullPermissions()));

        $foreign = recruitmentVacancy($companyB);

        getJson("/api/job-vacancies/{$foreign->ulid}")->assertNotFound();
        putJson("/api/job-vacancies/{$foreign->ulid}", ['title' => 'Diubah'])->assertNotFound();
        deleteJson("/api/job-vacancies/{$foreign->ulid}")->assertNotFound();
    });

    test('daftar lowongan hanya memuat perusahaan aktif', function () {
        $companyA = Company::factory()->create();
        $companyB = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($companyA, null, recruitmentFullPermissions()));

        $own = recruitmentVacancy($companyA);
        recruitmentVacancy($companyB);

        $ulids = collect(getJson('/api/job-vacancies')->assertOk()->json('data'))->pluck('ulid');

        expect($ulids)->toContain($own->ulid)->toHaveCount(1);
    });

    test('pelamar dengan lowongan perusahaan lain ditolak 422 seragam (tanpa oracle)', function () {
        $companyA = Company::factory()->create();
        $companyB = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($companyA, null, recruitmentFullPermissions()));

        $foreignVacancy = recruitmentVacancy($companyB);

        $missing = postJson('/api/job-applicants', [
            'job_vacancy_id' => 999999,
            'name' => 'Agus Setiawan',
            'email' => 'agus.setiawan@example.com',
        ]);

        $foreign = postJson('/api/job-applicants', [
            'job_vacancy_id' => $foreignVacancy->id,
            'name' => 'Agus Setiawan',
            'email' => 'agus.setiawan@example.com',
        ]);

        $missing->assertUnprocessable();
        $foreign->assertUnprocessable();
        expect($foreign->json('errors.job_vacancy_id'))->toEqual($missing->json('errors.job_vacancy_id'));
    });

    test('pelamar perusahaan lain tidak dapat ditransisi atau dikonversi (404)', function () {
        $companyA = Company::factory()->create();
        $companyB = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($companyA, null, recruitmentFullPermissions()));

        $foreign = recruitmentApplicant(recruitmentVacancy($companyB), ['stage' => 'offer']);

        postJson("/api/job-applicants/{$foreign->ulid}/transition", ['stage' => 'screening'])->assertNotFound();
        postJson("/api/job-applicants/{$foreign->ulid}/convert")->assertNotFound();
    });

    test('penawaran tidak dapat menunjuk pelamar perusahaan lain (422 seragam)', function () {
        $companyA = Company::factory()->create();
        $companyB = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($companyA, null, recruitmentFullPermissions()));

        $foreignApplicant = recruitmentApplicant(recruitmentVacancy($companyB));

        postJson('/api/job-offers', [
            'job_applicant_id' => $foreignApplicant->id,
            'salary' => 8500000,
        ])->assertUnprocessable();
    });
});

describe('penawaran kerja (job offer)', function () {
    test('CRUD penawaran mengikuti perusahaan pelamar dan status tidak dapat dikirim', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, recruitmentFullPermissions()));
        $applicant = recruitmentApplicant(recruitmentVacancy($company), ['stage' => 'offer']);

        $created = postJson('/api/job-offers', [
            'job_applicant_id' => $applicant->id,
            'salary' => 8500000,
        ])->assertCreated();

        expect($created->json('data.company_id'))->toBe($company->id)
            ->and($created->json('data.status'))->toBe('draft');

        postJson('/api/job-offers', [
            'job_applicant_id' => $applicant->id,
            'salary' => 8500000,
            'status' => 'accepted',
        ])->assertUnprocessable();

        $offer = JobOffer::query()->findOrFail($created->json('data.id'));

        deleteJson("/api/job-offers/{$offer->ulid}")->assertNoContent();
    });

    test('pelamar yang punya penawaran tidak dapat dihapus (422)', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, recruitmentFullPermissions()));
        $applicant = recruitmentApplicant(recruitmentVacancy($company), ['stage' => 'offer']);

        postJson('/api/job-offers', ['job_applicant_id' => $applicant->id, 'salary' => 7000000])->assertCreated();

        deleteJson("/api/job-applicants/{$applicant->ulid}")
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'recruitment.applicant_in_use');
    });
});

describe('kunci URL publik (ULID)', function () {
    test('route memakai ulid: id numerik dan ulid acak mengembalikan 404', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, recruitmentFullPermissions()));
        $vacancy = recruitmentVacancy($company);

        getJson("/api/job-vacancies/{$vacancy->id}")->assertNotFound();
        getJson('/api/job-vacancies/01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertNotFound();
        getJson("/api/job-vacancies/{$vacancy->ulid}")->assertOk();
    });
});

describe('unggah resume (chunk upload)', function () {
    test('purpose recruitment_resume terdaftar dengan folder dan ekstensi dokumen', function () {
        $purpose = config('uploads.purposes.recruitment_resume');

        expect($purpose)->not->toBeNull()
            ->and($purpose['folder'])->toBe('recruitment/resumes')
            ->and($purpose['extensions'])->toBe(['pdf', 'doc', 'docx'])
            ->and($purpose['max_kb'])->toBe(5120);
    });

    test('token unggah dengan purpose lain ditolak 422 saat dipakai sebagai resume', function () {
        $company = Company::factory()->create();
        $user = recruitmentUser($company, null, recruitmentFullPermissions());
        Sanctum::actingAs($user);

        $foreignPurposeUpload = ChunkedUpload::factory()->create([
            'user_id' => $user->id,
            'purpose' => 'test',
            'status' => ChunkedUpload::STATUS_COMPLETED,
        ]);

        postJson('/api/job-applicants', [
            'job_vacancy_id' => recruitmentVacancy($company)->id,
            'name' => 'Rina Marlina',
            'email' => 'rina.marlina@example.com',
            'resume_upload_id' => $foreignPurposeUpload->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['resume_upload_id']);
    });
});

describe('katalog izin recruitment', function () {
    test('izin recruitment tanpa izin baca ditolak 403', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, []));

        getJson('/api/job-vacancies')->assertForbidden();
    });

    test('pengguna baca-saja tidak dapat menulis (403)', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, ['recruitment']));

        postJson('/api/job-vacancies', [
            'code' => 'LWG-2026-0201',
            'title' => 'Teknisi Produksi',
            'employment_type' => 'permanent',
        ])->assertForbidden();
    });

    test('migrasi izin recruitment idempoten: dijalankan dua kali tidak menggandakan baris', function () {
        $migration = require database_path('migrations/2027_02_01_000004_add_recruitment_permissions.php');

        $migration->up();
        $migration->up();

        expect(Permission::query()->where('name', 'recruitment')->count())->toBe(1)
            ->and(Permission::query()->where('name', 'like', 'recruitment.%')->count())->toBe(9);
    });

    test('migrasi izin recruitment down() hanya menghapus izinnya sendiri', function () {
        $migration = require database_path('migrations/2027_02_01_000004_add_recruitment_permissions.php');
        $unrelated = Permission::query()->create(['name' => 'hr_leave_unrelated_probe', 'display_name' => 'Probe']);

        $migration->up();
        $migration->down();

        expect(Permission::query()->where('name', 'like', 'recruitment%')->count())->toBe(0)
            ->and(Permission::query()->whereKey($unrelated->id)->exists())->toBeTrue();
    });

    test('PermissionSeeder mendaftarkan induk dan setiap anak recruitment dengan induk yang benar', function () {
        $this->seed(PermissionSeeder::class);

        $parent = Permission::query()->where('name', 'recruitment')->firstOrFail();

        foreach (['recruitment.vacancy.create', 'recruitment.applicant.edit', 'recruitment.offer.delete'] as $name) {
            expect(Permission::query()->where('name', $name)->value('parent_id'))->toBe($parent->id);
        }
    });
});

describe('penawaran kerja (job offer) lanjutan', function () {
    test('resource penawaran memuat pelamar dan lowongan terkait', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, recruitmentFullPermissions()));
        $vacancy = recruitmentVacancy($company, ['title' => 'Staf Akuntansi']);
        $applicant = recruitmentApplicant($vacancy, [
            'name' => 'Nurul Hidayati',
            'email' => 'nurul.hidayati@example.com',
            'stage' => 'offer',
        ]);

        $created = postJson('/api/job-offers', [
            'job_applicant_id' => $applicant->id,
            'salary' => 6500000,
        ])->assertCreated();

        expect($created->json('data.applicant.name'))->toBe('Nurul Hidayati')
            ->and($created->json('data.applicant.vacancy.title'))->toBe('Staf Akuntansi');

        $offer = JobOffer::query()->findOrFail($created->json('data.id'));

        getJson("/api/job-offers/{$offer->ulid}")
            ->assertOk()
            ->assertJsonPath('data.applicant.name', 'Nurul Hidayati')
            ->assertJsonPath('data.applicant.vacancy.title', 'Staf Akuntansi');

        getJson('/api/job-offers')
            ->assertOk()
            ->assertJsonPath('data.0.applicant.name', 'Nurul Hidayati')
            ->assertJsonPath('data.0.applicant.vacancy.title', 'Staf Akuntansi');
    });

    test('update dan show penawaran mengikuti perusahaan aktif', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, recruitmentFullPermissions()));
        $applicant = recruitmentApplicant(recruitmentVacancy($company), ['stage' => 'offer']);
        $offer = JobOffer::factory()->create(['company_id' => $company->id, 'job_applicant_id' => $applicant->id, 'salary' => 6000000]);

        getJson("/api/job-offers/{$offer->ulid}")->assertOk()->assertJsonPath('data.ulid', $offer->ulid);

        putJson("/api/job-offers/{$offer->ulid}", ['salary' => 6500000])
            ->assertOk();

        expect((float) $offer->refresh()->salary)->toBe(6500000.0);
    });

    test('penawaran perusahaan lain tidak dapat dibaca, diubah, atau dihapus (404)', function () {
        $companyA = Company::factory()->create();
        $companyB = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($companyA, null, recruitmentFullPermissions()));

        $applicantB = recruitmentApplicant(recruitmentVacancy($companyB), ['stage' => 'offer']);
        $foreign = JobOffer::factory()->create(['company_id' => $companyB->id, 'job_applicant_id' => $applicantB->id]);

        getJson("/api/job-offers/{$foreign->ulid}")->assertNotFound();
        putJson("/api/job-offers/{$foreign->ulid}", ['salary' => 1000000])->assertNotFound();
        deleteJson("/api/job-offers/{$foreign->ulid}")->assertNotFound();
    });

    test('index penawaran memfilter status dan tidak memuat penawaran perusahaan lain', function () {
        $companyA = Company::factory()->create();
        $companyB = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($companyA, null, recruitmentFullPermissions()));

        $applicantA = recruitmentApplicant(recruitmentVacancy($companyA), ['stage' => 'offer']);
        $draft = JobOffer::factory()->create(['company_id' => $companyA->id, 'job_applicant_id' => $applicantA->id, 'status' => 'draft']);
        $sent = JobOffer::factory()->create(['company_id' => $companyA->id, 'job_applicant_id' => $applicantA->id, 'status' => 'sent']);

        $applicantB = recruitmentApplicant(recruitmentVacancy($companyB), ['stage' => 'offer']);
        JobOffer::factory()->create(['company_id' => $companyB->id, 'job_applicant_id' => $applicantB->id, 'status' => 'draft']);

        $all = collect(getJson('/api/job-offers')->assertOk()->json('data'))->pluck('ulid');
        expect($all)->toContain($draft->ulid, $sent->ulid)->toHaveCount(2);

        $filtered = collect(getJson('/api/job-offers?status=sent')->assertOk()->json('data'))->pluck('ulid');
        expect($filtered)->toEqual(collect([$sent->ulid]));

        $empty = getJson('/api/job-offers?status=accepted')->assertOk()->json('data');
        expect($empty)->toBe([]);
    });
});

describe('filter index pelamar', function () {
    test('filter lowongan dan tahap mempersempit daftar pelamar', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, recruitmentFullPermissions()));

        $vacancyA = recruitmentVacancy($company);
        $vacancyB = recruitmentVacancy($company, ['code' => 'LWG-2026-0900']);
        $inA = recruitmentApplicant($vacancyA, ['stage' => 'screening', 'email' => 'a1@example.com']);
        recruitmentApplicant($vacancyA, ['stage' => 'interview', 'email' => 'a2@example.com']);
        recruitmentApplicant($vacancyB, ['stage' => 'screening', 'email' => 'b1@example.com']);

        $byVacancy = collect(getJson("/api/job-applicants?job_vacancy_id={$vacancyA->id}")->assertOk()->json('data'))->pluck('ulid');
        expect($byVacancy)->toHaveCount(2);

        $byStage = collect(getJson('/api/job-applicants?stage=screening')->assertOk()->json('data'))->pluck('ulid');
        expect($byStage)->toHaveCount(2)->toContain($inA->ulid);

        $combined = collect(getJson("/api/job-applicants?job_vacancy_id={$vacancyA->id}&stage=screening")->assertOk()->json('data'))->pluck('ulid');
        expect($combined)->toEqual(collect([$inA->ulid]));
    });

    test('filter dengan lowongan perusahaan lain mengembalikan daftar kosong (tanpa kebocoran)', function () {
        $companyA = Company::factory()->create();
        $companyB = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($companyA, null, recruitmentFullPermissions()));

        $foreignVacancy = recruitmentVacancy($companyB);
        recruitmentApplicant($foreignVacancy, ['email' => 'foreign.filter@example.com']);

        getJson("/api/job-applicants?job_vacancy_id={$foreignVacancy->id}")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    });
});

describe('transisi dan konversi lanjutan', function () {
    test('transisi dari tahap terminal ditolak 422 untuk tahap apa pun', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, recruitmentFullPermissions()));
        $applicant = recruitmentApplicant(recruitmentVacancy($company), ['stage' => 'withdrawn']);

        postJson("/api/job-applicants/{$applicant->ulid}/transition", ['stage' => 'applied'])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'recruitment.applicant_stage_terminal');

        expect($applicant->refresh()->stage)->toBe(JobApplicant::STAGE_WITHDRAWN);
    });

    test('transisi tahap di luar matriks dari applied ke offer ditolak 422 tanpa mengubah data', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, recruitmentFullPermissions()));
        $applicant = recruitmentApplicant(recruitmentVacancy($company), ['stage' => 'applied']);

        postJson("/api/job-applicants/{$applicant->ulid}/transition", ['stage' => 'offer'])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'recruitment.applicant_stage_invalid');

        expect($applicant->refresh()->stage)->toBe(JobApplicant::STAGE_APPLIED);
    });

    test('konversi ditolak 422 bila kode karyawan RCT sudah dipakai (tanpa menimpa data)', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, recruitmentFullPermissions()));
        $applicant = recruitmentApplicant(recruitmentVacancy($company), ['stage' => 'offer', 'email' => 'eko.prasetyo@example.com']);

        Employee::factory()->create(['employee_id' => 'RCT-' . $applicant->id, 'email' => 'lain.orang@example.com']);

        postJson("/api/job-applicants/{$applicant->ulid}/convert")
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'recruitment.applicant_employee_code_taken');

        expect($applicant->refresh()->converted_employee_id)->toBeNull()
            ->and($applicant->stage)->toBe('offer');
    });

    test('pelamar yang sudah dikonversi tidak dapat dihapus, dan vacancy yang dipakainya juga tidak', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, recruitmentFullPermissions()));
        $vacancy = recruitmentVacancy($company);
        $applicant = recruitmentApplicant($vacancy, ['stage' => 'offer', 'email' => 'fitri.anggraini@example.com']);

        postJson("/api/job-applicants/{$applicant->ulid}/convert")->assertOk();

        deleteJson("/api/job-applicants/{$applicant->ulid}")
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'recruitment.applicant_in_use');

        deleteJson("/api/job-vacancies/{$vacancy->ulid}")
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'recruitment.vacancy_in_use');
    });
});

describe('katalog izin recruitment lanjutan', function () {
    test('permission offer dan applicant hanya diberikan sesuai izin per entitas', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(recruitmentUser($company, null, ['recruitment', 'recruitment.offer.create']));

        $applicant = recruitmentApplicant(recruitmentVacancy($company), ['stage' => 'offer']);

        postJson('/api/job-offers', ['job_applicant_id' => $applicant->id, 'salary' => 5000000])->assertCreated();

        putJson("/api/job-applicants/{$applicant->ulid}", ['name' => 'Ubah Nama'])->assertForbidden();
        deleteJson("/api/job-applicants/{$applicant->ulid}")->assertForbidden();
    });

    test('permission recruitment.* yang didaftarkan migrasi punya nama unik dan dapat dicari', function () {
        $migration = require database_path('migrations/2027_02_01_000004_add_recruitment_permissions.php');
        $migration->up();

        $names = Permission::query()->where('name', 'like', 'recruitment%')->pluck('name');

        expect($names->count())->toBe($names->unique()->count())
            ->and($names)->toContain('recruitment', 'recruitment.vacancy.create', 'recruitment.applicant.edit', 'recruitment.offer.delete');
    });
});

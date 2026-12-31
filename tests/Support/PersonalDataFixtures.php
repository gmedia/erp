<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomFieldDefinition;
use App\Models\CustomFieldValue;
use App\Models\PersonalDataRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/**
 * Fixture bersama tes permintaan data pribadi (#2263). Dimuat lewat require_once dari berkas tes.
 */
const PDR_VIEW = ['personal_data_request'];
const PDR_PROCESS = [...PDR_VIEW, 'personal_data_request.process'];
const PDR_APPROVE = [...PDR_VIEW, 'personal_data_request.approve_deletion'];

function pdrCompany(): Company
{
    return Company::query()->orderByDesc('is_default')->orderBy('id')->first() ?? Company::factory()->create(['is_default' => true]);
}

/**
 * @param  list<string>  $permissions
 */
function pdrActAs(array $permissions, ?Company $company = null): User
{
    $user = createCompanyUser($company ?? pdrCompany(), $permissions);
    Sanctum::actingAs($user);

    return $user;
}

/**
 * @param  array<string, mixed>  $payload
 */
function pdrPost(PersonalDataRequest $request, string $step, array $payload = []): TestResponse
{
    return test()->postJson("/api/personal-data-requests/{$request->ulid}/{$step}", $payload);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function pdrPayload(string $subjectType, Model $subject, string $type, array $overrides = []): array
{
    return [
        'type' => $type,
        'subject_type' => $subjectType,
        'subject_id' => $subject->getKey(),
        'requester_relation' => 'self',
        'requester_name' => 'Ratna Kusumawati',
        'requester_contact' => 'ratna.kusumawati@example.com',
        'description' => 'Mohon diproses sesuai permintaan.',
        ...$overrides,
    ];
}

/**
 * Permintaan yang dicatat dan diperiksa petugas proses, lewat API.
 */
function pdrVerified(string $subjectType, Model $subject, string $type): PersonalDataRequest
{
    pdrActAs(PDR_PROCESS);
    $ulid = test()->postJson('/api/personal-data-requests', pdrPayload($subjectType, $subject, $type))
        ->assertCreated()
        ->json('data.ulid');
    $request = PersonalDataRequest::query()->where('ulid', $ulid)->firstOrFail();
    pdrPost($request, 'verify', ['verification_note' => 'KTP ditunjukkan langsung, nama dan foto cocok.'])->assertOk();

    return $request->refresh();
}

/**
 * Penghapusan sampai selesai: dicatat dan diperiksa satu orang, disetujui dan dilaksanakan orang lain.
 */
function pdrDelete(string $subjectType, Model $subject): PersonalDataRequest
{
    $request = pdrVerified($subjectType, $subject, PersonalDataRequest::TYPE_DELETION);
    pdrActAs(PDR_APPROVE);
    pdrPost($request, 'approve', ['documents_archived' => true])->assertOk();
    pdrPost($request, 'execute')->assertOk()->assertJsonPath('data.status', 'completed');

    return $request->refresh();
}

/**
 * @param  array<string, mixed>  $attributes
 */
function pdrCustomer(array $attributes = []): Customer
{
    return Customer::factory()->active()->create([
        'name' => 'Ratna Kusumawati',
        'email' => 'ratna.kusumawati@example.com',
        'phone' => '081377788899',
        'address' => 'Jalan Kenanga 17, Semarang',
        'notes' => 'Hubungi sore hari.',
        'npwp_16' => '3374015501900002',
        'nik' => '3374015501900001',
        'tax_address' => 'Jalan Kenanga 17, Semarang',
        ...$attributes,
    ]);
}

function pdrCustomField(string $entity, Model $record, string $value): CustomFieldValue
{
    $definition = CustomFieldDefinition::factory()->create([
        'company_id' => pdrCompany()->id,
        'entity' => $entity,
        'label' => 'Nama ibu kandung',
    ]);

    return CustomFieldValue::query()->create([
        'custom_field_definition_id' => $definition->id,
        'entity' => $entity,
        'entity_id' => $record->getKey(),
        'value_text' => $value,
    ]);
}

/**
 * Isi mentah tabel, untuk membuktikan barisnya tidak berubah satu byte pun.
 *
 * @param  list<string>  $tables
 */
function pdrRawRows(array $tables): string
{
    return json_encode(
        array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()->all(), $tables),
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
    );
}

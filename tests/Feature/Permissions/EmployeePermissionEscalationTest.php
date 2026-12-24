<?php

use App\Models\Company;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\SecurityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('permissions');

/**
 * @param  list<string>  $names
 * @return list<int>
 */
function epePermissionIds(array $names): array
{
    return array_map(fn (string $name): int => Permission::query()->firstOrCreate(
        ['name' => $name],
        ['display_name' => Str::headline($name)],
    )->id, $names);
}

/**
 * @return list<string>
 */
function epeHeld(Employee $employee): array
{
    return $employee->permissions()->orderBy('name')->pluck('name')->all();
}

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->employee = Employee::factory()->create();
    Employment::factory()->create(['employee_id' => $this->employee->id, 'company_id' => $this->company->id, 'branch_id' => null]);

    // Pelaku tidak punya `period_closing.edit`, tetapi karyawan sudah memegangnya.
    $this->employee->permissions()->sync(epePermissionIds(['customer', 'period_closing.edit']));
    $this->url = "/api/employees/{$this->employee->ulid}/permissions";

    Sanctum::actingAs(createCompanyUser($this->company, ['user', 'user.edit', 'sales_order', 'customer']));
});

test('izin yang tidak dimiliki pelaku tidak bisa diberikan lewat simpan izin', function () {
    $response = postJson($this->url, [
        'permissions' => epePermissionIds(['customer', 'period_closing.edit', 'sales_order', 'journal_entry']),
    ])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission_preset.escalation_forbidden');

    // Ditolak seluruhnya: `sales_order` yang sah pun tidak ikut tersimpan.
    expect($response->json('message'))->toContain('Journal Entry')->not->toContain('Period Closing')
        ->and(epeHeld($this->employee))->toBe(['customer', 'period_closing.edit'])
        ->and(SecurityLog::query()->count())->toBe(0);
});

test('pesan penolakan mengikuti bahasa pengguna', function (string $locale) {
    postJson($this->url, ['permissions' => epePermissionIds(['journal_entry'])], ['X-Locale' => $locale])
        ->assertForbidden()
        ->assertJsonPath('message', __('permission_presets.escalation_forbidden', ['count' => '1', 'permissions' => 'Journal Entry'], $locale));
})->with(['en', 'id']);

test('pelaku tidak bisa menaikkan izinnya sendiri', function () {
    $actor = auth()->user()->employee;

    postJson("/api/employees/{$actor->ulid}/permissions", [
        'permissions' => epePermissionIds(['user', 'user.edit', 'sales_order', 'customer', 'journal_entry']),
    ])->assertForbidden();

    expect($actor->hasPermission('journal_entry'))->toBeFalse();
});

test('pelaku yang memiliki semua izin yang diminta berhasil menyimpan', function () {
    $this->employee->permissions()->detach();

    postJson($this->url, ['permissions' => epePermissionIds(['customer', 'sales_order'])])->assertOk();

    expect(epeHeld($this->employee))->toBe(['customer', 'sales_order']);
});

test('izin lebih tinggi yang sudah dipegang karyawan boleh dipertahankan saat izin lain diubah', function () {
    postJson($this->url, ['permissions' => epePermissionIds(['period_closing.edit', 'sales_order'])])->assertOk();

    $log = SecurityLog::query()->where('event', SecurityLog::EVENT_ROLE_CHANGED)->sole();

    expect(epeHeld($this->employee))->toBe(['period_closing.edit', 'sales_order'])
        ->and($log->metadata)->toBe([
            'employee_id' => $this->employee->id,
            'added' => epePermissionIds(['sales_order']),
            'removed' => epePermissionIds(['customer']),
        ]);
});

test('izin yang tidak dimiliki pelaku boleh dicabut tetapi tidak bisa diberikan lagi', function () {
    postJson($this->url, ['permissions' => epePermissionIds(['customer'])])->assertOk();

    $log = SecurityLog::query()->where('event', SecurityLog::EVENT_ROLE_CHANGED)->sole();

    expect(epeHeld($this->employee))->toBe(['customer'])
        ->and($log->metadata['added'])->toBe([])
        ->and($log->metadata['removed'])->toBe(epePermissionIds(['period_closing.edit']));

    postJson($this->url, ['permissions' => epePermissionIds(['customer', 'period_closing.edit'])])->assertForbidden();

    expect(epeHeld($this->employee))->toBe(['customer']);
});

test('data pivot bersarang tidak bisa menyelundupkan izin lain', function () {
    // sync() memakai kunci sebagai id dan menimpa kolom pivot dengan isi array.
    [$held, $target] = epePermissionIds(['sales_order', 'journal_entry']);

    postJson($this->url, ['permissions' => [$held => ['permission_id' => $target]]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors("permissions.{$held}");

    expect(epeHeld($this->employee))->toBe(['customer', 'period_closing.edit']);
});

test('id ganda tidak mencatat perubahan izin yang tidak terjadi', function () {
    [$customer, $closing] = epePermissionIds(['customer', 'period_closing.edit']);

    postJson($this->url, ['permissions' => [$customer, (string) $customer, $closing]])->assertOk();

    expect(SecurityLog::query()->count())->toBe(0);
});

<?php

use App\Models\ChunkedUpload;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)->in('Feature', 'Unit');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Chunk upload yang sudah complete milik pengguna, dengan isi berkas nyata di disk
 * fake (token siap dipakai promote). Dibuat per pemanggilan agar test tetap mandiri.
 */
function completedChunkedUpload(
    User $owner,
    string $purpose,
    string $originalName = 'foto.jpg',
    string $mimeType = 'image/jpeg',
    string $bytes = 'image-bytes',
): ChunkedUpload {
    $upload = ChunkedUpload::factory()->completed($mimeType)->create([
        'user_id' => $owner->id,
        'purpose' => $purpose,
        'original_name' => $originalName,
        'total_size' => strlen($bytes),
        'total_chunks' => 1,
        'received_chunks' => 1,
    ]);

    $path = 'tmp/uploads/' . $upload->id;
    Storage::disk('local')->put($path, $bytes);
    $upload->update(['stored_path' => $path]);

    return $upload;
}

/**
 * Create a test user with specific permissions.
 *
 * @param  array<string>  $permissionNames
 */
function createTestUserWithPermissions(array $permissionNames = []): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create([
        'user_id' => $user->id,
    ]);

    if (! empty($permissionNames)) {
        $permissions = [];
        foreach ($permissionNames as $name) {
            $permissions[] = Permission::firstOrCreate(
                ['name' => $name],
                ['display_name' => ucwords(str_replace(['.', '-'], ' ', $name))]
            )->id;
        }
        $employee->permissions()->sync($permissions);
    }

    return $user;
}

/**
 * Pengguna ber-izin dengan penempatan aktif di $company tanpa cabang, jadi tidak terkena batas cabang.
 *
 * @param  array<string>  $permissionNames
 */
function createCompanyUser(Company $company, array $permissionNames = []): User
{
    $user = createTestUserWithPermissions($permissionNames);
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $company->id,
        'branch_id' => null,
    ]);

    return $user;
}

// Helper akuntansi bersama (COA + periode untuk jurnal GR, Issue #416).
require_once __DIR__ . '/Support/AccountingFixtures.php';
require_once __DIR__ . '/Support/WmsPickFixtures.php';
// Fixture sinkronisasi pemindaian RF WMS offline (Track 7C PR2, #1587); bergantung pada WmsPickFixtures.
require_once __DIR__ . '/Support/WmsOfflineScanFixtures.php';
require_once __DIR__ . '/Support/BhcFixtures.php';
require_once __DIR__ . '/Support/Translations.php';
// Fixture penilaian kinerja (T6D-PR3, #1393).
require_once __DIR__ . '/Support/PerformanceAppraisalFixtures.php';

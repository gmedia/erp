<?php

use App\Models\Employee;
use App\Models\EmployeeHrProfile;
use App\Models\Employment;
use App\Models\JobApplicant;
use App\Models\PersonalDataRequest;
use App\Models\PortalAccount;
use App\Models\Supplier;
use App\Models\TaxInvoice;
use App\Models\User;
use Database\Factories\EmployeeHrProfileFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

require_once __DIR__ . '/../../Support/PersonalDataFixtures.php';

uses(RefreshDatabase::class)->group('personal-data-requests');

beforeEach(function () {
    $this->withHeader('X-Locale', 'en');
});

/**
 * @return array<string, list<list<mixed>>> judul lembar tanpa nomor => baris
 */
function pdrExportSheets(PersonalDataRequest $request): array
{
    $response = pdrPost($request, 'export')->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('no-store');

    $path = tempnam(sys_get_temp_dir(), 'pdr') . '.xlsx';
    file_put_contents($path, $response->getContent());
    $sheets = [];
    foreach (IOFactory::load($path)->getAllSheets() as $sheet) {
        $sheets[preg_replace('/^\d+\. /', '', $sheet->getTitle())] = $sheet->toArray();
    }
    unlink($path);

    return $sheets;
}

it('exports a customer with one sheet per table and records the download', function () {
    $customer = pdrCustomer(['notes' => '=HYPERLINK("https://example.com")']);
    pdrCustomField('customers', $customer, 'Sri Wahyuni');
    PortalAccount::query()->create([
        'company_id' => $customer->company_id,
        'portal_type' => PortalAccount::TYPE_CUSTOMER,
        'customer_id' => $customer->id,
        'name' => 'Ratna Portal',
        'email' => 'portal.ratna@example.com',
        'password' => 'rahasia-sekali',
        'is_active' => true,
    ]);
    TaxInvoice::factory()->create(['counterparty_name' => 'Orang Lain Sama Sekali']);

    $request = pdrVerified('customer', $customer, 'access');
    pdrPost($request, 'complete')->assertUnprocessable()->assertJsonPath('error_code', 'personal_data.export_required');

    $sheets = pdrExportSheets($request);

    expect($sheets)->toHaveKeys(['Summary', 'Customer record', 'Custom fields', 'Portal accounts', 'Personal data requests'])
        ->and($sheets['Customer record'][1])->toContain('Ratna Kusumawati', '3374015501900001', '081377788899', '=HYPERLINK("https://example.com")')
        ->and($sheets['Custom fields'][1])->toContain('Nama ibu kandung', 'Sri Wahyuni')
        ->and($sheets['Portal accounts'][1])->toContain('portal.ratna@example.com')
        ->and(json_encode($sheets))->not->toContain('Orang Lain')
        ->not->toContain((string) PortalAccount::query()->value('password'));

    expect($request->refresh()->exported_at)->not->toBeNull()->and($request->exported_by)->not->toBeNull();
    pdrPost($request, 'complete')->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.requester_name', null);
    pdrPost($request, 'export')->assertUnprocessable()->assertJsonPath('error_code', 'personal_data.invalid_status');
});

it('exports an employee with readable identity numbers but without hashes or secrets', function () {
    $user = User::factory()->create(['name' => 'Bagas Pramudya', 'email' => 'bagas.login@example.com']);
    $employee = Employee::factory()->create(['name' => 'Bagas Pramudya', 'user_id' => $user->id]);
    Employment::factory()->create(['employee_id' => $employee->id, 'company_id' => pdrCompany()->id, 'salary' => '8250000.00']);
    $profile = EmployeeHrProfile::factory()->create([
        'employee_id' => $employee->id,
        ...EmployeeHrProfileFactory::piiColumns('nik', '3374011203880003'),
        ...EmployeeHrProfileFactory::piiColumns('bank_account_number', '0012345678'),
    ]);

    $sheets = pdrExportSheets(pdrVerified('employee', $employee, 'access'));
    $all = json_encode($sheets);

    expect($sheets['HR profile'][1])->toContain('3374011203880003', '0012345678')
        ->and($sheets['Employment history'][1])->toContain('8250000.00')
        ->and($sheets['Login account'][1])->toContain('bagas.login@example.com')
        ->and($all)->not->toContain($profile->nik_hash)
        ->not->toContain((string) $user->password);
});

it('exports a supplier and a job applicant', function () {
    $supplier = Supplier::factory()->create(['name' => 'Haryo Wicaksono', 'nik' => '3374019876540001']);
    $applicant = JobApplicant::factory()->create(['name' => 'Laras Ayuningtyas', 'notes' => 'Lancar berbahasa Jepang', 'company_id' => pdrCompany()->id]);

    expect(pdrExportSheets(pdrVerified('supplier', $supplier, 'access'))['Supplier record'][1])->toContain('Haryo Wicaksono', '3374019876540001')
        ->and(pdrExportSheets(pdrVerified('job_applicant', $applicant, 'access'))['Job application'][1])
        ->toContain('Laras Ayuningtyas', 'Lancar berbahasa Jepang');
});

it('preloads custom field definitions once when exporting multiple custom field values', function () {
    $customer = pdrCustomer();
    pdrCustomField('customers', $customer, 'Nilai pertama');
    pdrCustomField('customers', $customer, 'Nilai kedua');
    $request = pdrVerified('customer', $customer, 'access');

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $sheets = pdrExportSheets($request);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    $definitionQueries = collect($queries)
        ->filter(fn (array $query): bool => str_contains($query['query'], 'custom_field_definitions'))
        ->count();

    expect($definitionQueries)->toBe(1)
        ->and($sheets['Custom fields'])->toHaveCount(3)
        ->and($sheets['Custom fields'][1])->toContain('Nama ibu kandung', 'Nilai pertama')
        ->and($sheets['Custom fields'][2])->toContain('Nama ibu kandung', 'Nilai kedua');
});

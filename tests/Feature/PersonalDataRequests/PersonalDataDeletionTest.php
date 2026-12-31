<?php

use App\Models\ArReceipt;
use App\Models\Asset;
use App\Models\AttendanceRecord;
use App\Models\BiometricAttendanceLog;
use App\Models\BiometricDevice;
use App\Models\Branch;
use App\Models\CashAdvance;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomFieldValue;
use App\Models\Employee;
use App\Models\EmployeeHrProfile;
use App\Models\Employment;
use App\Models\JobApplicant;
use App\Models\JobOffer;
use App\Models\JournalEntry;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\PersonalDataRequest;
use App\Models\PortalAccount;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\SecurityLog;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\TaxInvoice;
use App\Models\User;
use App\Models\VehicleDriver;
use App\Models\WithholdingTaxSlip;
use App\Support\Privacy\PersonalDataColumn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;

use function Pest\Laravel\getJson;

require_once __DIR__ . '/../../Support/PersonalDataFixtures.php';
require_once __DIR__ . '/../../Support/DocumentPdfFixtures.php';

uses(RefreshDatabase::class)->group('personal-data-requests');

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
});

/** Tabel yang tidak boleh berubah sama sekali. */
const PDR_FISCAL_TABLES = [
    'tax_invoices', 'withholding_tax_slips', 'customer_invoices', 'supplier_bills', 'ar_receipts', 'journal_entries',
    'journal_entry_lines', 'payroll_runs', 'payroll_items',
];

/**
 * Karyawan yang sudah berhenti.
 */
function pdrFormerEmployee(): Employee
{
    $user = User::factory()->create(['name' => 'Bagas Pramudya', 'email' => 'bagas.login@example.com']);
    $employee = Employee::factory()->create([
        'employee_id' => 'KRY-0815',
        'name' => 'Bagas Pramudya',
        'email' => 'bagas.pramudya@example.com',
        'phone' => '081299911122',
        'user_id' => $user->id,
    ]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => pdrCompany()->id,
        'termination_date' => now()->subMonth()->toDateString(),
    ]);

    return $employee;
}

/**
 * @param  list<string>  $values
 */
function pdrExpectNowhere(array $values, array $tables): void
{
    $rows = pdrRawRows($tables);

    foreach ($values as $value) {
        expect(str_contains($rows, $value))->toBeFalse("Nilai lama masih ada: {$value}");
    }
}

it('anonymises a customer and leaves fiscal records byte-identical', function () {
    $customer = pdrCustomer();
    pdrCustomField('customers', $customer, 'Sri Wahyuni');
    $portal = PortalAccount::query()->create([
        'company_id' => $customer->company_id,
        'portal_type' => PortalAccount::TYPE_CUSTOMER,
        'customer_id' => $customer->id,
        'name' => 'Ratna Kusumawati',
        'email' => 'portal.ratna@example.com',
        'password' => 'rahasia-sekali',
        'is_active' => true,
    ]);
    $portal->createToken('portal');
    $journal = JournalEntry::factory()->create(['description' => 'Penjualan kepada Ratna Kusumawati']);
    $invoice = CustomerInvoice::factory()->paid()->create(['customer_id' => $customer->id, 'journal_entry_id' => $journal->id]);
    ArReceipt::factory()->create(['customer_id' => $customer->id, 'status' => 'reconciled', 'total_unallocated' => 0]);
    $taxInvoice = TaxInvoice::factory()->create([
        'source_id' => $invoice->id,
        'counterparty_name' => 'Ratna Kusumawati',
        'counterparty_nik' => '3374015501900001',
        'counterparty_address' => 'Jalan Kenanga 17, Semarang',
    ]);
    WithholdingTaxSlip::factory()->create(['customer_invoice_id' => $invoice->id, 'counterparty_name' => 'Ratna Kusumawati']);
    DB::table('customer_invoice_reminders')->insert([
        'customer_invoice_id' => $invoice->id, 'due_date' => '2026-05-01', 'stage' => 1, 'days_overdue' => 3,
        'amount_due' => 1000, 'recipient_email' => 'ratna.kusumawati@example.com', 'status' => 'sent',
    ]);
    $other = Customer::factory()->active()->create(['name' => 'Ratna Kusumawati', 'email' => 'ratna.lain@example.com']);
    $otherBefore = json_encode($other->refresh()->getAttributes());
    $before = pdrRawRows(PDR_FISCAL_TABLES);

    $request = pdrDelete('customer', $customer);

    expect(pdrRawRows(PDR_FISCAL_TABLES))->toBe($before)
        ->and($taxInvoice->refresh()->counterparty_name)->toBe('Ratna Kusumawati')
        ->and(json_encode($other->refresh()->getAttributes()))->toBe($otherBefore);

    $customer->refresh();
    expect($customer->name)->toBe("ANON-CUSTOMERS-{$customer->id}")
        ->and($customer->email)->toBe("anon-customers-{$customer->id}@anonymised.invalid")
        ->and($customer->address)->toBe(PersonalDataColumn::PLACEHOLDER)
        ->and($customer->only(['phone', 'notes', 'npwp_16', 'nik', 'tax_address']))->each->toBeNull()
        ->and($customer->status)->toBe('inactive')
        ->and($customer->payment_reminders_enabled)->toBeFalse();

    $portal->refresh();
    expect($portal->is_active)->toBeFalse()
        ->and(Hash::check('rahasia-sekali', $portal->password))->toBeFalse()
        ->and($portal->tokens()->count())->toBe(0)
        ->and(CustomFieldValue::query()->where('entity_id', $customer->id)->sole()->value_text)->toBeNull();
    pdrExpectNowhere(
        ['portal.ratna@example.com', 'ratna.kusumawati@example.com', 'Sri Wahyuni', '081377788899'],
        ['customers', 'portal_accounts', 'custom_field_values', 'customer_invoice_reminders', 'activity_log'],
    );

    $kept = collect($request->result['kept'])->pluck('reason', 'table');
    expect($kept['tax_invoices'])->toBe('bookkeeping')
        ->and($kept['customer_invoices'])->toBe('bookkeeping')
        ->and($kept['withholding_tax_slips'])->toBe('bookkeeping')
        ->and($kept['journal_entries'])->toBe('bookkeeping');
});

it('replaces personal values in the audit log but keeps the row, actor, time, and field names', function () {
    $customer = pdrCustomer();
    $actor = User::factory()->create();
    $invoice = CustomerInvoice::factory()->paid()->create(['customer_id' => $customer->id]);
    $taxInvoice = TaxInvoice::factory()->create(['source_id' => $invoice->id, 'counterparty_name' => 'Ratna Kusumawati']);
    $unrelated = TaxInvoice::factory()->create(['counterparty_name' => 'Pihak Tidak Terkait']);
    Activity::query()->delete();

    $write = fn (string $type, int $id, string $description, array $changes) => Activity::query()->create([
        'log_name' => 'finance', 'event' => 'updated', 'description' => $description,
        'subject_type' => $type, 'subject_id' => $id, 'causer_type' => User::class, 'causer_id' => $actor->id,
        'attribute_changes' => $changes, 'created_at' => '2026-01-10 08:00:00',
    ]);
    $master = $write(Customer::class, $customer->id, 'Mengubah Ratna Kusumawati', [
        'attributes' => ['name' => 'Ratna Kusumawati', 'phone' => '081377788899', 'status' => 'active', 'notes' => null],
        'old' => ['name' => 'Ratna Kusuma', 'phone' => '0811000111', 'status' => 'inactive', 'notes' => null],
    ]);
    $tax = $write(TaxInvoice::class, $taxInvoice->id, 'updated', ['attributes' => ['counterparty_name' => 'Ratna Kusumawati', 'ppn_idr' => '11000.00']]);
    $email = $write(CustomerInvoice::class, $invoice->id, 'document_email.sent', ['attributes' => ['document_number' => 'INV-1', 'to' => 'keuangan.ratna@example.com', 'cc' => '']]);
    $write(TaxInvoice::class, $unrelated->id, 'updated', ['attributes' => ['counterparty_name' => 'Pihak Tidak Terkait']]);

    pdrDelete('customer', $customer);

    $masked = PersonalDataColumn::PLACEHOLDER;
    expect($master->refresh()->attribute_changes->all())->toBe([
        'attributes' => ['name' => $masked, 'phone' => $masked, 'status' => 'active', 'notes' => null],
        'old' => ['name' => $masked, 'phone' => $masked, 'status' => 'inactive', 'notes' => null],
    ])
        ->and($master->description)->toBe("Mengubah {$masked}")
        ->and($master->causer_id)->toBe($actor->id)
        ->and($master->created_at->format('Y-m-d H:i:s'))->toBe('2026-01-10 08:00:00')
        ->and($tax->refresh()->attribute_changes->all())->toBe(['attributes' => ['counterparty_name' => $masked, 'ppn_idr' => '11000.00']])
        ->and($email->refresh()->attribute_changes['attributes']['to'])->toBe($masked)
        ->and($email->attribute_changes['attributes']['document_number'])->toBe('INV-1');

    // Tidak ada baris baru selain pembuatan akun petugas uji: anonimisasi sendiri tidak menulis audit log.
    expect(Activity::query()->where('subject_type', '!=', User::class)->count())->toBe(4)
        ->and(DB::table('activity_log')->get()->toJson())->toContain('Pihak Tidak Terkait')->not->toContain('Kusuma');
});

it('scrubs only personal identifiers in audit descriptions and leaves other entries and JSON strings intact', function () {
    $customer = pdrCustomer([
        'notes' => 'COD',
        'phone' => '021',
        'address' => 'Jakarta',
        'tax_address' => 'Jakarta',
    ]);
    $actor = User::factory()->create();
    $invoice = CustomerInvoice::factory()->paid()->create(['customer_id' => $customer->id]);
    Activity::query()->delete();

    $write = fn (string $type, int $id, string $description, array $changes = []) => Activity::query()->create([
        'log_name' => 'finance', 'event' => 'updated', 'description' => $description,
        'subject_type' => $type, 'subject_id' => $id, 'causer_type' => User::class, 'causer_id' => $actor->id,
        'attribute_changes' => $changes, 'created_at' => '2026-01-10 08:00:00',
    ]);
    $documentEntry = $write(CustomerInvoice::class, $invoice->id, 'Invoice INV/021/2026 created', [
        'attributes' => ['invoice_number' => 'INV/021/2026', 'to' => 'keuangan@example.com', 'memo' => 'Kirim ke Jakarta, catatan COD'],
    ]);
    $ownEntry = $write(Customer::class, $customer->id, 'Pemilik Ratna Kusumawati email ratna.kusumawati@example.com NIK 3374015501900001 NPWP 3374015501900002', [
        'attributes' => ['name' => 'Ratna Kusumawati', 'nik' => '3374015501900001'],
    ]);
    $longNumberEntry = $write(Customer::class, $customer->id, 'Nomor gabungan 99337401550190000199 dan tanggal 2026-01-10');

    pdrDelete('customer', $customer);

    $masked = PersonalDataColumn::PLACEHOLDER;
    expect($documentEntry->refresh()->description)->toBe('Invoice INV/021/2026 created')
        ->and($documentEntry->attribute_changes->all())->toBe([
            'attributes' => ['invoice_number' => 'INV/021/2026', 'to' => $masked, 'memo' => 'Kirim ke Jakarta, catatan COD'],
        ])
        ->and($ownEntry->refresh()->description)->toBe("Pemilik {$masked} email {$masked} NIK {$masked} NPWP {$masked}")
        ->and($ownEntry->attribute_changes->all())->toBe(['attributes' => ['name' => $masked, 'nik' => $masked]])
        ->and($longNumberEntry->refresh()->description)->toBe('Nomor gabungan 99337401550190000199 dan tanggal 2026-01-10');
});

it('clears only security logs of the subject own user and never rows linked by attempted email alone', function () {
    $employee = pdrFormerEmployee();
    $user = $employee->user;
    $otherUser = User::factory()->create(['email' => 'petugas.lain@example.com']);

    $own = SecurityLog::factory()->create([
        'user_id' => $user->id, 'attempted_email' => 'bagas.login@example.com',
        'ip_address' => '203.0.113.9', 'user_agent' => 'BrowserSendiri/1.0', 'metadata' => ['device' => 'sendiri'],
    ]);
    $otherWithSameEmail = SecurityLog::factory()->create([
        'user_id' => $otherUser->id, 'attempted_email' => 'bagas.login@example.com',
        'ip_address' => '198.51.100.20', 'user_agent' => 'BrowserLain/2.0', 'metadata' => ['device' => 'lain'],
    ]);
    $anonymousWithSameEmail = SecurityLog::factory()->failed('bagas.login@example.com')->create([
        'ip_address' => '198.51.100.21', 'user_agent' => 'BrowserAnonim/3.0', 'metadata' => ['reason' => 'salah kata sandi'],
    ]);

    pdrDelete('employee', $employee);

    expect($own->refresh()->only(['attempted_email', 'ip_address', 'user_agent', 'metadata']))->toBe([
        'attempted_email' => null, 'ip_address' => null, 'user_agent' => null, 'metadata' => null,
    ])
        ->and($own->event)->toBe(SecurityLog::EVENT_LOGIN_SUCCESS)
        ->and($otherWithSameEmail->refresh()->only(['user_id', 'attempted_email', 'ip_address', 'user_agent', 'metadata']))->toBe([
            'user_id' => $otherUser->id, 'attempted_email' => 'bagas.login@example.com',
            'ip_address' => '198.51.100.20', 'user_agent' => 'BrowserLain/2.0', 'metadata' => ['device' => 'lain'],
        ])
        ->and($anonymousWithSameEmail->refresh()->only(['user_id', 'attempted_email', 'ip_address', 'user_agent', 'metadata']))->toBe([
            'user_id' => null, 'attempted_email' => 'bagas.login@example.com',
            'ip_address' => '198.51.100.21', 'user_agent' => 'BrowserAnonim/3.0', 'metadata' => ['reason' => 'salah kata sandi'],
        ]);
});

it('scopes employee child row deletion and preview to the request company while keeping shared profiles', function () {
    $companyA = pdrCompany();
    $companyB = Company::factory()->create(['is_default' => false]);
    $branchA = Branch::factory()->create(['company_id' => $companyA->id]);
    $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
    $employee = pdrFormerEmployee();

    $leaveA = LeaveRequest::factory()->create([
        'employee_id' => $employee->id, 'company_id' => $companyA->id, 'branch_id' => $branchA->id,
        'reason' => 'Cuti tahunan perusahaan A', 'rejection_reason' => 'Catatan A',
    ]);
    $leaveB = LeaveRequest::factory()->create([
        'employee_id' => $employee->id, 'company_id' => $companyB->id, 'branch_id' => $branchB->id,
        'reason' => 'Cuti tahunan perusahaan B', 'rejection_reason' => 'Catatan B',
    ]);
    $overtimeA = OvertimeRequest::factory()->create([
        'employee_id' => $employee->id, 'company_id' => $companyA->id, 'branch_id' => $branchA->id,
        'reason' => 'Lembur tutup buku A',
    ]);
    $overtimeB = OvertimeRequest::factory()->create([
        'employee_id' => $employee->id, 'company_id' => $companyB->id, 'branch_id' => $branchB->id,
        'reason' => 'Lembur tutup buku B',
    ]);
    $attendanceA = AttendanceRecord::factory()->create([
        'employee_id' => $employee->id, 'company_id' => $companyA->id, 'branch_id' => $branchA->id,
        'attendance_date' => '2026-06-01', 'notes' => 'Catatan hadir A',
    ]);
    $attendanceB = AttendanceRecord::factory()->create([
        'employee_id' => $employee->id, 'company_id' => $companyB->id, 'branch_id' => $branchB->id,
        'attendance_date' => '2026-06-02', 'notes' => 'Catatan hadir B',
    ]);
    EmployeeHrProfile::factory()->create(['employee_id' => $employee->id, 'company_id' => $companyB->id, 'bank_account_holder' => 'Bagas Pramudya']);

    $request = pdrVerified('employee', $employee, 'deletion');
    pdrActAs(PDR_VIEW, $companyA);
    $preview = getJson("/api/personal-data-requests/{$request->ulid}/preview")->assertOk()->json('data');

    expect(collect($preview['anonymised'])->firstWhere('table', 'leave_requests')['rows'])->toBe(1)
        ->and(collect($preview['anonymised'])->firstWhere('table', 'overtime_requests')['rows'])->toBe(1)
        ->and(collect($preview['anonymised'])->firstWhere('table', 'attendance_records')['rows'])->toBe(1)
        ->and(collect($preview['kept'])->firstWhere('table', 'leave_requests')['rows'])->toBe(1);

    pdrActAs(PDR_APPROVE, $companyA);
    pdrPost($request, 'approve', ['documents_archived' => true])->assertOk();
    pdrPost($request, 'execute')->assertOk()->assertJsonPath('data.status', 'completed');

    expect($leaveA->refresh()->reason)->toBe(PersonalDataColumn::PLACEHOLDER)
        ->and($leaveA->rejection_reason)->toBeNull()
        ->and($overtimeA->refresh()->reason)->toBe(PersonalDataColumn::PLACEHOLDER)
        ->and($attendanceA->refresh()->notes)->toBeNull()
        ->and($leaveB->refresh()->reason)->toBe('Cuti tahunan perusahaan B')
        ->and($leaveB->rejection_reason)->toBe('Catatan B')
        ->and($overtimeB->refresh()->reason)->toBe('Lembur tutup buku B')
        ->and($attendanceB->refresh()->notes)->toBe('Catatan hadir B')
        // Profil HR karyawan dibagi lintas perusahaan (satu profil per employee_id) sehingga tetap dianonimkan.
        ->and(DB::table('employee_hr_profiles')->where('employee_id', $employee->id)->value('bank_account_holder'))->toBeNull();
});

it('anonymises an employee, the linked login, HR profile, biometrics, and files', function () {
    $employee = pdrFormerEmployee();
    $user = $employee->user;
    $user->createToken('web');
    $profile = EmployeeHrProfile::factory()->create(['employee_id' => $employee->id, 'bank_account_holder' => 'Bagas Pramudya']);
    $device = BiometricDevice::factory()->create(['company_id' => pdrCompany()->id]);
    $punch = BiometricAttendanceLog::factory()->create(['biometric_device_id' => $device->id, 'company_id' => $device->company_id, 'employee_id' => $employee->id, 'employee_code' => 'KRY-0815', 'raw_payload' => ['name' => 'Bagas Pramudya']]);
    $oldHash = $punch->dedupe_hash;
    VehicleDriver::factory()->create(['employee_id' => $employee->id, 'license_number' => 'SIM-7788990']);
    SecurityLog::factory()->create(['user_id' => $user->id, 'attempted_email' => 'bagas.login@example.com', 'ip_address' => '203.0.113.9']);
    DB::table('approval_audit_logs')->insert([
        'approvable_type' => LeaveRequest::class, 'approvable_id' => 1, 'event' => 'step_approved',
        'actor_user_id' => $user->id, 'ip_address' => '203.0.113.9', 'user_agent' => 'Mozilla/5.0',
    ]);
    Storage::disk('public')->put('hr/leave-attachments/surat.pdf', 'surat sakit');
    $leave = LeaveRequest::factory()->create(['employee_id' => $employee->id, 'reason' => 'Rawat inap', 'attachment_path' => 'hr/leave-attachments/surat.pdf']);
    $upload = completedChunkedUpload($user, 'recruitment_resume', 'CV Bagas Pramudya.pdf', 'application/pdf');
    Storage::disk('local')->put('recruitment/resumes/cv.pdf', 'cv');
    $applicant = JobApplicant::factory()->create([
        'name' => 'Bagas Pramudya', 'company_id' => pdrCompany()->id, 'converted_employee_id' => $employee->id,
        'resume_path' => 'recruitment/resumes/cv.pdf', 'resume_upload_id' => $upload->id,
    ]);
    $applicant->forceFill(['stage' => JobApplicant::STAGE_HIRED])->save();
    $run = PayrollRun::factory()->create(['status' => PayrollRun::STATUS_PAID]);
    PayrollItem::factory()->create(['payroll_run_id' => $run->id, 'employee_id' => $employee->id, 'bank_account_holder' => 'Bagas Pramudya']);
    $before = pdrRawRows(PDR_FISCAL_TABLES);

    $request = pdrDelete('employee', $employee);

    expect(pdrRawRows(PDR_FISCAL_TABLES))->toBe($before)
        ->and($employee->refresh()->only(['employee_id', 'name', 'phone']))->toBe([
            'employee_id' => "ANON-EMPLOYEES-{$employee->id}", 'name' => "ANON-EMPLOYEES-{$employee->id}", 'phone' => null,
        ])
        ->and($user->refresh()->name)->toBe("ANON-USERS-{$user->id}")
        ->and($user->password)->toBeNull()
        ->and($user->tokens()->count())->toBe(0)
        ->and(Activity::query()->where('subject_type', User::class)->where('subject_id', $user->id)->pluck('event')->all())->toBe(['created']);

    $raw = $profile->refresh()->getAttributes();
    foreach (['nik', 'npwp_16', 'bpjs_kesehatan_no', 'bpjs_ketenagakerjaan_no', 'bank_account_number'] as $field) {
        expect($raw["{$field}_encrypted"])->toBeNull()->and($raw["{$field}_last4"])->toBeNull()->and($raw["{$field}_hash"])->toBeNull();
    }

    expect($punch->refresh()->dedupe_hash)->not->toBe($oldHash)
        ->and($punch->raw_payload)->toBeNull()
        ->and($leave->refresh()->reason)->toBe(PersonalDataColumn::PLACEHOLDER)
        ->and($leave->attachment_path)->toBeNull()
        ->and($applicant->refresh()->resume_path)->toBeNull()
        ->and($upload->refresh()->original_name)->toBe(PersonalDataColumn::PLACEHOLDER);
    Storage::disk('public')->assertMissing('hr/leave-attachments/surat.pdf');
    Storage::disk('local')->assertMissing('recruitment/resumes/cv.pdf');

    pdrExpectNowhere(
        ['Bagas', 'bagas.login@example.com', 'KRY-0815', '081299911122', 'SIM-7788990', '203.0.113.9', 'Rawat inap'],
        ['employees', 'employee_hr_profiles', 'users', 'biometric_attendance_logs', 'vehicle_drivers', 'security_logs', 'approval_audit_logs', 'leave_requests', 'job_applicants', 'activity_log'],
    );
    expect(DB::table('approval_audit_logs')->where('actor_user_id', $user->id)->value('event'))->toBe('step_approved');
    expect($request->pending_files)->toBeNull()
        ->and($request->result['files'])->toBe(2)
        ->and(collect($request->result['kept'])->pluck('reason', 'table')['payroll_items'])->toBe('payroll');
});

it('anonymises a supplier and a job applicant', function () {
    $supplier = Supplier::factory()->create(['name' => 'Haryo Wicaksono', 'email' => 'haryo@example.com', 'nik' => '3374019876540001']);
    $bill = SupplierBill::factory()->paid()->create(['supplier_id' => $supplier->id]);
    TaxInvoice::factory()->input()->create(['source_id' => $bill->id, 'counterparty_name' => 'Haryo Wicaksono']);
    WithholdingTaxSlip::factory()->payable()->create(['supplier_bill_id' => $bill->id, 'counterparty_name' => 'Haryo Wicaksono']);
    $before = pdrRawRows(PDR_FISCAL_TABLES);

    pdrDelete('supplier', $supplier);

    expect(pdrRawRows(PDR_FISCAL_TABLES))->toBe($before)
        ->and($supplier->refresh()->name)->toBe("ANON-SUPPLIERS-{$supplier->id}")
        ->and($supplier->only(['phone', 'address', 'nik']))->each->toBeNull();

    Storage::disk('local')->put('recruitment/resumes/laras.pdf', 'cv');
    $applicant = JobApplicant::factory()->create([
        'name' => 'Laras Ayuningtyas', 'notes' => 'Lancar berbahasa Jepang', 'company_id' => pdrCompany()->id,
        'resume_path' => 'recruitment/resumes/laras.pdf',
    ]);
    $applicant->forceFill(['stage' => JobApplicant::STAGE_REJECTED])->save();

    pdrDelete('job_applicant', $applicant);

    expect($applicant->refresh()->name)->toBe("ANON-JOB-APPLICANTS-{$applicant->id}")
        ->and($applicant->only(['phone', 'notes', 'resume_path']))->each->toBeNull()
        ->and($applicant->stage)->toBe(JobApplicant::STAGE_REJECTED);
    Storage::disk('local')->assertMissing('recruitment/resumes/laras.pdf');
});

it('previews what goes, what stays and why, without changing or revealing anything', function () {
    $customer = pdrCustomer();
    CustomerInvoice::factory()->paid()->create(['customer_id' => $customer->id]);
    $request = pdrVerified('customer', $customer, 'deletion');
    pdrActAs(PDR_VIEW);
    $before = pdrRawRows(['customers', 'activity_log', 'personal_data_requests']);

    $data = getJson("/api/personal-data-requests/{$request->ulid}/preview")->assertOk()->json('data');

    expect(collect($data['anonymised'])->firstWhere('table', 'customers')['columns'])->toContain('name', 'nik', 'email')->not->toContain('status')
        ->and(collect($data['kept'])->firstWhere('table', 'customer_invoices'))->toMatchArray(['rows' => 1, 'reason' => 'bookkeeping'])
        ->and($data['documents_to_archive'])->toBe(1)
        ->and($data['holds'])->toBe([])
        ->and(json_encode($data))->not->toContain('Ratna')->not->toContain('3374015501900001')
        ->and(pdrRawRows(['customers', 'activity_log', 'personal_data_requests']))->toBe($before);
});

it('asks to archive documents that print the name before approval', function () {
    $customer = pdrCustomer();
    CustomerInvoice::factory()->paid()->create(['customer_id' => $customer->id]);
    $request = pdrVerified('customer', $customer, 'deletion');
    pdrActAs(PDR_APPROVE);

    pdrPost($request, 'approve')->assertUnprocessable()->assertJsonPath('error_code', 'personal_data.archive_required');
    expect($request->refresh()->status)->toBe('verified');
    pdrPost($request, 'approve', ['documents_archived' => true])->assertOk()->assertJsonPath('data.documents_archived', true);
});

it('blocks deletion while the person is still active', function (string $subjectType, Closure $arrange, string $code) {
    $subject = $arrange();
    $request = pdrVerified($subjectType, $subject, 'deletion');
    $name = $subject->refresh()->name;
    pdrActAs(PDR_APPROVE);

    $holds = getJson("/api/personal-data-requests/{$request->ulid}/preview")->assertOk()->json('data.holds');
    expect(array_column($holds, 'code'))->toContain($code)
        ->and($holds[0]['message'])->not->toContain('personal_data.hold');
    pdrPost($request, 'approve', ['documents_archived' => true])->assertUnprocessable()->assertJsonPath('error_code', 'personal_data.subject_active');

    // Persetujuan lama tidak cukup: penahan diperiksa lagi saat pelaksanaan.
    $request->update(['status' => 'approved', 'approved_by' => User::factory()->create()->id, 'approved_at' => now(), 'documents_archived' => true]);
    pdrPost($request, 'execute')->assertUnprocessable()->assertJsonPath('error_code', 'personal_data.subject_active');
    expect($subject->refresh()->name)->toBe($name)->and($request->refresh()->status)->toBe('approved');
})->with([
    'employee at work' => ['employee', fn () => tap(Employee::factory()->create(), fn (Employee $employee) => Employment::factory()->create(['employee_id' => $employee->id, 'company_id' => pdrCompany()->id])), 'active_employment'],
    'employee working for another company' => ['employee', function () {
        $employee = pdrFormerEmployee();
        Employment::factory()->create(['employee_id' => $employee->id, 'company_id' => Company::factory()->create()->id]);
        // Penempatan terakhir ada di perusahaan ini dan sudah berakhir, jadi permintaannya tetap diproses di sini.
        Employment::factory()->create(['employee_id' => $employee->id, 'company_id' => pdrCompany()->id, 'termination_date' => now()->subDay()->toDateString()]);

        return $employee;
    }, 'active_employment'],
    'employee holding an asset' => ['employee', fn () => tap(pdrFormerEmployee(), fn (Employee $employee) => Asset::factory()->create(['employee_id' => $employee->id, 'status' => 'active'])), 'assets'],
    'employee with an open advance' => ['employee', fn () => tap(pdrFormerEmployee(), fn (Employee $employee) => CashAdvance::factory()->create(['employee_id' => $employee->id, 'branch_id' => Branch::factory()->create()->id, 'status' => CashAdvance::STATUS_DISBURSED])), 'cash_advances'],
    'employee with unpaid payroll' => ['employee', fn () => tap(pdrFormerEmployee(), fn (Employee $employee) => PayrollItem::factory()->create(['employee_id' => $employee->id])), 'payroll'],
    'customer with an unpaid invoice' => ['customer', fn () => tap(pdrCustomer(), fn (Customer $customer) => CustomerInvoice::factory()->sent()->create(['customer_id' => $customer->id])), 'customer_invoices'],
    'customer with an open order' => ['customer', fn () => tap(pdrCustomer(), fn (Customer $customer) => SalesOrder::factory()->create(['customer_id' => $customer->id, 'status' => SalesOrder::STATUS_CONFIRMED])), 'sales_orders'],
    'customer with an unallocated receipt' => ['customer', fn () => tap(pdrCustomer(), fn (Customer $customer) => ArReceipt::factory()->create(['customer_id' => $customer->id, 'status' => 'confirmed', 'total_unallocated' => 500])), 'ar_receipt_balance'],
    'supplier with an unpaid bill' => ['supplier', fn () => tap(Supplier::factory()->create(), fn (Supplier $supplier) => SupplierBill::factory()->confirmed()->create(['supplier_id' => $supplier->id])), 'supplier_bills'],
    'supplier with an open order' => ['supplier', fn () => tap(Supplier::factory()->create(), fn (Supplier $supplier) => PurchaseOrder::factory()->create(['supplier_id' => $supplier->id, 'status' => 'confirmed'])), 'purchase_orders'],
    'applicant still in process' => ['job_applicant', fn () => JobApplicant::factory()->create(['company_id' => pdrCompany()->id]), 'job_application'],
    'applicant with an open offer' => ['job_applicant', function () {
        $applicant = JobApplicant::factory()->create(['company_id' => pdrCompany()->id]);
        JobOffer::query()->create(['company_id' => $applicant->company_id, 'job_applicant_id' => $applicant->id, 'salary' => '7000000.00']);

        return $applicant;
    }, 'job_offers'],
]);

it('blocks deletion while another request of the same person is unanswered', function () {
    $customer = pdrCustomer();
    $access = pdrVerified('customer', $customer, 'access');
    $deletion = pdrVerified('customer', $customer, 'deletion');
    pdrActAs(PDR_APPROVE);
    pdrPost($deletion, 'approve')->assertUnprocessable()->assertJsonPath('error_code', 'personal_data.subject_active');

    pdrActAs(PDR_PROCESS);
    pdrPost($access, 'reject', ['rejection_reason' => 'Dibatalkan pemohon.'])->assertOk();
    pdrPost($access, 'notify', ['notified_at' => now()->toIso8601String()])->assertOk();
    pdrActAs(PDR_APPROVE);
    pdrPost($deletion, 'approve')->assertOk();
});

it('does nothing on a second execution and refuses a second deletion', function () {
    $customer = pdrCustomer();
    $request = pdrDelete('customer', $customer);
    $tables = ['customers', 'activity_log', 'personal_data_requests'];
    $before = pdrRawRows($tables);

    $this->travel(1)->hours();
    pdrPost($request, 'execute')->assertOk()->assertJsonPath('data.status', 'completed');
    expect(pdrRawRows($tables))->toBe($before);

    pdrActAs(PDR_PROCESS);
    $this->postJson('/api/personal-data-requests', pdrPayload('customer', $customer, 'deletion'))
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'personal_data.already_anonymised');
});

it('rolls everything back when anonymisation fails halfway and keeps the files', function () {
    Storage::disk('local')->put('recruitment/resumes/laras.pdf', 'cv');
    $applicant = JobApplicant::factory()->create(['name' => 'Laras Ayuningtyas', 'company_id' => pdrCompany()->id, 'resume_path' => 'recruitment/resumes/laras.pdf']);
    $applicant->forceFill(['stage' => JobApplicant::STAGE_REJECTED])->save();
    $request = pdrVerified('job_applicant', $applicant, 'deletion');
    pdrActAs(PDR_APPROVE);
    pdrPost($request, 'approve')->assertOk();

    PersonalDataRequest::saving(function (PersonalDataRequest $saving): void {
        throw_if($saving->status === PersonalDataRequest::STATUS_COMPLETED, RuntimeException::class, 'disk penuh');
    });

    try {
        pdrPost($request, 'execute')->assertServerError();
    } finally {
        PersonalDataRequest::flushEventListeners();
    }

    expect($applicant->refresh()->name)->toBe('Laras Ayuningtyas')->and($request->refresh()->status)->toBe('approved');
    Storage::disk('local')->assertExists('recruitment/resumes/laras.pdf');
});

it('keeps track of a file that could not be deleted and retries it', function () {
    // Folder berisi berkas tidak bisa dihapus sebagai berkas, jadi penghapusan pertama gagal.
    Storage::disk('local')->put('recruitment/resumes/laras/isi.txt', 'x');
    $applicant = JobApplicant::factory()->create(['company_id' => pdrCompany()->id, 'resume_path' => 'recruitment/resumes/laras']);
    $applicant->forceFill(['stage' => JobApplicant::STAGE_WITHDRAWN])->save();

    $request = pdrDelete('job_applicant', $applicant);
    expect($request->pending_files)->toBe([['disk' => 'local', 'path' => 'recruitment/resumes/laras']])
        ->and($applicant->refresh()->resume_path)->toBeNull();
    getJson("/api/personal-data-requests/{$request->ulid}")->assertJsonPath('data.has_pending_files', true);

    Storage::disk('local')->deleteDirectory('recruitment/resumes/laras');
    pdrPost($request, 'execute')->assertOk()->assertJsonPath('data.has_pending_files', false);
});

it('limits the copy of the requester to what is still needed', function () {
    $customer = pdrCustomer();
    $correction = pdrVerified('customer', $customer, 'correction');
    pdrPost($correction, 'complete', ['completion_note' => 'Nama diubah menjadi Ratna Kusumawati.'])->assertOk();

    $request = pdrDelete('customer', $customer);
    expect($request->requester_contact)->toBe('ratna.kusumawati@example.com')
        ->and($request->description)->toBeNull()
        ->and($request->verification_note)->toBe('KTP ditunjukkan langsung, nama dan foto cocok.')
        ->and($request->notificationState())->toBe('missing')
        ->and($correction->refresh()->completion_note)->toBeNull()
        ->and($correction->description)->toBeNull();

    pdrActAs(PDR_PROCESS);
    pdrPost($request, 'notify', ['notified_at' => now()->toIso8601String()])->assertOk()->assertJsonPath('data.notification_state', 'recorded');
    pdrExpectNowhere(['Ratna', 'ratna.kusumawati'], ['personal_data_requests', 'customers', 'activity_log']);
});

it('accepts a notification before the deletion only within 3 x 24 hours', function (int $hoursBefore, string $state, ?string $contact) {
    $customer = pdrCustomer();
    $request = pdrVerified('customer', $customer, 'deletion');
    pdrPost($request, 'notify', ['notified_at' => now()->toIso8601String()])->assertOk();
    $this->travel($hoursBefore)->hours();
    pdrActAs(PDR_APPROVE);
    pdrPost($request, 'approve')->assertOk();
    pdrPost($request, 'execute')
        ->assertOk()
        ->assertJsonPath('data.notification_state', $state)
        ->assertJsonPath('data.requester_contact', $contact);
})->with([
    'in time' => [48, 'recorded', null],
    'too early' => [96, 'outside_window', 'ratna.kusumawati@example.com'],
]);

it('prints a deletion record with letterhead and actors but none of the erased values', function () {
    $company = docPdfDefaultCompany();
    $customer = pdrCustomer();
    $invoice = CustomerInvoice::factory()->paid()->create(['customer_id' => $customer->id]);
    TaxInvoice::factory()->create(['source_id' => $invoice->id, 'counterparty_name' => 'Ratna Kusumawati']);
    $request = pdrDelete('customer', $customer);
    $actors = [$request->registrar->name, $request->approver->name, $request->completer->name];

    pdrActAs(PDR_VIEW);
    foreach (['id' => 'Berita Acara Penghapusan Data Pribadi', 'en' => 'Record of Personal Data Deletion'] as $locale => $title) {
        $response = $this->get("/api/personal-data-requests/{$request->ulid}/pdf", ['X-Locale' => $locale])->assertOk();
        $text = docPdfText($response->getContent());

        expect($response->headers->get('Content-Type'))->toBe('application/pdf')
            ->and($text)->toContain($company->name, $title, $request->request_number, $customer->ulid, ...$actors)
            ->not->toContain('personal_data.');
        foreach (['Ratna', 'Kusumawati', '3374015501900001', '081377788899', 'Kenanga', 'ratna.kusumawati'] as $erased) {
            expect($text)->not->toContain($erased);
        }
    }

    expect(docPdfText($this->get("/api/personal-data-requests/{$request->ulid}/pdf", ['X-Locale' => 'id'])->getContent()))
        ->toContain('Faktur pajak', 'UU KUP pasal 28 ayat 11', 'Data pelanggan');
});

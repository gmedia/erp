<?php

declare(strict_types=1);

namespace App\Support\Privacy;

use App\Models\ApPayment;
use App\Models\ArReceipt;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\CustomerDownPayment;
use App\Models\CustomerInvoice;
use App\Models\CustomerSubscription;
use App\Models\DeliveryOrder;
use App\Models\Employee;
use App\Models\EmployeeHrProfile;
use App\Models\JobApplicant;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PayrollItem;
use App\Models\PortalAccount;
use App\Models\PosOrder;
use App\Models\ProjectTimesheet;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use App\Models\SalesReturn;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\TaxInvoice;
use App\Models\User;
use App\Models\WithholdingTaxSlip;
use App\Support\Privacy\PersonalDataColumn as Column;
use App\Support\Privacy\PersonalDataSource as Source;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Satu-satunya daftar tabel dan kolom data pribadi per jenis subjek (#2263). Ekspor akses, pratinjau penghapusan,
 * anonimisasi, pembersihan audit log, dan berita acara semuanya membaca daftar ini.
 *
 * Kolom baru yang memuat data pribadi wajib ditambahkan di sini. PersonalDataMapTest gagal bila tabel atau kolom yang
 * terdaftar tidak ada lagi.
 */
final class PersonalDataMap
{
    public const EMPLOYEE = 'employee';

    public const CUSTOMER = 'customer';

    public const SUPPLIER = 'supplier';

    public const JOB_APPLICANT = 'job_applicant';

    /** @var array<string, class-string<Model>> */
    public const SUBJECTS = [
        self::EMPLOYEE => Employee::class,
        self::CUSTOMER => Customer::class,
        self::SUPPLIER => Supplier::class,
        self::JOB_APPLICANT => JobApplicant::class,
    ];

    /** Pembukuan dan pajak disimpan 10 tahun: UU 8/1997 pasal 11 ayat 1, UU KUP pasal 28 ayat 11. */
    public const KEEP_BOOKKEEPING = 'bookkeeping';

    /** Penggajian menjadi dasar jurnal dan PPh 21. */
    public const KEEP_PAYROLL = 'payroll';

    /** Catatan operasional yang setelah anonimisasi hanya menunjuk kode pengganti. */
    public const KEEP_OPERATIONAL = 'operational';

    /** Bukti penanganan permintaan data pribadi. */
    public const KEEP_REQUEST_RECORD = 'request_record';

    /**
     * Dokumen terbuka yang menahan penghapusan. `closed` = status yang tidak menahan; status lain, termasuk yang baru,
     * menahan. `balance` = hanya baris dengan saldo di atas nol.
     *
     * @var array<string, list<array{code: string, table: string, key: string, closed?: list<string>, balance?: string, via?: array{0: string, 1: string}}>>
     */
    public const HOLDS = [
        self::EMPLOYEE => [
            ['code' => 'payroll', 'table' => 'payroll_runs', 'key' => 'employee_id', 'via' => ['payroll_items', 'payroll_run_id'], 'closed' => ['paid', 'rejected', 'reversed', 'cancelled']],
            ['code' => 'cash_advances', 'table' => 'cash_advances', 'key' => 'employee_id', 'closed' => ['settled', 'cancelled']],
            ['code' => 'expense_claims', 'table' => 'expense_claims', 'key' => 'employee_id', 'closed' => ['paid', 'rejected', 'cancelled']],
            ['code' => 'assets', 'table' => 'assets', 'key' => 'employee_id', 'closed' => ['disposed', 'lost']],
        ],
        self::CUSTOMER => [
            ['code' => 'customer_invoices', 'table' => 'customer_invoices', 'key' => 'customer_id', 'closed' => ['paid', 'cancelled', 'void']],
            ['code' => 'credit_notes', 'table' => 'credit_notes', 'key' => 'customer_id', 'closed' => ['applied', 'cancelled', 'void']],
            ['code' => 'ar_receipts', 'table' => 'ar_receipts', 'key' => 'customer_id', 'closed' => ['confirmed', 'reconciled', 'cancelled', 'void']],
            ['code' => 'ar_receipt_balance', 'table' => 'ar_receipts', 'key' => 'customer_id', 'balance' => 'total_unallocated', 'closed' => ['draft', 'cancelled', 'void']],
            ['code' => 'customer_down_payments', 'table' => 'customer_down_payments', 'key' => 'customer_id', 'closed' => ['fully_applied', 'void']],
            ['code' => 'sales_quotations', 'table' => 'sales_quotations', 'key' => 'customer_id', 'closed' => ['rejected', 'expired', 'converted', 'cancelled']],
            ['code' => 'sales_orders', 'table' => 'sales_orders', 'key' => 'customer_id', 'closed' => ['completed', 'cancelled']],
            ['code' => 'delivery_orders', 'table' => 'delivery_orders', 'key' => 'customer_id', 'closed' => ['delivered', 'cancelled']],
            ['code' => 'sales_returns', 'table' => 'sales_returns', 'key' => 'customer_id', 'closed' => ['confirmed', 'cancelled']],
            ['code' => 'pos_orders', 'table' => 'pos_orders', 'key' => 'customer_id', 'closed' => ['completed', 'cancelled', 'voided', 'refunded']],
            ['code' => 'pos_terminals', 'table' => 'pos_terminals', 'key' => 'default_walkin_customer_id'],
            ['code' => 'customer_subscriptions', 'table' => 'customer_subscriptions', 'key' => 'customer_id', 'closed' => ['cancelled', 'expired']],
            ['code' => 'payment_intents', 'table' => 'payment_intents', 'key' => 'customer_id', 'closed' => ['succeeded', 'overpaid_settled', 'expired', 'cancelled', 'failed']],
            ['code' => 'projects', 'table' => 'projects', 'key' => 'customer_id', 'closed' => ['completed', 'cancelled']],
            ['code' => 'kontrabons', 'table' => 'kontrabons', 'key' => 'customer_id', 'closed' => ['completed', 'cancelled']],
            ['code' => 'post_dated_checks', 'table' => 'post_dated_checks', 'key' => 'customer_id', 'closed' => ['cleared', 'bounced', 'cancelled']],
        ],
        self::SUPPLIER => [
            ['code' => 'supplier_bills', 'table' => 'supplier_bills', 'key' => 'supplier_id', 'closed' => ['paid', 'cancelled', 'void']],
            ['code' => 'purchase_orders', 'table' => 'purchase_orders', 'key' => 'supplier_id', 'closed' => ['fully_received', 'closed', 'rejected', 'cancelled']],
            ['code' => 'ap_payments', 'table' => 'ap_payments', 'key' => 'supplier_id', 'closed' => ['confirmed', 'reconciled', 'cancelled', 'void']],
            ['code' => 'ap_payment_balance', 'table' => 'ap_payments', 'key' => 'supplier_id', 'balance' => 'total_unallocated', 'closed' => ['draft', 'pending_approval', 'cancelled', 'void']],
            ['code' => 'supplier_returns', 'table' => 'supplier_returns', 'key' => 'supplier_id', 'closed' => ['confirmed', 'cancelled']],
            ['code' => 'subcontract_orders', 'table' => 'subcontract_orders', 'key' => 'supplier_id', 'closed' => ['completed', 'cancelled']],
            ['code' => 'lease_contracts', 'table' => 'lease_contracts', 'key' => 'lessor_supplier_id', 'closed' => ['terminated', 'completed']],
            ['code' => 'kontrabons', 'table' => 'kontrabons', 'key' => 'supplier_id', 'closed' => ['completed', 'cancelled']],
            ['code' => 'post_dated_checks', 'table' => 'post_dated_checks', 'key' => 'supplier_id', 'closed' => ['cleared', 'bounced', 'cancelled']],
        ],
        self::JOB_APPLICANT => [
            ['code' => 'job_application', 'table' => 'job_applicants', 'key' => 'id', 'closed' => JobApplicant::TERMINAL_STAGES],
            ['code' => 'job_offers', 'table' => 'job_offers', 'key' => 'job_applicant_id', 'closed' => ['accepted', 'declined', 'expired']],
        ],
    ];

    /**
     * Tabel dengan kolom status selain `status`.
     *
     * @var array<string, string>
     */
    public const STATUS_COLUMNS = ['job_applicants' => 'stage'];

    /**
     * @return array<string, Source> tabel => sumber data, tabel induk subjek lebih dulu
     */
    public static function sources(string $subjectType): array
    {
        $sources = match ($subjectType) {
            self::EMPLOYEE => self::employee(),
            self::CUSTOMER => self::customer(),
            self::SUPPLIER => self::supplier(),
            self::JOB_APPLICANT => self::jobApplicant('id'),
            default => throw new InvalidArgumentException("Unknown personal data subject type: {$subjectType}"),
        };
        $sources[] = self::requestRegister($subjectType);

        return array_column($sources, null, 'table');
    }

    /**
     * @return list<Source>
     */
    private static function employee(): array
    {
        $byEmployee = [['key' => 'employee_id']];
        $byUser = [['key' => 'user_id', 'via' => ['users', 'id']]];

        return [
            new Source('employees', [['key' => 'id']], [
                'employee_id' => Column::alias(),
                'name' => Column::alias(),
                'email' => Column::email(),
                'phone' => Column::clear(),
            ], model: Employee::class, identity: true),
            new Source('employee_hr_profiles', $byEmployee, [
                'ptkp_status' => Column::set('TK/0'),
                'marital_status' => Column::set('single'),
                'dependents_count' => Column::set(0),
                'is_bpjs_kesehatan_enrolled' => Column::flag(false),
                'is_bpjs_ketenagakerjaan_enrolled' => Column::flag(false),
                'bank_name' => Column::clear(),
                'bank_branch' => Column::clear(),
                'bank_account_holder' => Column::clear(),
                'nik_encrypted' => Column::encrypted(),
                'npwp_16_encrypted' => Column::encrypted(),
                'bpjs_kesehatan_no_encrypted' => Column::encrypted(),
                'bpjs_ketenagakerjaan_no_encrypted' => Column::encrypted(),
                'bank_account_number_encrypted' => Column::encrypted(),
                'nik_last4' => Column::secret(),
                'npwp_16_last4' => Column::secret(),
                'bpjs_kesehatan_no_last4' => Column::secret(),
                'bpjs_ketenagakerjaan_no_last4' => Column::secret(),
                'bank_account_number_last4' => Column::secret(),
                'nik_hash' => Column::secret(),
                'npwp_16_hash' => Column::secret(),
                'bpjs_kesehatan_no_hash' => Column::secret(),
                'bpjs_ketenagakerjaan_no_hash' => Column::secret(),
                'bank_account_number_hash' => Column::secret(),
            ], model: EmployeeHrProfile::class),
            new Source('employments', $byEmployee, [
                'hire_date' => Column::keep(),
                'termination_date' => Column::keep(),
                'employment_status' => Column::keep(),
                'employment_type' => Column::keep(),
                'salary' => Column::keep(),
            ], keepReason: self::KEEP_PAYROLL),
            new Source('employee_salary_components', $byEmployee, [
                'amount' => Column::keep(),
                'effective_from' => Column::keep(),
                'effective_to' => Column::keep(),
                'notes' => Column::clear(),
            ], keepReason: self::KEEP_PAYROLL),
            self::customFields('employees'),
            new Source('users', [['key' => 'id', 'via' => ['employees', 'user_id']]], [
                'name' => Column::alias(),
                'email' => Column::email(),
                'email_verified_at' => Column::clear(),
                'password' => Column::secret(),
                'remember_token' => Column::secret(),
                'two_factor_secret' => Column::secret(),
                'two_factor_recovery_codes' => Column::secret(),
                'two_factor_confirmed_at' => Column::clear(),
            ], model: User::class, identity: true),
            new Source('social_accounts', $byUser, [
                'provider' => Column::keep(),
                'email' => Column::keep(),
                'name' => Column::keep(),
                'last_login_at' => Column::keep(),
            ], deletesRows: true, identity: true),
            new Source('social_login_tickets', $byUser, [], deletesRows: true),
            new Source('device_tokens', $byUser, [
                'platform' => Column::keep(),
                'device_name' => Column::keep(),
                'last_seen_at' => Column::keep(),
            ], deletesRows: true),
            new Source('sessions', $byUser, [
                'ip_address' => Column::keep(),
                'user_agent' => Column::keep(),
                'last_activity' => Column::keep(),
            ], deletesRows: true),
            new Source('password_reset_tokens', [['key' => 'email', 'via' => ['users', 'email']]], [], deletesRows: true, primaryKey: 'email'),
            self::accessTokens('users', User::class),
            self::securityLogs([...$byUser, ['key' => 'attempted_email', 'via' => ['users', 'email']]]),
            self::approvalLogs('approval_audit_logs', 'actor_user_id', 'event'),
            self::approvalLogs('pipeline_state_logs', 'performed_by', 'entity_type'),
            new Source('biometric_attendance_logs', $byEmployee, [
                'employee_code' => Column::blank(),
                'punched_at' => Column::keep(),
                'direction' => Column::keep(),
                'dedupe_hash' => Column::randomHash(),
                'raw_payload' => Column::clear(),
            ], keepReason: self::KEEP_OPERATIONAL),
            new Source('attendance_records', $byEmployee, [
                'attendance_date' => Column::keep(),
                'clock_in_at' => Column::keep(),
                'clock_out_at' => Column::keep(),
                'status' => Column::keep(),
                'notes' => Column::clear(),
            ], keepReason: self::KEEP_PAYROLL),
            new Source('leave_requests', $byEmployee, [
                'request_number' => Column::keep(),
                'start_date' => Column::keep(),
                'end_date' => Column::keep(),
                'status' => Column::keep(),
                'reason' => Column::blank(),
                'attachment_path' => Column::file('leave_attachment'),
                'rejection_reason' => Column::clear(),
            ], keepReason: self::KEEP_PAYROLL),
            new Source('overtime_requests', $byEmployee, [
                'request_number' => Column::keep(),
                'overtime_date' => Column::keep(),
                'duration_minutes' => Column::keep(),
                'status' => Column::keep(),
                'reason' => Column::blank(),
                'rejection_reason' => Column::clear(),
            ], keepReason: self::KEEP_PAYROLL),
            new Source('shift_swap_requests', [['key' => 'requester_employee_id']], [
                'work_date' => Column::keep(),
                'status' => Column::keep(),
                'reason' => Column::blank(),
            ], keepReason: self::KEEP_OPERATIONAL),
            new Source('employee_appraisals', $byEmployee, [
                'status' => Column::keep(),
                'total_score' => Column::keep(),
                'finalized_at' => Column::keep(),
                'notes' => Column::clear(),
            ], keepReason: self::KEEP_OPERATIONAL),
            new Source('project_timesheets', $byEmployee, [
                'timesheet_number' => Column::keep(),
                'week_start_date' => Column::keep(),
                'total_hours' => Column::keep(),
                'total_cost_amount' => Column::keep(),
                'notes' => Column::clear(),
                'rejection_reason' => Column::clear(),
            ], model: ProjectTimesheet::class, keepReason: self::KEEP_BOOKKEEPING),
            new Source('vehicle_drivers', $byEmployee, [
                'license_number' => Column::clear(),
                'license_type' => Column::clear(),
                'license_expiry' => Column::clear(),
                'is_active' => Column::flag(false),
            ]),
            new Source('vehicle_loan_pickups', [['key' => 'requester_id', 'via' => ['users', 'id']]], [
                'selfie_photo_path' => Column::file('vehicle_loan_selfie', nullable: false),
                'selfie_photo_name' => Column::blank(),
            ]),
            ...self::jobApplicant('converted_employee_id', [
                ['key' => 'promoted_path', 'via' => ['leave_requests', 'attachment_path']],
                ['key' => 'promoted_path', 'via' => ['vehicle_loan_pickups', 'selfie_photo_path']],
            ]),
            new Source('payroll_items', $byEmployee, [
                'ptkp_status' => Column::keep(),
                'npwp_masked' => Column::keep(),
                'nik_masked' => Column::keep(),
                'bank_name' => Column::keep(),
                'bank_account_holder' => Column::keep(),
                'bank_account_last4' => Column::keep(),
                'gross_income' => Column::keep(),
                'pph21_amount' => Column::keep(),
                'net_pay' => Column::keep(),
            ], model: PayrollItem::class, logKeys: ['npwp_masked', 'nik_masked', 'bank_name', 'bank_account_holder', 'bank_account_last4'],
                keepReason: self::KEEP_PAYROLL, printsMasterData: true),
            new Source('cash_advances', $byEmployee, [
                'advance_number' => Column::keep(),
                'request_date' => Column::keep(),
                'amount' => Column::keep(),
                'purpose' => Column::keep(),
                'status' => Column::keep(),
            ], keepReason: self::KEEP_BOOKKEEPING),
            new Source('expense_claims', $byEmployee, [
                'claim_number' => Column::keep(),
                'claim_date' => Column::keep(),
                'total_amount' => Column::keep(),
                'notes' => Column::keep(),
                'status' => Column::keep(),
            ], keepReason: self::KEEP_BOOKKEEPING),
        ];
    }

    /**
     * @return list<Source>
     */
    private static function customer(): array
    {
        $byCustomer = [['key' => 'customer_id']];

        return [
            self::party('customers', Customer::class, [
                'address' => Column::blank(),
                'notes' => Column::clear(),
                'payment_reminders_enabled' => Column::flag(false),
            ]),
            self::customFields('customers'),
            self::portalAccounts('customer_id'),
            self::accessTokens('portal_accounts', PortalAccount::class),
            self::securityLogs([['key' => 'attempted_email', 'via' => ['portal_accounts', 'email']]]),
            new Source('customer_invoice_reminders', [['key' => 'customer_invoice_id', 'via' => ['customer_invoices', 'id']]], [
                'recipient_email' => Column::email(),
                'stage' => Column::keep(),
                'status' => Column::keep(),
                'sent_at' => Column::keep(),
            ], keepReason: self::KEEP_BOOKKEEPING, identity: true),
            new Source('customer_invoices', $byCustomer, [
                'invoice_number' => Column::keep(),
                'invoice_date' => Column::keep(),
                'grand_total' => Column::keep(),
                'notes' => Column::keep(),
                'status' => Column::keep(),
            ], model: CustomerInvoice::class, logKeys: ['to', 'cc'], keepReason: self::KEEP_BOOKKEEPING, printsMasterData: true),
            new Source('credit_notes', $byCustomer, [
                'credit_note_number' => Column::keep(),
                'credit_note_date' => Column::keep(),
                'grand_total' => Column::keep(),
                'notes' => Column::keep(),
                'status' => Column::keep(),
            ], model: CreditNote::class, keepReason: self::KEEP_BOOKKEEPING, printsMasterData: true),
            new Source('ar_receipts', $byCustomer, [
                'receipt_number' => Column::keep(),
                'receipt_date' => Column::keep(),
                'total_amount' => Column::keep(),
                'reference' => Column::keep(),
                'notes' => Column::keep(),
                'status' => Column::keep(),
            ], model: ArReceipt::class, keepReason: self::KEEP_BOOKKEEPING, printsMasterData: true),
            new Source('customer_down_payments', $byCustomer, [
                'dp_number' => Column::keep(),
                'dp_date' => Column::keep(),
                'total_amount' => Column::keep(),
                'reference' => Column::keep(),
                'notes' => Column::keep(),
                'status' => Column::keep(),
            ], model: CustomerDownPayment::class, keepReason: self::KEEP_BOOKKEEPING, printsMasterData: true),
            new Source('sales_quotations', $byCustomer, [
                'quotation_number' => Column::keep(),
                'quotation_date' => Column::keep(),
                'grand_total' => Column::keep(),
                'notes' => Column::keep(),
                'status' => Column::keep(),
            ], model: SalesQuotation::class, logKeys: ['to', 'cc'], keepReason: self::KEEP_BOOKKEEPING, printsMasterData: true),
            new Source('sales_orders', $byCustomer, [
                'order_number' => Column::keep(),
                'order_date' => Column::keep(),
                'grand_total' => Column::keep(),
                'notes' => Column::keep(),
                'status' => Column::keep(),
            ], model: SalesOrder::class, keepReason: self::KEEP_BOOKKEEPING, printsMasterData: true),
            new Source('delivery_orders', $byCustomer, [
                'delivery_number' => Column::keep(),
                'delivery_date' => Column::keep(),
                'shipping_address' => Column::keep(),
                'notes' => Column::keep(),
                'status' => Column::keep(),
            ], model: DeliveryOrder::class, logKeys: ['shipping_address'], keepReason: self::KEEP_BOOKKEEPING, printsMasterData: true),
            new Source('sales_returns', $byCustomer, [
                'return_number' => Column::keep(),
                'return_date' => Column::keep(),
                'grand_total' => Column::keep(),
                'notes' => Column::keep(),
                'status' => Column::keep(),
            ], model: SalesReturn::class, keepReason: self::KEEP_BOOKKEEPING, printsMasterData: true),
            new Source('pos_orders', $byCustomer, [
                'order_number' => Column::keep(),
                'transacted_at' => Column::keep(),
                'counterparty_name' => Column::keep(),
                'counterparty_npwp_16' => Column::keep(),
                'counterparty_nik' => Column::keep(),
                'counterparty_nitku_22' => Column::keep(),
                'counterparty_address' => Column::keep(),
                'grand_total' => Column::keep(),
            ], model: PosOrder::class, keepReason: self::KEEP_BOOKKEEPING),
            new Source('customer_subscriptions', $byCustomer, [
                'subscription_number' => Column::keep(),
                'start_date' => Column::keep(),
                'end_date' => Column::keep(),
                'notes' => Column::keep(),
                'status' => Column::keep(),
            ], model: CustomerSubscription::class, keepReason: self::KEEP_BOOKKEEPING),
            ...self::sharedPartyDocuments('customer_id'),
            self::taxInvoices([
                CustomerInvoice::class => 'customer_invoices',
                CreditNote::class => 'credit_notes',
                SalesReturn::class => 'sales_returns',
                PosOrder::class => 'pos_orders',
            ]),
            self::withholdingSlips(['customer_invoice_id' => 'customer_invoices', 'ar_receipt_id' => 'ar_receipts']),
            ...self::journals(['customer_invoices', 'credit_notes', 'ar_receipts', 'customer_down_payments']),
        ];
    }

    /**
     * @return list<Source>
     */
    private static function supplier(): array
    {
        $bySupplier = [['key' => 'supplier_id']];

        return [
            self::party('suppliers', Supplier::class, ['address' => Column::clear()]),
            self::customFields('suppliers'),
            self::portalAccounts('supplier_id'),
            self::accessTokens('portal_accounts', PortalAccount::class),
            self::securityLogs([['key' => 'attempted_email', 'via' => ['portal_accounts', 'email']]]),
            new Source('purchase_orders', $bySupplier, [
                'po_number' => Column::keep(),
                'order_date' => Column::keep(),
                'grand_total' => Column::keep(),
                'notes' => Column::keep(),
                'status' => Column::keep(),
            ], model: PurchaseOrder::class, logKeys: ['to', 'cc'], keepReason: self::KEEP_BOOKKEEPING, printsMasterData: true),
            new Source('supplier_bills', $bySupplier, [
                'bill_number' => Column::keep(),
                'supplier_invoice_number' => Column::keep(),
                'bill_date' => Column::keep(),
                'grand_total' => Column::keep(),
                'notes' => Column::keep(),
                'status' => Column::keep(),
            ], model: SupplierBill::class, keepReason: self::KEEP_BOOKKEEPING, printsMasterData: true),
            new Source('supplier_bill_ocr_jobs', [['key' => 'matched_supplier_id']], [
                'source_original_name' => Column::keep(),
                'extracted_payload_json' => Column::keep(),
                'status' => Column::keep(),
            ], keepReason: self::KEEP_BOOKKEEPING),
            new Source('ap_payments', $bySupplier, [
                'payment_number' => Column::keep(),
                'payment_date' => Column::keep(),
                'total_amount' => Column::keep(),
                'reference' => Column::keep(),
                'notes' => Column::keep(),
                'status' => Column::keep(),
            ], model: ApPayment::class, keepReason: self::KEEP_BOOKKEEPING, printsMasterData: true),
            new Source('ap_disbursement_batch_items', [['key' => 'ap_payment_id', 'via' => ['ap_payments', 'id']]], [
                'beneficiary_name' => Column::keep(),
                'beneficiary_bank_code' => Column::keep(),
                'beneficiary_account_number' => Column::keep(),
                'amount' => Column::keep(),
            ], keepReason: self::KEEP_BOOKKEEPING),
            new Source('supplier_returns', $bySupplier, [
                'return_number' => Column::keep(),
                'return_date' => Column::keep(),
                'notes' => Column::keep(),
                'status' => Column::keep(),
            ], keepReason: self::KEEP_BOOKKEEPING, printsMasterData: true),
            new Source('subcontract_orders', $bySupplier, [
                'order_number' => Column::keep(),
                'issued_at' => Column::keep(),
                'notes' => Column::keep(),
                'status' => Column::keep(),
            ], keepReason: self::KEEP_BOOKKEEPING),
            new Source('lease_contracts', [['key' => 'lessor_supplier_id']], [
                'contract_number' => Column::keep(),
                'commencement_date' => Column::keep(),
                'end_date' => Column::keep(),
                'notes' => Column::keep(),
                'status' => Column::keep(),
            ], keepReason: self::KEEP_BOOKKEEPING),
            ...self::sharedPartyDocuments('supplier_id'),
            self::taxInvoices([SupplierBill::class => 'supplier_bills']),
            self::withholdingSlips(['supplier_bill_id' => 'supplier_bills', 'ap_payment_id' => 'ap_payments']),
            ...self::journals(['supplier_bills', 'ap_payments', 'supplier_returns']),
        ];
    }

    /**
     * @param  string  $key  `id` untuk subjek pelamar, `converted_employee_id` untuk lamaran lama seorang karyawan
     * @param  list<array{key: string, via: array{0: string, 1: string}}>  $otherUploads  unggahan lain milik subjek yang sama
     * @return list<Source>
     */
    private static function jobApplicant(string $key, array $otherUploads = []): array
    {
        return [
            new Source('job_applicants', [['key' => $key]], [
                'name' => Column::alias(),
                'email' => Column::email(),
                'phone' => Column::clear(),
                'resume_path' => Column::file('recruitment_resume'),
                'source' => Column::keep(),
                'stage' => Column::keep(),
                'applied_at' => Column::keep(),
                'notes' => Column::clear(),
            ], model: JobApplicant::class, keepReason: self::KEEP_OPERATIONAL, identity: true),
            new Source('chunked_uploads', [['key' => 'id', 'via' => ['job_applicants', 'resume_upload_id']], ...$otherUploads], [
                'original_name' => Column::blank(),
                'promoted_path' => Column::clear(),
            ]),
            new Source('job_offers', [['key' => 'job_applicant_id', 'via' => ['job_applicants', 'id']]], [
                'salary' => Column::keep(),
                'status' => Column::keep(),
                'offered_at' => Column::keep(),
                'notes' => Column::clear(),
            ], keepReason: self::KEEP_OPERATIONAL),
        ];
    }

    /**
     * Pelanggan dan pemasok memakai kolom identitas yang sama.
     *
     * @param  class-string<Model>  $model
     * @param  array<string, Column>  $columns
     */
    private static function party(string $table, string $model, array $columns): Source
    {
        return new Source($table, [['key' => 'id']], [
            'name' => Column::alias(),
            'email' => Column::email(),
            'phone' => Column::clear(),
            'npwp_16' => Column::clear(),
            'nik' => Column::clear(),
            'nitku_22' => Column::clear(),
            'is_pkp' => Column::flag(false),
            'pkp_number' => Column::clear(),
            'pkp_registered_at' => Column::clear(),
            'tax_address' => Column::clear(),
            'status' => Column::flag('inactive'),
            ...$columns,
        ], model: $model, identity: true);
    }

    private static function customFields(string $entity): Source
    {
        return new Source('custom_field_values', [['key' => 'entity_id', 'where' => ['entity' => $entity]]], [
            'custom_field_definition_id' => Column::keep(),
            'value_text' => Column::clear(),
            'value_number' => Column::clear(),
            'value_date' => Column::clear(),
            'value_boolean' => Column::clear(),
            'value_json' => Column::clear(),
        ]);
    }

    private static function portalAccounts(string $key): Source
    {
        return new Source('portal_accounts', [['key' => $key]], [
            'name' => Column::alias(),
            'email' => Column::email(),
            'password' => Column::randomPassword(),
            'is_active' => Column::flag(false),
            'last_login_at' => Column::clear(),
            'last_login_ip' => Column::clear(),
        ], model: PortalAccount::class, identity: true);
    }

    /**
     * @param  class-string<Model>  $owner
     */
    private static function accessTokens(string $via, string $owner): Source
    {
        return new Source('personal_access_tokens', [
            ['key' => 'tokenable_id', 'via' => [$via, 'id'], 'where' => ['tokenable_type' => $owner]],
        ], [
            'name' => Column::keep(),
            'last_used_at' => Column::keep(),
            'created_at' => Column::keep(),
        ], deletesRows: true);
    }

    /**
     * Jejak persetujuan dan status dokumen yang dilakukan karyawan: langkahnya tetap, alamat IP dan browsernya dikosongkan.
     */
    private static function approvalLogs(string $table, string $actorKey, string $label): Source
    {
        return new Source($table, [['key' => $actorKey, 'via' => ['users', 'id']]], [
            $label => Column::keep(),
            'created_at' => Column::keep(),
            'ip_address' => Column::clear(),
            'user_agent' => Column::clear(),
        ], keepReason: self::KEEP_OPERATIONAL);
    }

    /**
     * @param  list<array{key: string, via?: array{0: string, 1: string}, where?: array<string, string>}>  $links
     */
    private static function securityLogs(array $links): Source
    {
        return new Source('security_logs', $links, [
            'event' => Column::keep(),
            'created_at' => Column::keep(),
            'attempted_email' => Column::clear(),
            'ip_address' => Column::clear(),
            'user_agent' => Column::clear(),
            'metadata' => Column::clear(),
        ], keepReason: self::KEEP_OPERATIONAL);
    }

    /**
     * @return list<Source>
     */
    private static function sharedPartyDocuments(string $key): array
    {
        return [
            new Source('kontrabons', [['key' => $key]], [
                'kontrabon_number' => Column::keep(),
                'receipt_date' => Column::keep(),
                'recipient_name' => Column::keep(),
                'notes' => Column::keep(),
                'status' => Column::keep(),
            ], keepReason: self::KEEP_BOOKKEEPING, printsMasterData: true),
            new Source('post_dated_checks', [['key' => $key]], [
                'document_number' => Column::keep(),
                'check_number' => Column::keep(),
                'issuer_bank_name' => Column::keep(),
                'issue_date' => Column::keep(),
                'amount' => Column::keep(),
                'notes' => Column::keep(),
                'status' => Column::keep(),
            ], keepReason: self::KEEP_BOOKKEEPING),
        ];
    }

    /**
     * @param  array<class-string<Model>, string>  $documents  tipe dokumen sumber => tabelnya
     */
    private static function taxInvoices(array $documents): Source
    {
        $links = [];
        foreach ($documents as $type => $table) {
            $links[] = ['key' => 'source_id', 'via' => [$table, 'id'], 'where' => ['source_type' => $type]];
        }

        $identity = ['counterparty_name', 'counterparty_npwp_16', 'counterparty_nik', 'counterparty_nitku_22', 'counterparty_address'];

        return new Source('tax_invoices', $links, [
            'tax_invoice_number' => Column::keep(),
            'tax_date' => Column::keep(),
            ...array_fill_keys($identity, Column::keep()),
            'dpp_idr' => Column::keep(),
            'ppn_idr' => Column::keep(),
        ], model: TaxInvoice::class, logKeys: $identity, keepReason: self::KEEP_BOOKKEEPING);
    }

    /**
     * @param  array<string, string>  $documents  kolom penghubung => tabel dokumennya
     */
    private static function withholdingSlips(array $documents): Source
    {
        $links = [];
        foreach ($documents as $key => $table) {
            $links[] = ['key' => $key, 'via' => [$table, 'id']];
        }

        $identity = ['counterparty_name', 'counterparty_npwp_16', 'counterparty_nik', 'counterparty_nitku_22'];

        return new Source('withholding_tax_slips', $links, [
            'slip_number' => Column::keep(),
            'slip_date' => Column::keep(),
            ...array_fill_keys($identity, Column::keep()),
            'dpp_amount' => Column::keep(),
            'withholding_amount' => Column::keep(),
        ], model: WithholdingTaxSlip::class, logKeys: $identity, keepReason: self::KEEP_BOOKKEEPING);
    }

    /**
     * @param  list<string>  $tables
     * @return list<Source>
     */
    private static function journals(array $tables): array
    {
        return [new Source('journal_entries', array_map(
            static fn (string $table): array => ['key' => 'id', 'via' => [$table, 'journal_entry_id']],
            $tables,
        ), [
            'entry_number' => Column::keep(),
            'entry_date' => Column::keep(),
            'reference' => Column::keep(),
            'description' => Column::keep(),
        ], model: JournalEntry::class, keepReason: self::KEEP_BOOKKEEPING), new Source('journal_entry_lines', [
            ['key' => 'journal_entry_id', 'via' => ['journal_entries', 'id']],
        ], [
            'debit' => Column::keep(),
            'credit' => Column::keep(),
            'memo' => Column::keep(),
        ], model: JournalEntryLine::class, keepReason: self::KEEP_BOOKKEEPING)];
    }

    /**
     * Register permintaan ini sendiri: salinan nama, kontak, dan teks bebas ikut dibatasi.
     */
    private static function requestRegister(string $subjectType): Source
    {
        return new Source('personal_data_requests', [['key' => 'subject_id', 'where' => ['subject_type' => $subjectType]]], [
            'request_number' => Column::keep(),
            'type' => Column::keep(),
            'status' => Column::keep(),
            'received_at' => Column::keep(),
            'requester_relation' => Column::keep(),
            'requester_name' => Column::clear(),
            'requester_contact' => Column::clear(),
            'description' => Column::clear(),
            'completion_note' => Column::clear(),
            'verification_note' => Column::scrub(),
            'rejection_reason' => Column::scrub(),
        ], keepReason: self::KEEP_REQUEST_RECORD, identity: true);
    }
}

<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\PeriodClosing;
use App\Models\Permission;
use App\Models\Position;
// use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // User::factory(10)->create();

        // Seed default demo user
        $legacyDemoUser = User::where('email', 'test@example.com')->first();

        if ($legacyDemoUser && ! User::where('email', 'rina.kartika@example.com')->exists()) {
            $legacyDemoUser->update([
                'email' => 'rina.kartika@example.com',
                'name' => 'Rina Kartika',
            ]);
        }

        $testUser = User::updateOrCreate(
            ['email' => 'rina.kartika@example.com'],
            [
                'name' => 'Rina Kartika',
                'password' => Hash::make('password'),
                'email_verified_at' => now(),
            ]
        );

        // Seed admin user for Playwright test
        $admin = User::updateOrCreate(
            ['email' => config('app.admin')],
            [
                'name' => 'Admin User',
                'password' => Hash::make('password'),
                'email_verified_at' => now(),
            ]
        );

        // Seed sample users for approvals
        User::updateOrCreate(
            ['email' => 'manager.hr@example.com'],
            [
                'name' => 'Hendra Wijaya',
                'password' => Hash::make('password'),
                'email_verified_at' => now(),
            ]
        );

        User::updateOrCreate(
            ['email' => 'director.finance@example.com'],
            [
                'name' => 'Dewi Anggraini',
                'password' => Hash::make('password'),
                'email_verified_at' => now(),
            ]
        );

        User::updateOrCreate(
            ['email' => 'staff.it@example.com'],
            [
                'name' => 'Agus Prasetyo',
                'password' => Hash::make('password'),
                'email_verified_at' => now(),
            ]
        );

        $this->call([
            AuthenticationSettingSeeder::class,
            BranchSeeder::class,
            WarehouseSeeder::class,
            DepartmentSeeder::class,
            PositionSeeder::class,
            CustomerCategorySeeder::class,
            SupplierCategorySeeder::class,
            ProductCategorySeeder::class,
            UnitSeeder::class,
            CoaSeeder::class,
            AssetCategorySeeder::class,
            CurrencySeeder::class,
            CashFlowForecastAdjustmentSeeder::class,
            ExpenseCategorySeeder::class,
        ]);

        $branchId = Branch::query()->value('id');
        $companyId = Company::query()->value('id')
            ?? Company::query()->firstOrCreate(['name' => 'PT. Default Company'])->id;

        $legacyDemoEmployee = Employee::where('email', 'test@example.com')->first();

        if ($legacyDemoEmployee && ! Employee::where('email', 'rina.kartika@example.com')->exists()) {
            $legacyDemoEmployee->update([
                'email' => 'rina.kartika@example.com',
                'name' => 'Rina Kartika',
                'employee_id' => 'EMP-000001',
            ]);
        }

        // Demo user employee (ensures CheckPermission middleware finds employee)
        // Karyawan demo: kode berurutan EMP-000001.. tanpa celah. Admin User adalah akun
        // admin (CheckPermission membutuhkan baris employee), bergaji wajar.
        $demoEmployees = [
            [
                'code' => 'EMP-000001', 'name' => 'Rina Kartika', 'email' => 'rina.kartika@example.com',
                'phone' => '081234567800', 'department' => DemoMasterData::DEPARTMENT_OPERATIONS,
                'position' => DemoMasterData::POSITION_MANAGER,
                'salary' => 15000000, 'years' => 3, 'user' => $testUser,
            ],
            [
                'code' => 'EMP-000002', 'name' => 'Admin User', 'email' => config('app.admin'),
                'phone' => '081234567801', 'department' => DemoMasterData::DEPARTMENT_ENGINEERING,
                'position' => DemoMasterData::POSITION_LEAD,
                'salary' => 12000000, 'years' => 4, 'user' => $admin,
            ],
            [
                'code' => 'EMP-000003', 'name' => 'Hendra Wijaya', 'email' => 'hendra.wijaya@example.com',
                'phone' => '081234567891', 'department' => DemoMasterData::DEPARTMENT_HR,
                'position' => DemoMasterData::POSITION_MANAGER,
                'salary' => 15000000, 'years' => 2,
                'user' => User::where('email', 'manager.hr@example.com')->first(),
            ],
            [
                'code' => 'EMP-000004', 'name' => 'Dewi Anggraini', 'email' => 'dewi.anggraini@example.com',
                'phone' => '081234567892', 'department' => DemoMasterData::DEPARTMENT_FINANCE,
                'position' => DemoMasterData::POSITION_DIRECTOR,
                'salary' => 25000000, 'years' => 5,
                'user' => User::where('email', 'director.finance@example.com')->first(),
            ],
            [
                'code' => 'EMP-000005', 'name' => 'Agus Prasetyo', 'email' => 'agus.prasetyo@example.com',
                'phone' => '081234567893', 'department' => DemoMasterData::DEPARTMENT_ENGINEERING,
                'position' => DemoMasterData::POSITION_SENIOR_DEVELOPER,
                'salary' => 12000000, 'years' => 1,
                'user' => User::where('email', 'staff.it@example.com')->first(),
            ],
        ];

        foreach ($demoEmployees as $person) {
            // Kunci: user_id (stabil). Email demo bisa berubah antar versi seed;
            // mencari dengan email ikut berubah dan menimbulkan baris ganda.
            $employee = Employee::updateOrCreate([
                'user_id' => $person['user']->id,
            ], [
                'email' => $person['email'],
                'employee_id' => $person['code'],
                'name' => $person['name'],
                'phone' => $person['phone'],
            ]);

            Employment::updateOrCreate(
                ['employee_id' => $employee->id, 'is_current' => true],
                [
                    'company_id' => $companyId,
                    'department_id' => Department::where('name', $person['department'])->value('id'),
                    'position_id' => Position::where('name', $person['position'])->value('id'),
                    'branch_id' => $branchId,
                    'salary' => $person['salary'],
                    'hire_date' => now()->subYears($person['years']),
                    'employment_status' => 'regular',
                ],
            );
        }

        // Dana kas kecil setelah karyawan ada (custodian). Master saja, tanpa jurnal (T3B-PR1, #1036).
        $this->call(PettyCashSeeder::class);

        // Shift, hari libur nasional, absensi, dan profil HR demo (T3A-PR7a, #1058). Idempoten.
        $this->call([
            WorkShiftSeeder::class,
            PublicHolidaySeeder::class,
            HrAttendanceDemoSeeder::class,
        ]);

        // Batas id jurnal sebelum data demo: jurnal dengan id <= batas dibuat pengguna
        // (atau run seeder sebelumnya) dan nomornya tidak boleh berubah (#503 butir 3).
        $journalIdBoundary = (int) DB::table('journal_entries')->max('id');

        $this->call([
            PermissionSeeder::class,
            PermissionPresetSeeder::class,
            MenuSeeder::class,
            OvertimeRateConfigSeeder::class,
            Pph21TerSeeder::class,
            BpjsRateSeeder::class,
            PayrollComponentSeeder::class,
            LeaveTypeSeeder::class,
            // Master pajak (grup + aturan PPN/PPh 23) dan templat ekspor Coretax; idempoten (#1159).
            TaxRuleSeeder::class,
            CoretaxExportTemplateSeeder::class,
            SettingSampleDataSeeder::class,
            PipelineSampleDataSeeder::class,
            CrmPipelineSeeder::class,
            ApprovalFlowSampleDataSeeder::class,
            // Cuti & lembur di semua tahap (draft, pending, approved, rejected, cancelled) tahun fiskal berjalan (#1162).
            HrmLeaveOvertimeDemoSeeder::class,
            VehicleLoanApprovalFlowSeeder::class,
            ApprovalDelegationSampleDataSeeder::class,
            ProductSampleDataSeeder::class,
            WarehouseReorderPointSeeder::class,
            PurchasingSampleDataSeeder::class,
            ApSampleDataSeeder::class,
            ApMonthlyDemoSeeder::class,
            PurchasingMonthlyDemoSeeder::class,
            AssetSampleDataSeeder::class,
            VehicleLoanSampleDataSeeder::class,
            StockTransferSampleDataSeeder::class,
            InventoryStocktakeSampleDataSeeder::class,
            StockAdjustmentSampleDataSeeder::class,
            StockAdjustmentMonthlyDemoSeeder::class,
            StockMovementSampleDataSeeder::class,
            ArSampleDataSeeder::class,
            ArMonthlyDemoSeeder::class,
            // Dokumen AR/AP terbuka yang tersebar di lima bucket aging (#571 C8).
            DemoAgingSeeder::class,
            // Kontrabon (zero-GL) dan Giro Mundur 3 tahap dengan jurnal statutori (T7B1-PR5, #1591).
            DemoKontrabonGiroSeeder::class,
            // Jejak e-Meterai di semua tahap dan konfigurasi konektor nonaktif (T7B2-PR5, #1624).
            DemoEmeteraiSeeder::class,
            // Job AP OCR selesai dan kebijakan 3-way match nonaktif; draft bill tetap draft tanpa jurnal (#1659).
            DemoApOcrThreeWayMatchSeeder::class,
            // Normalisasi depresiasi aset (semua aset, termasuk kendaraan, sudah
            // ada) sebelum rekonsiliasi GL (W7-05). Harus sebelum GlExtendedSampleDataSeeder,
            // karena periode bulan yang diposting di sini ditutup di seeder tersebut (#423).
            AssetDepreciationNormalizationSeeder::class,
            GlExtendedSampleDataSeeder::class,
            // Beban operasional: komponen variabel per bulan, lalu riwayat run jurnal
            // berulang 13 bulan lewat alur aplikasi (#603 butir 1 & review host).
            OperatingExpenseVariableSeeder::class,
            RecurringJournalRunHistorySeeder::class,
            ReportConfigurationSeeder::class,
            // Anggaran disusun setelah seluruh realisasi terposting agar variance
            // within/warning/over terisi (#603 butir 2).
            BudgetSampleDataSeeder::class,
            DemoFinancialAnomalyAlertsSeeder::class,
            SecurityLogSampleDataSeeder::class,
            AuditLogSampleDataSeeder::class,
            // Halaman Unduh Aplikasi pada demo (#653); dilewati saat APP_ENV=production.
            MobileAppReleaseDemoSeeder::class,
            WmsLotSerialSampleDataSeeder::class,
            // Kurs, revaluasi FX, uang muka, klaim biaya, kas kecil, dan landed cost di semua stage (#1161).
            ExchangeRateDemoSeeder::class,
            FxRevaluationDemoSeeder::class,
            CashAdvanceExpenseClaimDemoSeeder::class,
            PettyCashTransactionDemoSeeder::class,
            LandedCostDemoSeeder::class,
            // Proyek, WBS, timesheet, penagihan, dan pengakuan pendapatan PSAK 115 (T4C-PR6, #1120).
            ProjectDemoSeeder::class,
            // Langganan berulang: paket, siklus hidup, dan catatan penagihan (T4A-PR4, #1112).
            SubscriptionDemoSeeder::class,
            // BOM multi-level, perintah produksi per tahap, dan MRP Run beserta draf dokumennya (#1114).
            ManufacturingDemoSeeder::class,
            // Work center, routing, CRP, inspeksi mutu, subkontrak, dan varians biaya (T6B-PR9, #1347).
            DemoAdvancedManufacturingSeeder::class,
            // API key terlingkup, endpoint webhook, dan riwayat pengiriman (#1163, T4E).
            WebhooksApiDemoSeeder::class,
            // Aturan Visual BPA, katalog aman, dan riwayat eksekusi pada perusahaan utama (T8B-BPA3, #1644).
            DemoBpaRulesSeeder::class,
            // Konfigurasi payment gateway nonaktif bawaan dan riwayat instruksi pembayaran (T5B-PG-PR7, #1223).
            DemoPaymentGatewaySeeder::class,
            // Portal pelanggan/pemasok, aturan & impor mutasi bank, batch H2H AP, dan konfigurasi PJAP
            // nonaktif; seluruhnya membaca master dan pembayaran AP yang sudah ada (T5B-PR12, #1304).
            DemoExternalPortalAndBankH2hSeeder::class,
            // Faktur Pajak, Bukti Potong PPh 23, dan batch ekspor Coretax di semua tahap; hanya membaca
            // dokumen AR/AP yang sudah ada, tanpa jurnal atau mutasi stok (#1159).
            TaxCoretaxDemoSeeder::class,
            // Hierarki zona/rak/bin, stok ber-lot per bin, dan wave/batch picking di gudang demo terpisah (T5C1-PR7, #1320).
            // Dijalankan sebelum O2C agar daftar harga demo mencakup produk WMS dan pesanan demo WMS ikut invarian O2C.
            DemoWmsBinWaveSeeder::class,
            // Order-to-Cash: daftar harga, penawaran, pesanan, surat jalan, retur, dan reservasi di semua tahap (#1160).
            SalesO2cDemoSeeder::class,
            // POS ritel native: terminal, shift Z-Report & closing review, transaksi Digunggung/B2B,
            // refund ber-SoD, dan antrean selisih stok dua mode rekonsiliasi (T6C-POS-PR14, #1271).
            DemoPosRetailSeeder::class,
            // Prospek, peluang, dan aktivitas CRM di semua tahap; memakai cabang, pelanggan, dan pipeline yang sudah ada (#1162).
            CrmDemoSeeder::class,
            // Kanal WhatsApp/Email aktif & nonaktif, percakapan open/pending/closed, dan pesan masuk/keluar (#1520).
            DemoOmnichannelSeeder::class,
            // Kunjungan Field Sales di semua status (planned/checked_in/completed/cancelled) dengan koordinat
            // Indonesia, consent & retensi UU PDP, serta metadata foto (T6C-FS-PR4, #1459).
            DemoFieldSalesSeeder::class,
            // Koneksi marketplace, pemetaan produk/pesanan, dan log sinkronisasi di semua status (T6C-MKT-PR4, #1463).
            DemoMarketplaceSeeder::class,
            // Rekrutmen, penilaian kinerja, shift & lembur, dan log absensi biometrik demo di semua tahap (T6D-PR8, #1398).
            DemoAdvancedHrmSeeder::class,
            // Field kustom lintas entity, nilai realistis, dan definisi laporan pivot (T6A-PR10, #1422).
            // Dijalankan setelah master dan transaksi demo tersedia agar record sasaran sudah ada.
            DemoCustomFieldPivotSeeder::class,
            // Template dokumen berulang AR/AP di semua status dan mode (#2353); tanpa faktur/jurnal.
            DemoRecurringDocumentsSeeder::class,
        ]);

        // Drop-in demo seeders: database/seeders/demo/*.php (anonymous Seeder instances).
        $this->runModularDemoSeeders();

        $this->spreadIdenticalAuditTimestamps();
        $this->renumberDemoJournalEntries($journalIdBoundary);

        // Penutupan tahun lalu paling akhir: jurnal penutup dibentuk setelah semua
        // transaksi demo tercatat, karena penutupan annual mengunci seluruh FY (#571).
        $this->call(DemoPeriodClosingSeeder::class);

        // Jurnal penutup tahunan dibuat ACTION dengan prefix CL-; setelah ditutup, nomornya
        // disamakan ke urutan JV demo agar tetap naik sesuai tanggal (#503 butir 3).
        $this->renumberDemoJournalEntries($journalIdBoundary, includeClosingEntries: true);

        // Data demo penggajian setelah karyawan demo dan data referensi payroll tersedia (T3A-PR8, #1066).
        $this->call(PayrollSampleDataSeeder::class);

        // Riwayat Business Health Check kuartalan dari data demo yang sudah terposting (BHC-PR7, #1227).
        $this->call(DemoBusinessHealthCheckSeeder::class);

        // Assign all permissions to sample users for easy testing. Cari karyawan lewat
        // user_id: email karyawan bisa berbeda dari email user di data demo lama (PR432).
        $allPermissions = Permission::all();
        foreach ([
            'rina.kartika@example.com',
            config('app.admin'),
            'manager.hr@example.com',
            'director.finance@example.com',
            'staff.it@example.com',
        ] as $email) {
            $user = User::where('email', $email)->first();
            $employee = $user
                ? Employee::where('user_id', $user->id)->first()
                : null;
            $employee ??= Employee::where('email', $email)->first();

            if ($employee) {
                $employee->permissions()->sync($allPermissions);
            }
        }
    }

    protected function modularDemoSeedersPath(): string
    {
        return database_path('seeders/demo');
    }

    protected function runModularDemoSeeders(): void
    {
        $dir = $this->modularDemoSeedersPath();

        if (! is_dir($dir)) {
            return;
        }

        $files = array_values(array_filter(glob(rtrim($dir, '/\\') . '/*.php') ?: [], 'is_file'));
        usort($files, static fn (string $a, string $b): int => strcmp(basename($a), basename($b)));

        foreach ($files as $file) {
            $basename = basename($file);

            if (preg_match('/\A[a-z0-9][a-z0-9-]*\.php\z/', $basename) !== 1) {
                throw new RuntimeException("Invalid demo seeder filename [{$basename}] in seeders/demo.");
            }

            $seeder = require $file;

            if (! $seeder instanceof Seeder) {
                throw new RuntimeException("Demo seeder file [{$basename}] must return an instance of " . Seeder::class . '.');
            }

            $context = get_object_vars($this);

            if (isset($context['container'])) {
                $seeder->setContainer($context['container']);
            }

            if (isset($context['command'])) {
                $seeder->setCommand($context['command']);
            }

            $seeder->__invoke();
        }
    }

    /**
     * Nomor jurnal demo dibentuk saat posting, sehingga urutannya mengikuti urutan pembuatan,
     * bukan tanggal jurnal. Nomor JV diurutkan ulang per tahun fiskal menurut tanggal jurnal
     * (lalu id) agar naik sesuai tanggal (#503 butir 3). Dua pass karena entry_number unik.
     *
     * Nomor jurnal yang sudah diposting pengguna tidak boleh berubah: bila ada jurnal JV dengan
     * created_by (dibuat pengguna) yang sudah ada sebelum run ini, renumber dilewati seluruhnya.
     * Jurnal sistem/demo (created_by null) tidak dikunci.
     */
    private function renumberDemoJournalEntries(int $journalIdBoundary, bool $includeClosingEntries = false): void
    {
        // Jurnal demo juga punya created_by (admin) dan journal_type general untuk
        // depresiasi. Kunci renumber hanya untuk jurnal yang benar-benar dibuat
        // pengguna: selain tipe sistem/penutup dan selain jurnal demo DEPR-, beban langsung proyek BL-PRJ-, dan jurnal manual draf demo MNL-DRAFT- (#503, #1120, #1163).
        $hasUserJournal = DB::table('journal_entries')
            ->where('id', '<=', $journalIdBoundary)
            ->where('entry_number', 'like', 'JV-%')
            ->whereNotNull('created_by')
            ->whereNotIn('journal_type', ['system', 'closing', 'st_dispatch', 'st_receive', 'st_shortage'])
            ->where(fn ($query) => $query
                ->whereNull('reference')
                ->orWhere(fn ($reference) => $reference
                    ->where('reference', 'not like', 'DEPR-%')
                    ->where('reference', 'not like', ProjectDemoSeeder::DIRECT_COST_REFERENCE . '-%')
                    ->where('reference', 'not like', GlExtendedSampleDataSeeder::DRAFT_REFERENCE_PREFIX . '%')))
            ->exists();

        if ($hasUserJournal) {
            return;
        }

        $entries = DB::table('journal_entries')
            ->where(function ($query) use ($includeClosingEntries): void {
                $query->where('entry_number', 'like', 'JV-%');

                if ($includeClosingEntries) {
                    $query->orWhere(fn ($closing) => $closing
                        ->where('entry_number', 'like', 'CL-%')
                        ->where('journal_type', 'closing')
                        ->where('source_type', PeriodClosing::class));
                }
            })
            ->orderBy('fiscal_year_id')
            ->orderBy('entry_date')
            ->orderBy('id')
            ->get(['id', 'fiscal_year_id', 'entry_number', 'entry_date']);

        // Pass 1: nomor sementara agar tidak bentrok dengan unique constraint.
        foreach ($entries as $entry) {
            DB::table('journal_entries')->where('id', $entry->id)->update(['entry_number' => "TMP-{$entry->id}"]);
        }

        // Pass 2: nomor final per tahun fiskal, berurutan sesuai tanggal.
        $sequenceByYear = [];
        foreach ($entries as $entry) {
            $year = Carbon::parse($entry->entry_date)->format('Y');
            $key = $entry->fiscal_year_id . '|' . $year;
            $sequenceByYear[$key] = ($sequenceByYear[$key] ?? 0) + 1;

            DB::table('journal_entries')
                ->where('id', $entry->id)
                ->update(['entry_number' => sprintf('JV-%s-%05d', $year, $sequenceByYear[$key])]);
        }
    }

    /**
     * Seeder membuat banyak log pada detik yang sama; geser tiap duplikat
     * beberapa detik agar audit trail tidak tampak identik (W6-14).
     */
    private function spreadIdenticalAuditTimestamps(): void
    {
        foreach (['pipeline_state_logs', 'approval_audit_logs'] as $table) {
            $rows = DB::table($table)->orderBy('id')->get(['id', 'created_at']);
            $seen = [];

            foreach ($rows as $row) {
                $key = (string) $row->created_at;
                $seen[$key] = ($seen[$key] ?? 0) + 1;

                if ($seen[$key] === 1 || $row->created_at === null) {
                    continue;
                }

                DB::table($table)->where('id', $row->id)->update([
                    'created_at' => Carbon::parse($row->created_at)->addSeconds($seen[$key] - 1),
                ]);
            }
        }
    }
}

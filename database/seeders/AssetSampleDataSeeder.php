<?php

namespace Database\Seeders;

use App\Actions\AccountingPosting\PostAssetAcquisitionJournalAction;
use App\Models\Account;
use App\Models\ApprovalAuditLog;
use App\Models\ApprovalFlow;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetLocation;
use App\Models\AssetMaintenance;
use App\Models\AssetModel;
use App\Models\AssetMovement;
use App\Models\AssetStocktake;
use App\Models\AssetStocktakeItem;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Pipeline;
use App\Models\PipelineEntityState;
use App\Models\PipelineState;
use App\Models\PipelineStateLog;
use App\Models\PipelineTransition;
use App\Models\Supplier;
use App\Models\SupplierCategory;
use App\Models\User;
use Database\Seeders\Concerns\ReopensDemoPeriodClosings;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

class AssetSampleDataSeeder extends Seeder
{
    use ReopensDemoPeriodClosings;

    /**
     * Kode aset demo. Seeder yang menyentuh aset lain (mis. normalisasi
     * depresiasi) wajib membatasi diri ke daftar ini agar aset buatan
     * pengguna tidak ikut berubah (#357).
     */
    public const DEMO_ASSET_CODES = [
        'FA-000001', 'FA-000002', 'FA-000003', 'FA-000004',
        'FA-000005', 'FA-000006', 'FA-000007', 'FA-000008',
        'FA-000009', 'FA-000010', 'FA-000011', 'FA-000012',
        // Kendaraan dibuat VehicleLoanSampleDataSeeder, tetap bagian dari demo.
        'FA-000013', 'FA-000014', 'FA-000015',
    ];

    protected function seedDemoData(): void
    {
        $adminUser = User::where('email', config('app.admin'))->first();
        $adminEmployee = Employee::where('email', config('app.admin'))->first();
        $defaultDepartment = Department::query()->orderBy('id')->first();

        $supplier = Supplier::query()->orderBy('id')->first();
        if (! $supplier) {
            $category = SupplierCategory::query()->orderBy('id')->first()
                ?? SupplierCategory::create(['name' => 'General']);

            $branch = Branch::query()->orderBy('id')->first()
                ?? Branch::create(['name' => DemoMasterData::BRANCH_HEAD_OFFICE]);

            $supplier = Supplier::create([
                'name' => 'Default Supplier',
                'email' => 'supplier@example.com',
                'phone' => '0800000000',
                'address' => DemoMasterData::BRANCH_HEAD_OFFICE,
                'branch_id' => $branch->id,
                'category_id' => $category->id,
                'status' => 'active',
            ]);
        }

        // ── Asset Categories ────────────────────────────────────────
        $itCategory = AssetCategory::where('code', 'IT')->first();
        $vehCategory = AssetCategory::where('code', 'KND')->first();
        $offCategory = AssetCategory::where('code', 'PRB')->first();
        $mchCategory = AssetCategory::where('code', 'MSN')->first();

        // ── Asset Models ────────────────────────────────────────────
        $models = [
            [
                'asset_category_id' => $itCategory?->id,
                'manufacturer' => 'Dell',
                'model_name' => 'Laptop Latitude 5430',
                'specs' => ['cpu' => 'i5', 'ram_gb' => 16, 'storage_gb' => 512],
            ],
            [
                'asset_category_id' => $itCategory?->id,
                'manufacturer' => 'HP',
                'model_name' => 'Printer LaserJet Pro',
                'specs' => ['type' => 'printer', 'connection' => 'network'],
            ],
            [
                'asset_category_id' => $vehCategory?->id,
                'manufacturer' => 'Toyota',
                'model_name' => 'Avanza 1.5 G',
                'specs' => ['fuel' => 'gasoline'],
            ],
            [
                'asset_category_id' => $offCategory?->id,
                'manufacturer' => 'IKEA',
                'model_name' => 'Office Desk Standard',
                'specs' => ['material' => 'wood'],
            ],
            [
                'asset_category_id' => $mchCategory?->id,
                'manufacturer' => 'Krisbow',
                'model_name' => 'Packing Machine',
                'specs' => ['power' => '220V'],
            ],
            [
                'asset_category_id' => $itCategory?->id,
                'manufacturer' => 'Lenovo',
                'model_name' => 'ThinkPad X1 Carbon',
                'specs' => ['cpu' => 'i7', 'ram_gb' => 16, 'storage_gb' => 256],
            ],
            [
                'asset_category_id' => $itCategory?->id,
                'manufacturer' => 'Epson',
                'model_name' => 'Proyektor EB-X51',
                'specs' => ['type' => 'projector', 'lumens' => 3800],
            ],
            [
                'asset_category_id' => $offCategory?->id,
                'manufacturer' => 'Krisbow',
                'model_name' => 'Lemari Arsip 4 Laci',
                'specs' => ['material' => 'steel'],
            ],
        ];

        foreach ($models as $data) {
            if (! $data['asset_category_id']) {
                continue;
            }
            AssetModel::updateOrCreate(
                ['asset_category_id' => $data['asset_category_id'], 'model_name' => $data['model_name']],
                $data
            );
        }

        // ── Asset Locations ─────────────────────────────────────────
        $branches = Branch::query()->orderBy('id')->get();
        // Kode lokasi diberi akhiran cabang (mis. OFFICE-01) agar unik lintas
        // cabang, bukan hanya per cabang (W7-17).
        foreach ($branches as $branch) {
            $suffix = str_pad((string) $branch->id, 2, '0', STR_PAD_LEFT);
            $office = AssetLocation::updateOrCreate(
                ['branch_id' => $branch->id, 'code' => "OFFICE-{$suffix}"],
                ['name' => 'Kantor (' . $branch->name . ')', 'parent_id' => null]
            );
            AssetLocation::updateOrCreate(
                ['branch_id' => $branch->id, 'code' => "IT-ROOM-{$suffix}"],
                ['name' => 'Ruang TI (' . $branch->name . ')', 'parent_id' => $office->id]
            );
            AssetLocation::updateOrCreate(
                ['branch_id' => $branch->id, 'code' => "WAREHOUSE-{$suffix}"],
                ['name' => 'Gudang (' . $branch->name . ')', 'parent_id' => null]
            );
        }

        $headOffice = $branches->first();
        if (! $headOffice) {
            return;
        }

        // Kode lokasi demo lama (tanpa akhiran cabang) dilepas dari aset dulu,
        // lalu baris lamanya dihapus. Hanya tiga kode demo yang dicocokkan.
        $legacyLocationIds = AssetLocation::query()
            ->whereIn('code', ['OFFICE', 'IT-ROOM', 'WAREHOUSE'])
            ->pluck('id');

        if ($legacyLocationIds->isNotEmpty()) {
            Asset::query()->whereIn('asset_location_id', $legacyLocationIds)->update(['asset_location_id' => null]);
            AssetLocation::query()->whereIn('id', $legacyLocationIds)->update(['parent_id' => null]);
            AssetLocation::query()->whereIn('id', $legacyLocationIds)->delete();
        }

        $suffix = str_pad((string) $headOffice->id, 2, '0', STR_PAD_LEFT);
        $itRoom = AssetLocation::where('branch_id', $headOffice->id)->where('code', "IT-ROOM-{$suffix}")->first();
        $office = AssetLocation::where('branch_id', $headOffice->id)->where('code', "OFFICE-{$suffix}")->first();
        $warehouse = AssetLocation::where('branch_id', $headOffice->id)->where('code', "WAREHOUSE-{$suffix}")->first();

        // ── Retrieve Models ─────────────────────────────────────────
        $laptopModel = AssetModel::where('model_name', 'Laptop Latitude 5430')->first();
        $printerModel = AssetModel::where('model_name', 'Printer LaserJet Pro')->first();
        $carModel = AssetModel::where('model_name', 'Avanza 1.5 G')->first();
        $deskModel = AssetModel::where('model_name', 'Office Desk Standard')->first();
        $machineModel = AssetModel::where('model_name', 'Packing Machine')->first();
        $thinkpadModel = AssetModel::where('model_name', 'ThinkPad X1 Carbon')->first();
        $projectorModel = AssetModel::where('model_name', 'Proyektor EB-X51')->first();
        $cabinetModel = AssetModel::where('model_name', 'Lemari Arsip 4 Laci')->first();

        // ══════════════════════════════════════════════════════════════
        // SAMPLE ASSETS — One or more per pipeline state
        // ══════════════════════════════════════════════════════════════
        //
        // Pipeline states:
        //   draft       → Baru didaftarkan, belum aktif
        //   active      → Sedang dipakai
        //   maintenance → Sedang diperbaiki
        //   disposed    → Sudah dihapusbukukan
        //   lost        → Hilang
        //   cancelled   → Pendaftaran dibatalkan
        //
        $assetsData = [
            // ─── ACTIVE ─────────────────────────────────────────────
            [
                'asset_code' => 'FA-000001',
                'name' => 'Laptop Kerja Admin',
                'asset_model_id' => $laptopModel?->id,
                'asset_category_id' => $itCategory?->id,
                'serial_number' => 'SN-DELL-001',
                'branch_id' => $headOffice->id,
                'asset_location_id' => $itRoom?->id,
                'department_id' => $defaultDepartment?->id,
                'employee_id' => $adminEmployee?->id,
                'supplier_id' => $supplier->id,
                'purchase_date' => $this->purchaseDate(10, 7),
                'purchase_cost' => 18000000,
                'currency' => 'IDR',
                'warranty_end_date' => now()->addMonths(14)->toDateString(),
                'status' => 'active',
                'condition' => 'good',
                'depreciation_method' => 'straight_line',
                'depreciation_start_date' => $this->purchaseDate(10, 7),
                'useful_life_months' => 36,
                'salvage_value' => 0,
                'accumulated_depreciation' => 0,
                'book_value' => 18000000,
                'pipeline_state' => 'active',
            ],
            [
                'asset_code' => 'FA-000002',
                'name' => 'Printer Kantor Lt. 2',
                'asset_model_id' => $printerModel?->id,
                'asset_category_id' => $itCategory?->id,
                'serial_number' => 'SN-HP-001',
                'branch_id' => $headOffice->id,
                'asset_location_id' => $itRoom?->id,
                'department_id' => $defaultDepartment?->id,
                'employee_id' => null,
                'supplier_id' => $supplier->id,
                'purchase_date' => $this->purchaseDate(6, 13),
                'purchase_cost' => 4500000,
                'currency' => 'IDR',
                'warranty_end_date' => now()->addMonths(18)->toDateString(),
                'status' => 'active',
                'condition' => 'good',
                'depreciation_method' => 'straight_line',
                'depreciation_start_date' => $this->purchaseDate(6, 13),
                'useful_life_months' => 36,
                'salvage_value' => 0,
                'accumulated_depreciation' => 0,
                'book_value' => 4500000,
                'pipeline_state' => 'active',
            ],
            [
                'asset_code' => 'FA-000003',
                'name' => 'Mobil Operasional Toyota Avanza',
                'asset_model_id' => $carModel?->id,
                'asset_category_id' => $vehCategory?->id,
                'serial_number' => 'SN-TYT-001',
                'branch_id' => $headOffice->id,
                'asset_location_id' => null,
                'department_id' => $defaultDepartment?->id,
                'employee_id' => $adminEmployee?->id,
                'supplier_id' => $supplier->id,
                'purchase_date' => $this->purchaseDate(20, 3),
                'purchase_cost' => 260000000,
                'currency' => 'IDR',
                'warranty_end_date' => null,
                'status' => 'active',
                'condition' => 'good',
                'depreciation_method' => 'straight_line',
                'depreciation_start_date' => $this->purchaseDate(20, 3),
                'useful_life_months' => 60,
                'salvage_value' => 0,
                'accumulated_depreciation' => 0,
                'book_value' => 260000000,
                'pipeline_state' => 'active',
            ],

            // ─── DRAFT ──────────────────────────────────────────────
            [
                'asset_code' => 'FA-000004',
                'name' => 'Meja Kerja Staff',
                'asset_model_id' => $deskModel?->id,
                'asset_category_id' => $offCategory?->id,
                'serial_number' => 'SN-IKEA-001',
                'branch_id' => $headOffice->id,
                'asset_location_id' => $warehouse?->id,
                'department_id' => $defaultDepartment?->id,
                'employee_id' => null,
                'supplier_id' => $supplier->id,
                'purchase_date' => now()->subDays(5)->toDateString(),
                'purchase_cost' => 3500000,
                'currency' => 'IDR',
                'warranty_end_date' => now()->addMonths(12)->toDateString(),
                'status' => 'draft',
                'condition' => 'good',
                'depreciation_method' => 'straight_line',
                'depreciation_start_date' => null,
                'useful_life_months' => 60,
                'salvage_value' => 0,
                'accumulated_depreciation' => 0,
                'book_value' => 3500000,
                'pipeline_state' => 'draft',
            ],
            [
                'asset_code' => 'FA-000005',
                'name' => 'Proyektor Ruang Meeting',
                'asset_model_id' => $projectorModel?->id,
                'asset_category_id' => $itCategory?->id,
                'serial_number' => 'SN-EPS-001',
                'branch_id' => $headOffice->id,
                'asset_location_id' => $warehouse?->id,
                'department_id' => null,
                'employee_id' => null,
                'supplier_id' => $supplier->id,
                'purchase_date' => now()->subDays(2)->toDateString(),
                'purchase_cost' => 8500000,
                'currency' => 'IDR',
                'warranty_end_date' => now()->addMonths(24)->toDateString(),
                'status' => 'draft',
                'condition' => 'good',
                'depreciation_method' => 'straight_line',
                'depreciation_start_date' => null,
                'useful_life_months' => 48,
                'salvage_value' => 0,
                'accumulated_depreciation' => 0,
                'book_value' => 8500000,
                'pipeline_state' => 'draft',
            ],

            // ─── IN MAINTENANCE ─────────────────────────────────────
            [
                'asset_code' => 'FA-000006',
                'name' => 'Mesin Packing Gudang',
                'asset_model_id' => $machineModel?->id,
                'asset_category_id' => $mchCategory?->id,
                'serial_number' => 'SN-MCH-001',
                'branch_id' => $headOffice->id,
                'asset_location_id' => $warehouse?->id,
                'department_id' => $defaultDepartment?->id,
                'employee_id' => null,
                'supplier_id' => $supplier->id,
                'purchase_date' => $this->purchaseDate(18, 19),
                'purchase_cost' => 45000000,
                'currency' => 'IDR',
                'warranty_end_date' => now()->subMonths(6)->toDateString(),
                'status' => 'maintenance',
                'condition' => 'needs_repair',
                'depreciation_method' => 'straight_line',
                'depreciation_start_date' => $this->purchaseDate(18, 19),
                'useful_life_months' => 60,
                'salvage_value' => 0,
                'accumulated_depreciation' => 0,
                'book_value' => 45000000,
                'pipeline_state' => 'maintenance',
            ],

            // ─── DISPOSED ───────────────────────────────────────────
            [
                'asset_code' => 'FA-000007',
                'name' => 'Laptop Divisi Keuangan',
                'asset_model_id' => $thinkpadModel?->id,
                'asset_category_id' => $itCategory?->id,
                'serial_number' => 'SN-LNV-001',
                'branch_id' => $headOffice->id,
                'asset_location_id' => null,
                'department_id' => $defaultDepartment?->id,
                'employee_id' => null,
                'supplier_id' => $supplier->id,
                'purchase_date' => $this->purchaseDate(48, 11),
                'purchase_cost' => 22000000,
                'currency' => 'IDR',
                'warranty_end_date' => now()->subYears(2)->toDateString(),
                'status' => 'disposed',
                'condition' => 'damaged',
                'depreciation_method' => 'straight_line',
                'depreciation_start_date' => $this->purchaseDate(48, 11),
                'useful_life_months' => 36,
                'salvage_value' => 0,
                'accumulated_depreciation' => 22000000,
                'book_value' => 0,
                'pipeline_state' => 'disposed',
            ],

            // ─── LOST ───────────────────────────────────────────────
            [
                'asset_code' => 'FA-000008',
                'name' => 'Lemari Arsip',
                'asset_model_id' => $cabinetModel?->id,
                'asset_category_id' => $offCategory?->id,
                'serial_number' => 'SN-KRS-001',
                'branch_id' => $headOffice->id,
                'asset_location_id' => null,
                'department_id' => $defaultDepartment?->id,
                'employee_id' => null,
                'supplier_id' => $supplier->id,
                'purchase_date' => $this->purchaseDate(24, 5),
                'purchase_cost' => 2800000,
                'currency' => 'IDR',
                'warranty_end_date' => null,
                'status' => 'lost',
                'condition' => 'good',
                'depreciation_method' => 'straight_line',
                'depreciation_start_date' => $this->purchaseDate(24, 5),
                'useful_life_months' => 60,
                'salvage_value' => 0,
                'accumulated_depreciation' => 0,
                'book_value' => 2800000,
                'pipeline_state' => 'lost',
            ],

            // ─── CANCELLED ──────────────────────────────────────────
            [
                'asset_code' => 'FA-000009',
                'name' => 'Meja Kerja Cadangan',
                'asset_model_id' => $deskModel?->id,
                'asset_category_id' => $offCategory?->id,
                'serial_number' => 'SN-IKEA-002',
                'branch_id' => $headOffice->id,
                'asset_location_id' => null,
                'department_id' => null,
                'employee_id' => null,
                'supplier_id' => $supplier->id,
                'purchase_date' => now()->subMonths(1)->toDateString(),
                'purchase_cost' => 3500000,
                'currency' => 'IDR',
                'warranty_end_date' => null,
                'status' => 'draft',  // DB enum doesn't have 'cancelled'; pipeline state tracks it
                'condition' => 'good',
                'depreciation_method' => 'straight_line',
                'depreciation_start_date' => null,
                'useful_life_months' => 60,
                'salvage_value' => 0,
                'accumulated_depreciation' => 0,
                'book_value' => 3500000,
                'pipeline_state' => 'cancelled',
            ],

            // ─── ASSETS WITH APPROVAL INTEGRATION ───────────────────
            [
                'asset_code' => 'FA-000010',
                'name' => 'Rak Server High-End',
                'asset_model_id' => null,
                'asset_category_id' => $itCategory?->id,
                'serial_number' => 'SN-SRV-001',
                'branch_id' => $headOffice->id,
                'asset_location_id' => $itRoom?->id,
                'department_id' => $defaultDepartment?->id,
                'employee_id' => null,
                'supplier_id' => $supplier->id,
                'purchase_date' => now()->toDateString(),
                'purchase_cost' => 150000000, // > 100M
                'currency' => 'IDR',
                'warranty_end_date' => now()->addYears(3)->toDateString(),
                'status' => 'draft',
                'condition' => 'good',
                'depreciation_method' => 'straight_line',
                'depreciation_start_date' => null,
                'useful_life_months' => 60,
                'salvage_value' => 0,
                'accumulated_depreciation' => 0,
                'book_value' => 150000000,
                'pipeline_state' => 'draft',
                'approval_flow_code' => 'asset_registration_high_value',
                'approval_status' => 'pending',
            ],
            [
                'asset_code' => 'FA-000011',
                'name' => 'Toyota Camry',
                'asset_model_id' => null,
                'asset_category_id' => $vehCategory?->id,
                'serial_number' => 'SN-TYT-002',
                'branch_id' => $headOffice->id,
                'asset_location_id' => null,
                'department_id' => $defaultDepartment?->id,
                'employee_id' => null,
                'supplier_id' => $supplier->id,
                'purchase_date' => $this->purchaseDate(14, 21),
                'purchase_cost' => 450000000,
                'currency' => 'IDR',
                'warranty_end_date' => null,
                'status' => 'active',
                'condition' => 'good',
                'depreciation_method' => 'straight_line',
                'depreciation_start_date' => $this->purchaseDate(14, 21),
                'useful_life_months' => 60,
                'salvage_value' => 0,
                'accumulated_depreciation' => 90000000,
                'book_value' => 360000000,
                'pipeline_state' => 'active',
            ],
            [
                'asset_code' => 'FA-000012',
                'name' => 'Printer Inkjet',
                'asset_model_id' => null,
                'asset_category_id' => $itCategory?->id,
                'serial_number' => 'SN-EPS-002',
                'branch_id' => $headOffice->id,
                'asset_location_id' => null,
                'department_id' => $defaultDepartment?->id,
                'employee_id' => null,
                'supplier_id' => $supplier->id,
                'purchase_date' => now()->subYears(4)->toDateString(),
                'purchase_cost' => 5000000,
                'currency' => 'IDR',
                'warranty_end_date' => null,
                'status' => 'disposed',
                'condition' => 'damaged',
                'depreciation_method' => 'straight_line',
                'depreciation_start_date' => now()->subYears(4)->toDateString(),
                'useful_life_months' => 36,
                'salvage_value' => 0,
                'accumulated_depreciation' => 5000000,
                'book_value' => 0,
                'pipeline_state' => 'disposed',
            ],
        ];

        // ── Create Assets + Initial Movements ───────────────────────
        foreach ($assetsData as $data) {
            $pipelineStateCode = $data['pipeline_state'];
            $approvalFlowCode = $data['approval_flow_code'] ?? null;
            $approvalStatus = $data['approval_status'] ?? null;
            // Aset disposed wajib punya movement dispose (jalur resmi pelepasan,
            // sumber jurnal pelepasan dan tautan di profil aset).
            $isDisposal = $data['is_disposal'] ?? ($data['status'] === 'disposed');

            unset($data['pipeline_state']);
            unset($data['approval_flow_code']);
            unset($data['approval_status']);
            unset($data['is_disposal']);

            $asset = Asset::updateOrCreate(['asset_code' => $data['asset_code']], $data);

            // Perolehan dijurnal dari nilai register (#357). Draft dan aset
            // yang dibatalkan belum dikapitalisasi, jadi tidak diposting.
            // Aset disposed sebelum fiscal year terbuka tidak masuk saldo awal.
            $acquisitionJournal = app(PostAssetAcquisitionJournalAction::class);

            if ($acquisitionJournal->isPostable($asset)) {
                $acquisitionJournal->execute($asset);
            }

            AssetMovement::updateOrCreate(
                ['asset_id' => $asset->id, 'movement_type' => 'acquired', 'moved_at' => $asset->purchase_date],
                [
                    'from_branch_id' => null,
                    'to_branch_id' => $asset->branch_id,
                    'from_location_id' => null,
                    'to_location_id' => $asset->asset_location_id,
                    'from_department_id' => null,
                    'to_department_id' => $asset->department_id,
                    'from_employee_id' => null,
                    'to_employee_id' => $asset->employee_id,
                    'reference' => 'Akuisisi awal',
                    'notes' => null,
                    'created_by' => $adminUser?->id,
                ]
            );

            // Handle Disposal Movement
            if ($isDisposal) {
                AssetMovement::updateOrCreate(
                    ['asset_id' => $asset->id, 'movement_type' => 'dispose'],
                    [
                        'moved_at' => now(),
                        'from_branch_id' => $asset->branch_id,
                        'to_branch_id' => null,
                        'from_location_id' => $asset->asset_location_id,
                        'to_location_id' => null,
                        'from_department_id' => $asset->department_id,
                        'to_department_id' => null,
                        'from_employee_id' => $asset->employee_id,
                        'to_employee_id' => null,
                        'reference' => 'DISP-' . $asset->asset_code,
                        'notes' => 'Penghapusan aset atas persetujuan manajemen',
                        'created_by' => $adminUser?->id,
                    ]
                );
            }

            // Handle Approval Requests
            if ($approvalFlowCode) {
                $flow = ApprovalFlow::where('code', $approvalFlowCode)->first();
                if ($flow) {
                    // Pengajuan mengikuti tanggal pembelian (setelah log Draft 08:00 pada hari itu),
                    // bukan now(), agar tidak lebih awal dari riwayat pipeline (#459 butir 6).
                    $submittedAt = Carbon::parse($asset->purchase_date)->startOfDay()->setTime(10, 0);
                    $completedAt = $approvalStatus === 'approved'
                        ? $submittedAt->copy()->addHour()
                        : null;

                    $request = ApprovalRequest::updateOrCreate(
                        [
                            'approvable_type' => Asset::class,
                            'approvable_id' => $asset->id,
                            'approval_flow_id' => $flow->id,
                        ],
                        [
                            'current_step_order' => $approvalStatus === 'approved' ? $flow->steps()->count() : 1,
                            'status' => $approvalStatus,
                            'submitted_by' => $adminUser?->id,
                            'submitted_at' => $submittedAt,
                            'completed_at' => $completedAt,
                        ]
                    );

                    ApprovalAuditLog::updateOrCreate(
                        [
                            'approval_request_id' => $request->id,
                            'event' => 'submitted',
                        ],
                        [
                            'approvable_type' => Asset::class,
                            'approvable_id' => $asset->id,
                            'actor_user_id' => $adminUser?->id,
                            'step_order' => null,
                            'ip_address' => '127.0.0.1',
                            'user_agent' => 'Seeder',
                            'created_at' => $submittedAt,
                            'metadata' => [
                                'source' => 'AssetSampleDataSeeder',
                                'approval_status' => $approvalStatus,
                                'asset_code' => $asset->asset_code,
                            ],
                        ]
                    );

                    // Create Steps
                    foreach ($flow->steps as $step) {
                        ApprovalRequestStep::updateOrCreate(
                            [
                                'approval_request_id' => $request->id,
                                'approval_flow_step_id' => $step->id,
                            ],
                            [
                                'step_order' => $step->step_order,
                                'status' => $approvalStatus === 'approved'
                                    ? 'approved'
                                    : ($step->step_order === 1 ? 'pending' : 'pending'),
                                'acted_by' => $approvalStatus === 'approved' ? $step->approver_user_id : null,
                                'action' => $approvalStatus === 'approved' ? 'approve' : null,
                                'comments' => $approvalStatus === 'approved' ? 'Approved via seeder' : null,
                                'acted_at' => $approvalStatus === 'approved' ? now() : null,
                            ]
                        );

                        if ($approvalStatus === 'approved') {
                            ApprovalAuditLog::updateOrCreate(
                                [
                                    'approval_request_id' => $request->id,
                                    'event' => 'step_approved',
                                    'step_order' => $step->step_order,
                                ],
                                [
                                    'approvable_type' => Asset::class,
                                    'approvable_id' => $asset->id,
                                    'actor_user_id' => $step->approver_user_id,
                                    'ip_address' => '127.0.0.1',
                                    'user_agent' => 'Seeder',
                                    'metadata' => [
                                        'source' => 'AssetSampleDataSeeder',
                                        'comments' => 'Approved via seeder',
                                        'asset_code' => $asset->asset_code,
                                    ],
                                ]
                            );
                        }
                    }

                    if ($approvalStatus === 'approved') {
                        ApprovalAuditLog::updateOrCreate(
                            [
                                'approval_request_id' => $request->id,
                                'event' => 'completed',
                            ],
                            [
                                'approvable_type' => Asset::class,
                                'approvable_id' => $asset->id,
                                'actor_user_id' => $flow->steps()->orderByDesc('step_order')->value('approver_user_id'),
                                'step_order' => $flow->steps()->max('step_order'),
                                'ip_address' => '127.0.0.1',
                                'user_agent' => 'Seeder',
                                'metadata' => [
                                    'source' => 'AssetSampleDataSeeder',
                                    'asset_code' => $asset->asset_code,
                                ],
                            ]
                        );
                    }
                }
            }
        }

        // ── Pipeline Assignment ─────────────────────────────────────
        $pipeline = Pipeline::where('code', 'asset_lifecycle')->where('is_active', true)->first();
        if (! $pipeline) {
            return;
        }

        $pipelineStates = PipelineState::where('pipeline_id', $pipeline->id)->get()->keyBy('code');
        $transitions = PipelineTransition::where('pipeline_id', $pipeline->id)->with(['fromState', 'toState'])->get();

        // Map transition by "from_code -> to_code"
        $transitionMap = [];
        foreach ($transitions as $t) {
            $key = $t->fromState->code . '->' . $t->toState->code;
            $transitionMap[$key] = $t;
        }

        // Define the transition paths each asset took to reach its current state
        // Each entry: [from_state_code, to_state_code, comment, days_ago]
        $transitionHistory = [
            // FA-000001: draft → active (10 months ago)
            'FA-000001' => [
                ['draft', 'active', null, 21],
            ],
            // FA-000002: draft → active (6 months ago)
            'FA-000002' => [
                ['draft', 'active', null, 9],
            ],
            // FA-000003: draft → active (20 months ago)
            'FA-000003' => [
                ['draft', 'active', null, 35],
            ],
            // FA-000004: stays in draft (no transitions)
            'FA-000004' => [],
            // FA-000005: stays in draft (no transitions)
            'FA-000005' => [],
            // FA-000006: draft → active → maintenance
            'FA-000006' => [
                ['draft', 'active', null, 45],
                ['active', 'maintenance', null, 3],
            ],
            // FA-000007: draft → active → disposed
            'FA-000007' => [
                ['draft', 'active', null, 70],
                [
                    'active',
                    'disposed',
                    'Laptop sudah melewati masa manfaat 3 tahun, layar retak dan keyboard tidak berfungsi. '
                        . 'Disetujui untuk dihapusbukukan.',
                    60,
                ],
            ],
            // FA-000008: draft → active → lost
            'FA-000008' => [
                ['draft', 'active', null, 55],
                [
                    'active',
                    'lost',
                    'Filing cabinet tidak ditemukan setelah proses pindah kantor dari Gedung A ke Gedung B. '
                        . 'Sudah dicari selama 2 minggu.',
                    30,
                ],
            ],
            // FA-000009: draft → cancelled
            'FA-000009' => [
                ['draft', 'cancelled', null, 25],
            ],
            // FA-000010: stays in draft
            'FA-000010' => [],
            // FA-000011: draft → active
            'FA-000011' => [
                ['draft', 'active', null, 28],
            ],
            // FA-000012: draft → active → disposed
            'FA-000012' => [
                ['draft', 'active', null, 55],
                ['active', 'disposed', 'Approved via seeder', 10],
            ],
        ];

        foreach ($assetsData as $data) {
            $asset = Asset::where('asset_code', $data['asset_code'])->first();
            if (! $asset) {
                continue;
            }

            // Ensure target state exists, fallback to draft if not
            $targetStateCode = $data['pipeline_state'] ?? 'draft';
            $targetState = $pipelineStates[$targetStateCode] ?? $pipelineStates['draft'];

            // Update or create entity state record
            $entityState = PipelineEntityState::updateOrCreate(
                [
                    'pipeline_id' => $pipeline->id,
                    'entity_type' => 'App\Models\Asset',
                    'entity_id' => $asset->id,
                ],
                [
                    'current_state_id' => $targetState->id,
                    'last_transitioned_by' => $adminUser?->id,
                    'last_transitioned_at' => now(),
                ]
            );

            // Riwayat dibangun ulang setiap seed (idempoten) dan mengikuti tanggal
            // pembelian aset, bukan now(). Transisi pertama di hari pembelian.
            $history = $transitionHistory[$data['asset_code']] ?? [];
            $purchaseDate = Carbon::parse($asset->purchase_date)->startOfDay()->setTime(8, 0);
            $performedBy = $adminUser?->id;

            PipelineStateLog::query()
                ->where('pipeline_entity_state_id', $entityState->id)
                ->delete();

            // Transisi dihitung mundur dari tanggal seed (days_ago), berurutan
            // dan tidak pernah lebih awal dari tanggal pembelian.
            $cursor = $purchaseDate->copy();
            $logs = [[
                'from_state_id' => null,
                'to_state_id' => $pipelineStates['draft']->id,
                'transition_id' => null,
                'comment' => 'Initial pipeline assignment',
                'created_at' => $cursor->copy(),
            ]];

            foreach ($history as $step) {
                [$fromCode, $toCode, $comment, $daysAgo] = $step;
                $fromState = $pipelineStates[$fromCode] ?? null;
                $toState = $pipelineStates[$toCode] ?? null;

                if (! $fromState || ! $toState) {
                    continue;
                }

                $transition = $transitionMap["{$fromCode}->{$toCode}"] ?? null;
                $transitionAt = now()->subDays($daysAgo)->setTime(8, 0);
                if ($transitionAt->lt($cursor)) {
                    $transitionAt = $cursor->copy()->addHour();
                }
                $cursor = $transitionAt->copy();

                $logs[] = [
                    'from_state_id' => $fromState->id,
                    'to_state_id' => $toState->id,
                    'transition_id' => $transition?->id,
                    'comment' => $comment,
                    'created_at' => $transitionAt->copy(),
                ];
            }

            foreach ($logs as $log) {
                PipelineStateLog::create(array_merge($log, [
                    'pipeline_entity_state_id' => $entityState->id,
                    'entity_type' => 'App\Models\Asset',
                    'entity_id' => $asset->id,
                    'performed_by' => $performedBy,
                ]));
            }

            // last_transitioned_at = transisi terakhir (relatif tanggal seed), bukan
            // tanggal pembelian; sebagian melewati ambang stale default 7 hari.
            $entityState->update([
                'current_state_id' => $targetState->id,
                'last_transitioned_at' => $cursor->copy(),
            ]);
        }

        // ── Additional Sample Data (Movements, Maintenance, etc.) ───
        // Department mengikuti jenis aset, bukan default HR (W6-16).
        $departmentByAssetCode = [
            'FA-000003' => DemoMasterData::DEPARTMENT_OPERATIONS,
            'FA-000010' => DemoMasterData::DEPARTMENT_ENGINEERING,
            'FA-000011' => DemoMasterData::DEPARTMENT_OPERATIONS,
        ];

        foreach ($departmentByAssetCode as $assetCode => $departmentName) {
            $department = Department::query()->where('name', $departmentName)->first();
            $departmentAsset = Asset::query()->where('asset_code', $assetCode)->first();

            if (! $department || ! $departmentAsset) {
                continue;
            }

            $departmentAsset->update(['department_id' => $department->id]);
            AssetMovement::query()
                ->where('asset_id', $departmentAsset->id)
                ->where('movement_type', 'acquired')
                ->update(['to_department_id' => $department->id]);
        }

        $laptopAsset = Asset::where('asset_code', 'FA-000001')->first();
        $printerAsset = Asset::where('asset_code', 'FA-000002')->first();
        $carAsset = Asset::where('asset_code', 'FA-000003')->first();
        $machineAsset = Asset::where('asset_code', 'FA-000006')->first();

        // Transfer: Printer moved from IT Room to Office
        if ($printerAsset && $office && $itRoom && $defaultDepartment) {
            if (! AssetMovement::where('asset_id', $printerAsset->id)->where('movement_type', 'transfer')->exists()) {
                AssetMovement::create([
                    'asset_id' => $printerAsset->id,
                    'movement_type' => 'transfer',
                    'moved_at' => now()->subMonths(2)->toDateString(),
                    'from_branch_id' => $headOffice->id,
                    'to_branch_id' => $headOffice->id,
                    'from_location_id' => $itRoom->id,
                    'to_location_id' => $office->id,
                    'from_department_id' => $defaultDepartment->id,
                    'to_department_id' => $defaultDepartment->id,
                    'reference' => 'TRF-' . now()->format('Y') . '-000001',
                    'notes' => 'Dipindahkan ke lantai 2 untuk penggunaan bersama.',
                    'created_by' => $adminUser?->id,
                ]);
            }
        }

        // Maintenance: Laptop screen replacement (completed)
        if ($laptopAsset && ! AssetMaintenance::where('asset_id', $laptopAsset->id)->exists()) {
            AssetMaintenance::create([
                'asset_id' => $laptopAsset->id,
                'supplier_id' => $supplier->id,
                'maintenance_type' => 'corrective',
                'notes' => 'Penggantian layar LCD — layar retak akibat terjatuh.',
                'scheduled_at' => now()->subMonths(3)->toDateString(),
                'performed_at' => now()->subMonths(3)->addDays(2)->toDateString(),
                'cost' => 1500000,
                'status' => 'completed',
                'created_by' => $adminUser?->id,
            ]);
        }

        // Maintenance: Machine repair (in progress)
        if ($machineAsset && ! AssetMaintenance::where('asset_id', $machineAsset->id)->exists()) {
            AssetMaintenance::create([
                'asset_id' => $machineAsset->id,
                'supplier_id' => $supplier->id,
                'maintenance_type' => 'corrective',
                'notes' => 'Motor penggerak belt conveyor mati. Menunggu spare part dari supplier.',
                'scheduled_at' => now()->subDays(14)->toDateString(),
                'cost' => 7500000,
                'status' => 'in_progress',
                'created_by' => $adminUser?->id,
            ]);
        }

        // Maintenance: Car routine service (scheduled)
        if ($carAsset && ! AssetMaintenance::where('asset_id', $carAsset->id)->exists()) {
            AssetMaintenance::create([
                'asset_id' => $carAsset->id,
                'supplier_id' => $supplier->id,
                'maintenance_type' => 'preventive',
                'notes' => 'Servis rutin 10.000 KM — ganti oli, filter, dan pengecekan umum.',
                'scheduled_at' => now()->addDays(5)->toDateString(),
                'status' => 'scheduled',
                'created_by' => $adminUser?->id,
            ]);
        }

        // Stocktake
        if (! AssetStocktake::where('branch_id', $headOffice->id)->exists()) {
            $stocktake = AssetStocktake::create([
                'branch_id' => $headOffice->id,
                'reference' => 'STO-' . date('Y') . '-000001',
                'planned_at' => now()->subDays(1),
                'performed_at' => now(),
                'status' => 'completed',
                'created_by' => $adminUser?->id,
            ]);

            if ($laptopAsset) {
                AssetStocktakeItem::create([
                    'asset_stocktake_id' => $stocktake->id,
                    'asset_id' => $laptopAsset->id,
                    'expected_branch_id' => $headOffice->id,
                    'expected_location_id' => $itRoom?->id,
                    'found_branch_id' => $headOffice->id,
                    'found_location_id' => $itRoom?->id,
                    'result' => 'found',
                    'checked_at' => now(),
                    'checked_by' => $adminUser?->id,
                ]);
            }

            if ($printerAsset) {
                AssetStocktakeItem::create([
                    'asset_stocktake_id' => $stocktake->id,
                    'asset_id' => $printerAsset->id,
                    'expected_branch_id' => $headOffice->id,
                    'expected_location_id' => $office?->id,
                    'result' => 'missing',
                    'checked_at' => now(),
                    'checked_by' => $adminUser?->id,
                ]);
            }

            if ($carAsset) {
                AssetStocktakeItem::create([
                    'asset_stocktake_id' => $stocktake->id,
                    'asset_id' => $carAsset->id,
                    'expected_branch_id' => $headOffice->id,
                    'expected_location_id' => null,
                    'found_branch_id' => $headOffice->id,
                    'found_location_id' => null,
                    'result' => 'found',
                    'checked_at' => now(),
                    'checked_by' => $adminUser?->id,
                ]);
            }
        }

        $this->seedPendingStocktakes($headOffice, $adminUser, $laptopAsset, $printerAsset, $itRoom, $office);

        // Depreciation accounts: assign the dedicated contra-asset and expense
        // accounts so depreciation runs post to the right GL accounts (W7-05).
        // The actual depreciation run is created by
        // AssetDepreciationNormalizationSeeder once every asset (including
        // vehicles) exists.
        $expenseAcc = Account::query()->where('code', '53000')->first();
        $accumAcc = Account::query()->where('code', '12200')->first();

        if ($expenseAcc && $accumAcc) {
            Asset::query()->whereIn('asset_code', self::DEMO_ASSET_CODES)->update([
                'depreciation_expense_account_id' => $expenseAcc->id,
                'accumulated_depr_account_id' => $accumAcc->id,
            ]);
        }
    }

    /**
     * Inventarisasi aset yang belum selesai (#1163): satu `draft` tanpa item dan satu `in_progress` dengan sebagian aset
     * sudah dicek (hasil `found`, sehingga tidak muncul di laporan selisih). Kunci alami (cabang, referensi); jadwal
     * relatif terhadap hari ini.
     */
    private function seedPendingStocktakes(Branch $branch, ?User $user, ?Asset $laptop, ?Asset $printer, ?AssetLocation $itRoom, ?AssetLocation $office): void
    {
        $year = date('Y');

        AssetStocktake::updateOrCreate(
            ['branch_id' => $branch->id, 'reference' => "STO-{$year}-000002"],
            ['planned_at' => now()->addDays(7)->startOfDay()->addHours(9), 'performed_at' => null, 'status' => 'draft', 'created_by' => $user?->id],
        );

        $active = AssetStocktake::updateOrCreate(
            ['branch_id' => $branch->id, 'reference' => "STO-{$year}-000003"],
            ['planned_at' => now()->startOfDay()->addHours(8), 'performed_at' => null, 'status' => 'in_progress', 'created_by' => $user?->id],
        );

        foreach ([[$laptop, $itRoom], [$printer, $office]] as [$asset, $location]) {
            if ($asset === null) {
                continue;
            }

            AssetStocktakeItem::updateOrCreate(
                ['asset_stocktake_id' => $active->id, 'asset_id' => $asset->id],
                [
                    'expected_branch_id' => $branch->id,
                    'expected_location_id' => $location?->id,
                    'found_branch_id' => $branch->id,
                    'found_location_id' => $location?->id,
                    'result' => 'found',
                    'checked_at' => now(),
                    'checked_by' => $user?->id,
                ],
            );
        }
    }

    /**
     * Tanggal beli demo: relatif terhadap awal bulan ini, dengan hari yang
     * berbeda per aset, sehingga tidak semua jatuh di tanggal yang sama (W7-15).
     */
    private function purchaseDate(int $monthsAgo, int $dayOfMonth): string
    {
        return now()->startOfMonth()
            ->subMonths($monthsAgo)
            ->addDays(min($dayOfMonth, 28) - 1)
            ->toDateString();
    }
}

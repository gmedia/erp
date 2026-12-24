<?php

namespace App\Http\Controllers;

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Companies\AbstractCompanyRequest;
use App\Http\Requests\Companies\IndexCompanyRequest;
use App\Http\Requests\Companies\StoreCompanyRequest;
use App\Http\Requests\Companies\UpdateCompanyRequest;
use App\Http\Resources\Companies\CompanyResource;
use App\Models\ApDisbursementBatch;
use App\Models\Asset;
use App\Models\AssetDepreciationRun;
use App\Models\BankReconciliationRule;
use App\Models\BankStatementImport;
use App\Models\BomRouting;
use App\Models\Budget;
use App\Models\Company;
use App\Models\ConsolidationElimination;
use App\Models\ConsolidationRun;
use App\Models\Customer;
use App\Models\IntercompanyTransaction;
use App\Models\JobApplicant;
use App\Models\JobOffer;
use App\Models\JobVacancy;
use App\Models\OvertimeRule;
use App\Models\PjapConfig;
use App\Models\PjapSubmission;
use App\Models\PortalAccount;
use App\Models\Product;
use App\Models\QcInspection;
use App\Models\QcInspectionPlan;
use App\Models\ShiftPattern;
use App\Models\ShiftRotation;
use App\Models\ShiftSwapRequest;
use App\Models\SubcontractComponentIssue;
use App\Models\SubcontractOrder;
use App\Models\Supplier;
use App\Models\TaxGroup;
use App\Models\WarehouseBin;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickTaskAllocation;
use App\Models\WarehousePickWave;
use App\Models\WarehousePutawayRule;
use App\Models\WarehouseRack;
use App\Models\WarehouseZone;
use App\Models\WorkCenter;
use App\Services\Operations\CompanyBootstrapService;
use App\Support\BrandingStorage;
use App\Support\ExportStorage;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Master perusahaan / entitas hukum (T4D-PR1, #1069). Route key `ulid` (Rule 10).
 *
 * Perusahaan bersifat global (tanpa cabang), sehingga tidak ada branch scoping. Akses dijaga
 * permission `company*`; tanpa `view_all_companies` pengguna hanya melihat dan mengubah perusahaannya
 * sendiri (#1944). Logo dan gambar tanda tangan PDF diunggah via token chunk upload (purpose `company_entity_logo`
 * dan `company_signature`).
 */
class CompanyController extends Controller
{
    use ResolvesCompanyScope;

    private const SORTABLE = ['code', 'name', 'consolidation_method', 'is_active', 'created_at'];

    /** Menentukan struktur grup: hanya boleh diganti pemegang `view_all_companies`. */
    private const GROUP_STRUCTURE_FIELDS = ['is_default', 'parent_company_id'];

    /** Input berkas: diolah `applyImages()`, bukan kolom tabel. */
    private const IMAGE_INPUTS = ['logo_upload_id', 'pdf_signature_upload_id', 'clear_pdf_signature'];

    public function __construct(
        private readonly PromoteChunkedUploadAction $promote,
        private readonly CompanyBootstrapService $bootstrap,
    ) {}

    public function index(IndexCompanyRequest $request): JsonResponse
    {
        $scopeCompanyId = $this->scopeCompanyId($request);

        $sort = in_array($request->input('sort'), self::SORTABLE, true)
            ? (string) $request->input('sort')
            : 'code';
        $direction = $request->input('direction') === 'desc' ? 'desc' : 'asc';

        $companies = Company::query()
            ->with(['parentCompany:id,ulid,code,name', 'baseCurrency:id,code,name'])
            ->withCount(['branches', 'subsidiaries'])
            ->when($scopeCompanyId !== null, fn (Builder $query) => $query->whereKey($scopeCompanyId))
            ->when(
                is_string($request->input('search')) && $request->input('search') !== '',
                fn (Builder $query) => $this->applySearch($query, (string) $request->input('search')),
            )
            ->when(
                $request->has('is_active') && $request->input('is_active') !== null,
                fn (Builder $query) => $query->where('is_active', $request->boolean('is_active')),
            )
            ->when(
                is_string($request->input('consolidation_method')) && $request->input('consolidation_method') !== '',
                fn (Builder $query) => $query->where('consolidation_method', (string) $request->input('consolidation_method')),
            )
            ->orderBy($sort, $direction)
            ->orderBy('id')
            ->paginate((int) $request->integer('per_page', 15));

        return CompanyResource::collection($companies)->response();
    }

    public function store(StoreCompanyRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $company = DB::transaction(function () use ($validated): Company {
            $company = new Company(Arr::except($validated, self::IMAGE_INPUTS));
            $this->applyImages($company, $validated);
            $company->save();

            if ($company->is_default) {
                $this->demoteOtherDefaults($company);
            }

            // Dokumen hanya boleh memakai pajak perusahaannya sendiri (#1946).
            $this->bootstrap->provisionTaxRules($company);

            // Muat nilai default kolom DB agar respons 201 tidak berisi null.
            return $company->refresh();
        });

        return (new CompanyResource($this->loadRelations($company)))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Company $company): JsonResponse
    {
        return (new CompanyResource($this->loadRelations($company)))->response();
    }

    public function update(UpdateCompanyRequest $request, Company $company): JsonResponse
    {
        $validated = $request->validated();

        if ($this->scopeCompanyId($request) !== null) {
            // Nilainya sudah dipastikan tidak berubah; jangan menimpa perubahan admin yang terjadi bersamaan.
            $validated = Arr::except($validated, self::GROUP_STRUCTURE_FIELDS);
        }

        $replacedImages = [];

        $company = DB::transaction(function () use ($company, $validated, &$replacedImages): Company {
            $company = $this->lockCompanies($company);
            $previousImages = $this->storedImages($company);

            $parentId = $validated['parent_company_id'] ?? null;

            // Verifikasi ulang siklus di bawah lock: aman terhadap PUT A->B dan B->A bersamaan.
            if ($parentId !== null && Company::parentChainReaches((int) $parentId, $company->id)) {
                throw ValidationException::withMessages([
                    'parent_company_id' => __('company.parent_cycle'),
                ]);
            }

            $company->fill(Arr::except($validated, self::IMAGE_INPUTS));
            $this->applyImages($company, $validated);
            $company->save();
            $replacedImages = array_diff_assoc($previousImages, $this->storedImages($company));

            if ($company->is_default) {
                $this->demoteOtherDefaults($company);
            }

            return $company;
        });

        $this->deleteStoredImages($replacedImages);

        return (new CompanyResource($this->loadRelations($company)))->response();
    }

    public function destroy(Company $company): JsonResponse
    {
        $images = [];

        $response = DB::transaction(function () use ($company, &$images): JsonResponse {
            // Lock baris agar insert employments/cabang bersamaan menunggu (FK mengambil shared lock).
            $locked = Company::query()->lockForUpdate()->findOrFail($company->id);

            $this->guardDeletable($locked);

            $images = $this->storedImages($locked);

            return $this->destroyModel($locked);
        });

        $this->deleteStoredImages($images);

        return $response;
    }

    /**
     * Cakupan diperiksa SEBELUM FormRequest divalidasi (anti-oracle 422 lintas perusahaan). Menggantikan
     * middleware `ResolvesCompanyScope`, karena record di sini adalah perusahaan itu sendiri (tanpa `company_id`).
     *
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [[
            'middleware' => function (Request $request, Closure $next): Response {
                $scopeCompanyId = $this->scopeCompanyId($request);

                if ($scopeCompanyId !== null && ! $this->allowsWithinOwnCompany($request, $scopeCompanyId)) {
                    throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
                }

                return $next($request);
            },
            'options' => ['except' => ['index', 'options']],
        ]];
    }

    /**
     * Pilihan untuk form lintas perusahaan, mis. perusahaan lawan transaksi antar perusahaan (#1944). Memuat
     * semua perusahaan, jadi hanya id, kode, dan nama; pencarian pun hanya pada kode dan nama.
     */
    public function options(IndexCompanyRequest $request): JsonResponse
    {
        $search = $request->input('search');

        $companies = Company::query()
            ->when(
                is_string($search) && $search !== '',
                fn (Builder $query) => $query->whereAny(['code', 'name'], 'like', '%' . addcslashes($search, '%_\\') . '%'),
            )
            ->when(
                $request->filled('is_active'),
                fn (Builder $query) => $query->where('is_active', $request->boolean('is_active')),
            )
            ->orderBy('code')
            ->orderBy('id')
            ->limit(100)
            ->get(['id', 'code', 'name']);

        return response()->json([
            'data' => $companies->map(fn (Company $company): array => $company->only(['id', 'code', 'name'])),
        ]);
    }

    /**
     * null = admin lintas perusahaan (tanpa batas); selain itu perusahaan aktif request.
     */
    private function scopeCompanyId(Request $request): ?int
    {
        return app(CompanyScopeResolver::class)->userCanViewAllCompanies($request->user())
            ? null
            : $this->activeCompanyId($request);
    }

    /**
     * Pengguna satu perusahaan boleh melihat dan mengubah perusahaannya sendiri, tanpa mengganti perusahaan
     * default atau induknya (nilai yang dikirim ulang tanpa perubahan diterima). Aksi lain ditolak.
     */
    private function allowsWithinOwnCompany(Request $request, int $ownCompanyId): bool
    {
        $company = $request->route('company');

        if (! $company instanceof Company || $company->id !== $ownCompanyId) {
            return false;
        }

        return match ($request->route()->getActionMethod()) {
            'show' => true,
            'update' => (clone $company)->fill($request->only(self::GROUP_STRUCTURE_FIELDS))->isClean(),
            default => false,
        };
    }

    private function guardDeletable(Company $company): void
    {
        if ($company->is_default) {
            throw ApiErrorException::translated(422, 'company.cannot_delete_default', 'company.cannot_delete_default');
        }

        if ($company->branches()->exists()) {
            throw ApiErrorException::translated(422, 'company.has_branches', 'company.cannot_delete_has_branches');
        }

        if ($company->subsidiaries()->exists()) {
            throw ApiErrorException::translated(422, 'company.has_subsidiaries', 'company.cannot_delete_has_subsidiaries');
        }

        // FK job_vacancies/job_applicants/job_offers.company_id bersifat RESTRICT: tolak 422 in-use, bukan 500.
        if (JobVacancy::query()->where('company_id', $company->id)->exists()
            || JobApplicant::query()->where('company_id', $company->id)->exists()
            || JobOffer::query()->where('company_id', $company->id)->exists()) {
            throw ApiErrorException::translated(422, 'recruitment.company_in_use', 'recruitment.company_in_use');
        }

        if (IntercompanyTransaction::referencesMaster('company', (int) $company->id)) {
            throw ApiErrorException::translated(422, 'intercompany.in_use', 'intercompany.in_use');
        }

        // FK bank_statement_imports.company_id bersifat RESTRICT: tolak 422 in-use, bukan 500.
        if (BankStatementImport::query()->where('company_id', $company->id)->exists()) {
            throw ApiErrorException::translated(
                422,
                'company.has_bank_statement_imports',
                'company.cannot_delete_has_bank_statement_imports',
            );
        }

        // FK bank_reconciliation_rules.company_id bersifat RESTRICT: tolak 422 in-use, bukan 500.
        if (BankReconciliationRule::query()->where('company_id', $company->id)->exists()) {
            throw ApiErrorException::translated(
                422,
                'company.has_bank_reconciliation_rules',
                'company.cannot_delete_has_bank_reconciliation_rules',
            );
        }

        // FK employments.company_id bersifat CASCADE: tanpa guard ini data kepegawaian ikut terhapus diam-diam.
        if ($company->employments()->exists()) {
            throw ApiErrorException::translated(422, 'company.has_employments', 'company.cannot_delete_has_employments');
        }

        // FK penjadwalan shift (T6D-PR5) bersifat RESTRICT: tolak 422 in-use, bukan 500.
        if (ShiftPattern::query()->where('company_id', $company->id)->exists()) {
            throw ApiErrorException::translated(422, 'company.has_shift_patterns', 'company.cannot_delete_has_shift_patterns');
        }

        if (ShiftRotation::query()->where('company_id', $company->id)->exists()) {
            throw ApiErrorException::translated(422, 'company.has_shift_rotations', 'company.cannot_delete_has_shift_rotations');
        }

        if (ShiftSwapRequest::query()->where('company_id', $company->id)->exists()) {
            throw ApiErrorException::translated(422, 'company.has_shift_swap_requests', 'company.cannot_delete_has_shift_swap_requests');
        }

        if (OvertimeRule::query()->where('company_id', $company->id)->exists()) {
            throw ApiErrorException::translated(422, 'company.has_overtime_rules', 'company.cannot_delete_has_overtime_rules');
        }

        // FK consolidation_runs/eliminations bersifat RESTRICT: tolak dengan 422 in-use, bukan 500.
        $usedInConsolidation = ConsolidationRun::query()->where('parent_company_id', $company->id)->exists()
            || ConsolidationElimination::query()
                ->where(fn (Builder $query) => $query->where('source_company_id', $company->id)->orWhere('target_company_id', $company->id))
                ->exists();

        if ($usedInConsolidation) {
            throw ApiErrorException::translated(422, 'company.has_consolidation', 'company.cannot_delete_has_consolidation');
        }

        // FK portal_accounts.company_id bersifat RESTRICT: tolak dengan 422 in-use, bukan 500.
        if (PortalAccount::query()->where('company_id', $company->id)->exists()) {
            throw ApiErrorException::translated(422, 'company.has_portal_accounts', 'company.cannot_delete_has_portal_accounts');
        }

        // FK wave/tugas picking memakai RESTRICT: tolak dengan 422 in-use, bukan 500.
        if (WarehousePickWave::query()->where('company_id', $company->id)->exists()
            || WarehousePickTask::query()->where('company_id', $company->id)->exists()
            || WarehousePickTaskAllocation::query()->where('company_id', $company->id)->exists()) {
            throw ApiErrorException::translated(422, 'wms.pick_wave_in_use', 'wms_api.pick_wave_in_use');
        }

        // FK pjap_configs/pjap_submissions.company_id bersifat RESTRICT: tolak 422 in-use, bukan 500.
        if (PjapConfig::query()->where('company_id', $company->id)->exists()) {
            throw ApiErrorException::translated(422, 'company.has_pjap_config', 'company.cannot_delete_has_pjap_config');
        }

        if (PjapSubmission::query()->where('company_id', $company->id)->exists()) {
            throw ApiErrorException::translated(422, 'company.has_pjap_submissions', 'company.cannot_delete_has_pjap_submissions');
        }

        // FK warehouse_zones/racks/bins.company_id bersifat RESTRICT: tolak 422 in-use, bukan 500.
        if (
            WarehouseZone::query()->where('company_id', $company->id)->exists()
            || WarehouseRack::query()->where('company_id', $company->id)->exists()
            || WarehouseBin::query()->where('company_id', $company->id)->exists()
        ) {
            throw ApiErrorException::translated(
                422,
                'company.has_warehouse_locations',
                'company.cannot_delete_has_warehouse_locations',
            );
        }

        // FK warehouse_putaway_rules.company_id bersifat RESTRICT: tolak 422 in-use, bukan 500.
        if (WarehousePutawayRule::query()->where('company_id', $company->id)->exists()) {
            throw ApiErrorException::translated(
                422,
                'company.has_putaway_rules',
                'wms_api.company_has_putaway_rules',
            );
        }

        // FK ap_disbursement_batches.company_id bersifat RESTRICT: tolak dengan 422 in-use, bukan 500.
        if (ApDisbursementBatch::query()->where('company_id', $company->id)->exists()) {
            throw ApiErrorException::translated(422, 'banking.company_in_use', 'banking.company_in_use');
        }

        // FK qc_inspection_plans/qc_inspections.company_id RESTRICT: 422 in-use, bukan 500.
        if (QcInspectionPlan::query()->where('company_id', $company->id)->exists()
            || QcInspection::query()->where('company_id', $company->id)->exists()) {
            throw ApiErrorException::translated(422, 'qc.company_in_use', 'qc_api.company_in_use');
        }

        // FK subcontract_orders/subcontract_component_issues.company_id bersifat RESTRICT: tolak 422 in-use.
        if (
            SubcontractOrder::query()->where('company_id', $company->id)->exists()
            || SubcontractComponentIssue::query()->where('company_id', $company->id)->exists()
        ) {
            throw ApiErrorException::translated(422, 'company.has_subcontract_orders', 'company.cannot_delete_has_subcontract_orders');
        }

        // FK work_centers/bom_routings.company_id bersifat RESTRICT: tolak dengan 422 in-use, bukan 500.
        if (WorkCenter::query()->where('company_id', $company->id)->exists()) {
            throw ApiErrorException::translated(422, 'company.has_work_centers', 'company.cannot_delete_has_work_centers');
        }

        if (BomRouting::query()->where('company_id', $company->id)->exists()) {
            throw ApiErrorException::translated(422, 'company.has_bom_routings', 'company.cannot_delete_has_bom_routings');
        }

        // FK asset_depreciation_runs.company_id bersifat RESTRICT: tolak dengan 422 in-use, bukan 500.
        if (AssetDepreciationRun::query()->where('company_id', $company->id)->exists()) {
            throw ApiErrorException::translated(422, 'company.has_depreciation_runs', 'asset_depreciation_runs.company_in_use');
        }

        // FK budgets.company_id bersifat RESTRICT: tolak dengan 422 in-use, bukan 500.
        if (Budget::query()->where('company_id', $company->id)->exists()) {
            throw ApiErrorException::translated(422, 'company.has_budgets', 'company.cannot_delete_has_budgets');
        }

        $this->bootstrap->removeUnusedTaxRules($company);

        // FK data master ini SET NULL: produk akan menjadi produk bersama, dan kode atau email yang sudah dipakai
        // perusahaan lain akan bentrok.
        foreach ([Product::class, Asset::class, Customer::class, Supplier::class, TaxGroup::class] as $master) {
            if ($master::query()->withoutGlobalScopes()->where('company_id', $company->id)->exists()) {
                throw ApiErrorException::translated(422, 'company.has_master_data', 'company.cannot_delete_has_master_data');
            }
        }
    }

    /**
     * Kunci seluruh baris perusahaan dalam urutan id (tabel kecil, urutan tetap mencegah deadlock)
     * lalu kembalikan instans $company yang terkunci.
     */
    private function lockCompanies(Company $company): Company
    {
        $locked = Company::query()->orderBy('id')->lockForUpdate()->get();

        return $locked->firstWhere('id', $company->id)
            ?? throw (new ModelNotFoundException)->setModel(Company::class, [$company->id]);
    }

    /**
     * Pasang logo dan gambar tanda tangan dari token unggahan. Wajib dipanggil di dalam transaksi: rollback
     * mengembalikan berkas yang sudah dipromosikan ke temp.
     *
     * @param  array<string, mixed>  $validated
     */
    private function applyImages(Company $company, array $validated): void
    {
        $logoUploadId = $validated['logo_upload_id'] ?? null;
        $signatureUploadId = $validated['pdf_signature_upload_id'] ?? null;

        if (is_string($logoUploadId) && $logoUploadId !== '') {
            $company->logo_path = $this->promoteImage($logoUploadId, AbstractCompanyRequest::LOGO_PURPOSE)
                ?? throw ApiErrorException::translated(422, 'company.logo_upload_failed', 'company.logo_upload_failed');
            $this->markSvgContentType($company->logo_path);
        }

        if (is_string($signatureUploadId) && $signatureUploadId !== '') {
            $company->pdf_signature_path = $this->promoteImage($signatureUploadId, AbstractCompanyRequest::SIGNATURE_PURPOSE)
                ?? throw ApiErrorException::translated(422, 'company.signature_upload_failed', 'company.signature_upload_failed');
        } elseif ((bool) ($validated['clear_pdf_signature'] ?? false)) {
            $company->pdf_signature_path = null;
        }
    }

    /**
     * Promosikan token gambar. Token yang sudah dipakai bersamaan (race) menghasilkan RuntimeException dari action;
     * hasilnya null agar pemanggil menjawab 422, bukan 500.
     */
    private function promoteImage(string $uploadId, string $purpose): ?string
    {
        try {
            return $this->promote->execute($uploadId, $purpose);
        } catch (RuntimeException $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * Chunk upload menyimpan berkas tanpa Content-Type; object storage (MinIO/S3) lalu melayani SVG
     * sebagai application/octet-stream. Metadata diperbaiki setelah promosi (mirror AdminSettingController).
     * Hanya untuk logo: tanda tangan ada di disk privat dan tidak pernah dilayani ke browser.
     */
    private function markSvgContentType(string $path): void
    {
        if (! str_ends_with(strtolower($path), '.svg')) {
            return;
        }

        $disk = BrandingStorage::disk();
        $disk->put($path, $disk->get($path), ['ContentType' => 'image/svg+xml']);
    }

    /**
     * Hanya satu perusahaan default pada satu waktu.
     */
    private function demoteOtherDefaults(Company $company): void
    {
        Company::query()
            ->where('is_default', true)
            ->whereKeyNot($company->id)
            ->update(['is_default' => false]);
    }

    private function loadRelations(Company $company): Company
    {
        return $company->load(['parentCompany:id,ulid,code,name', 'baseCurrency:id,code,name'])
            ->loadCount(['branches', 'subsidiaries']);
    }

    /**
     * @return array<string, string> path per kolom, karena logo dan tanda tangan ada di disk yang berbeda
     */
    private function storedImages(Company $company): array
    {
        return array_filter($company->only(['logo_path', 'pdf_signature_path']));
    }

    /**
     * @param  array<string, string>  $paths
     */
    private function deleteStoredImages(array $paths): void
    {
        foreach ($paths as $column => $path) {
            $diskName = $column === 'pdf_signature_path' ? ExportStorage::privateDiskName() : BrandingStorage::diskName();

            try {
                Storage::disk($diskName)->delete($path);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    private function applySearch(Builder $query, string $search): void
    {
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $query->where(fn (Builder $inner) => $inner
            ->where('code', 'like', $term)
            ->orWhere('name', 'like', $term)
            ->orWhere('legal_name', 'like', $term));
    }
}

<?php

namespace App\Http\Controllers;

use App\Actions\DocumentEmails\SendBusinessDocumentEmailAction;
use App\Actions\DocumentPdf\ExportBusinessDocumentPdfAction;
use App\Actions\SalesQuotations\ConvertSalesQuotationToOrderAction;
use App\Actions\SalesQuotations\StoreSalesQuotationAction;
use App\Actions\SalesQuotations\TransitionSalesQuotationStatusAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\DeletesOnlyDraftDocuments;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\RespondsWithDocumentPdf;
use App\Http\Controllers\Concerns\SendsDocumentEmail;
use App\Http\Requests\SalesQuotations\StoreSalesQuotationRequest;
use App\Http\Requests\SalesQuotations\UpdateSalesQuotationRequest;
use App\Http\Resources\SalesOrderResource;
use App\Http\Resources\SalesQuotationResource;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SalesQuotation;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * CRUD penawaran penjualan (T1B-PR4). URL publik memakai `ulid` (Rule 10).
 *
 * Otorisasi cabang (ResolvesBranchScope + EnforcesBranchRecordScope):
 * - Record di luar cabang -> 404 (tanpa membocorkan keberadaan record cabang lain).
 * - Payload yang memindahkan dokumen ke cabang lain -> 403.
 * - User tanpa scope (view_all_branches / tanpa cabang) mengelola semua cabang.
 */
class SalesQuotationController extends Controller
{
    use DeletesOnlyDraftDocuments;
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;
    use RespondsWithDocumentPdf;
    use SendsDocumentEmail;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchScope($request->integer('branch_id') ?: null);

        $companyId = $this->activeCompanyId($request);

        $quotations = SalesQuotation::query()
            ->tap(fn ($q) => CompanyQueryScope::apply($q, $companyId))
            ->with(['customer', 'branch', 'company', 'creator', 'department', 'items.product', 'items.unit', 'items.account', 'items.taxGroup'])
            ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
            ->when($request->filled('status'), fn ($q) => $q->where('status', (string) $request->input('status')))
            ->when($request->integer('customer_id'), fn ($q, $id) => $q->where('customer_id', $id))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%' . addcslashes((string) $request->input('search'), '%_\\') . '%';
                $q->where(fn ($sub) => $sub
                    ->where('quotation_number', 'like', $term)
                    ->orWhere('notes', 'like', $term));
            })
            ->orderByDesc('quotation_date')
            ->orderByDesc('id')
            ->paginate($perPage);

        return SalesQuotationResource::collection($quotations)->response();
    }

    public function store(StoreSalesQuotationRequest $request, StoreSalesQuotationAction $action): JsonResponse
    {
        $validated = $request->validated();
        $items = $validated['items'];
        unset($validated['items']);
        $this->stampActiveCompany($request, $validated);

        // Payload ke cabang lain untuk user ber-scope -> 403 (bukan diam-diam dipindah).
        $requestedBranchId = (int) $validated['branch_id'];
        $this->ensureTargetBranchAllowed($requestedBranchId, $this->resolveBranchScope(null));
        $validated['branch_id'] = $requestedBranchId;

        // Tidak ada null eksplisit pada kolom NOT NULL: kunci yang dikirim null dibuang.
        $attributes = array_filter($validated, static fn ($value) => $value !== null);
        $attributes['currency'] = 'IDR';

        $quotation = $action->execute($attributes, $items, $request->user()?->id);

        return $this->present($quotation->refresh(), 201);
    }

    public function show(SalesQuotation $sales_quotation): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_quotation->branch_id, $this->resolveBranchScope(null));

        return $this->present($sales_quotation);
    }

    public function update(
        UpdateSalesQuotationRequest $request,
        SalesQuotation $sales_quotation,
        StoreSalesQuotationAction $action,
    ): JsonResponse {
        $this->ensureRecordInAllowedBranch($sales_quotation->branch_id, $this->resolveBranchScope(null));

        if ($sales_quotation->status !== SalesQuotation::STATUS_DRAFT) {
            return response()->json([
                'message' => __('Only draft quotations can be edited.'),
            ], 422);
        }

        $validated = $request->validated();
        $items = $validated['items'] ?? null;
        unset($validated['items']);

        if (! empty($validated['company_id'])) {
            $this->abortUnlessCompanyInScope($request, (int) $validated['company_id']);
        }

        if (array_key_exists('branch_id', $validated)) {
            $this->ensureTargetBranchAllowed((int) $validated['branch_id'], $this->resolveBranchScope(null));
            $validated['branch_id'] = (int) $validated['branch_id'];
        }

        // Hanya kolom NOT NULL yang di-strip bila null; kolom nullable (valid_until, notes, dst.) boleh dikosongkan.
        $validated = array_filter(
            $validated,
            static fn ($value, $key) => $value !== null || ! in_array($key, ['quotation_number', 'company_id'], true),
            ARRAY_FILTER_USE_BOTH,
        );
        $validated['currency'] = 'IDR';

        DB::transaction(function () use ($sales_quotation, $validated, $items, $action): void {
            $sales_quotation->update($validated);

            if (is_array($items)) {
                $sales_quotation->items()->delete();
                $action->syncItemsOnly($sales_quotation, $items);
            }
        });

        return $this->present($sales_quotation->refresh());
    }

    public function destroy(SalesQuotation $sales_quotation): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_quotation->branch_id, $this->resolveBranchScope(null));

        return $this->destroyDraftDocument($sales_quotation);
    }

    public function pdf(Request $request, SalesQuotation $sales_quotation, ExportBusinessDocumentPdfAction $action): Response
    {
        $this->ensureRecordInAllowedBranch($sales_quotation->branch_id, $this->resolveBranchScope(null));

        return $this->documentPdfResponse($request, $action->execute($sales_quotation));
    }

    public function sendEmail(Request $request, SalesQuotation $sales_quotation, SendBusinessDocumentEmailAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_quotation->branch_id, $this->resolveBranchScope(null));

        return $this->documentEmailResponse($request, $sales_quotation, $action);
    }

    /**
     * Transisi status non-persetujuan. Target `approved` sengaja tidak diterima di sini:
     * persetujuan hanya lewat approve() yang dijaga `sales_quotation.approve`.
     */
    public function transition(Request $request, SalesQuotation $sales_quotation, TransitionSalesQuotationStatusAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_quotation->branch_id, $this->resolveBranchScope(null));

        $validator = Validator::make($request->all(), [
            'status' => ['required', 'string', 'in:sent,accepted,rejected,expired,cancelled'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $target = (string) $validator->validated()['status'];

        // Gerbang persetujuan (#1180): `sent` membuat penawaran dapat dikonversi ke SO, jadi draft -> sent
        // (melewati `approved`) hanya untuk pemegang `sales_quotation.approve`. Penawaran yang sudah
        // `approved` tetap bisa dikirim dengan izin edit.
        if (
            $sales_quotation->status === SalesQuotation::STATUS_DRAFT
            && $target === SalesQuotation::STATUS_SENT
            && ! ($request->user()?->employee?->hasPermission('sales_quotation.approve') ?? false)
        ) {
            throw ApiErrorException::translated(403, 'sales_quotation.approval_required', 'sales_quotation_api.approval_required');
        }

        $action->execute($sales_quotation, $target);

        return $this->present($sales_quotation->refresh());
    }

    /**
     * Persetujuan penawaran (draft -> approved). Izin `sales_quotation.approve` ada di rute.
     */
    public function approve(SalesQuotation $sales_quotation, TransitionSalesQuotationStatusAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_quotation->branch_id, $this->resolveBranchScope(null));

        $action->execute($sales_quotation, SalesQuotation::STATUS_APPROVED);

        return $this->present($sales_quotation->refresh());
    }

    /**
     * Konversi penawaran menjadi pesanan penjualan draft. Cakupan cabang diperiksa sebelum aksi berjalan.
     */
    public function convertToOrder(SalesQuotation $sales_quotation, ConvertSalesQuotationToOrderAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($sales_quotation->branch_id, $this->resolveBranchScope(null));

        $order = $action->execute($sales_quotation, request()->user()?->id);

        return (new SalesOrderResource($order->load(SalesOrderResource::RELATIONS)))
            ->response()
            ->setStatusCode(201);
    }

    protected function payloadReferences(): array
    {
        return [
            'customer_id' => Customer::class,
            'items.*.product_id' => Product::class,
            'items.*.tax_group_id' => TaxGroup::class,
            'items.*.tax_rule_id' => TaxRule::class,
        ];
    }

    private function present(SalesQuotation $quotation, int $status = 200): JsonResponse
    {
        $quotation->load(['customer', 'branch', 'company', 'department', 'creator', 'items.product', 'items.unit', 'items.account', 'items.taxGroup']);

        return (new SalesQuotationResource($quotation))->response()->setStatusCode($status);
    }
}

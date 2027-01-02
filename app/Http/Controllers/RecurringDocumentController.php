<?php

namespace App\Http\Controllers;

use App\Actions\RecurringDocuments\ChangeRecurringDocumentStatusAction;
use App\Actions\RecurringDocuments\CreateRecurringDocumentAction;
use App\Actions\RecurringDocuments\DeleteRecurringDocumentAction;
use App\Actions\RecurringDocuments\ExecuteRecurringDocumentAction;
use App\Actions\RecurringDocuments\IndexRecurringDocumentsAction;
use App\Actions\RecurringDocuments\UpdateRecurringDocumentAction;
use App\Http\Controllers\Concerns\AssertsBranchReferenceScope;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\LoadsResourceRelations;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\RecurringDocuments\IndexRecurringDocumentRequest;
use App\Http\Requests\RecurringDocuments\StoreRecurringDocumentRequest;
use App\Http\Requests\RecurringDocuments\UpdateRecurringDocumentRequest;
use App\Http\Resources\RecurringDocuments\RecurringDocumentResource;
use App\Http\Resources\RecurringDocuments\RecurringDocumentRunResource;
use App\Models\Customer;
use App\Models\Product;
use App\Models\RecurringDocument;
use App\Models\Supplier;
use App\Models\TaxRule;
use App\Models\Unit;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API Recurring Documents (#2353): Faktur Pelanggan (AR) dan Tagihan Pemasok (AP) berulang.
 *
 * Record perusahaan lain ditolak 403 `company.scope_forbidden` sebelum validasi; record
 * cabang lain 404. URL publik memakai ULID (Rule 10), tanpa fallback ID numerik.
 */
class RecurringDocumentController extends Controller
{
    use AssertsBranchReferenceScope;
    use EnforcesBranchRecordScope;
    use LoadsResourceRelations;
    use ResolvesBranchScope;
    use ResolvesCompanyScope {
        getMiddleware as protected companyScopeMiddleware;
    }

    public function index(
        IndexRecurringDocumentRequest $request,
        IndexRecurringDocumentsAction $action,
    ): JsonResponse {
        $documents = $action->execute(
            $request,
            $this->activeCompanyId($request),
            $this->resolveBranchFromRequest($request),
        );

        return RecurringDocumentResource::collection($documents)->response();
    }

    public function store(
        StoreRecurringDocumentRequest $request,
        CreateRecurringDocumentAction $action,
    ): JsonResponse {
        $validated = $request->validated();
        $this->stampActiveCompany($request, $validated);
        $this->enforceBranchOnStore($validated);

        $document = $action->execute(
            $validated,
            $this->activeCompanyId($request),
            $request->user()?->id,
        );

        return (new RecurringDocumentResource($this->loadDocument($document)))
            ->response()
            ->setStatusCode(201);
    }

    public function show(RecurringDocument $recurringDocument): JsonResponse
    {
        $this->abortUnlessBranchInScope($recurringDocument->branch_id);

        return (new RecurringDocumentResource($this->loadDocument($recurringDocument)))->response();
    }

    public function update(
        UpdateRecurringDocumentRequest $request,
        RecurringDocument $recurringDocument,
        UpdateRecurringDocumentAction $action,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($recurringDocument->branch_id);

        $validated = $request->validated();
        $this->stripBranchIfScoped($validated);

        $document = $action->execute($recurringDocument, $validated, $request->user()?->id);

        return (new RecurringDocumentResource($this->loadDocument($document)))->response();
    }

    public function destroy(
        RecurringDocument $recurringDocument,
        DeleteRecurringDocumentAction $action,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($recurringDocument->branch_id);
        $action->execute($recurringDocument);

        return response()->json(null, 204);
    }

    public function pause(
        Request $request,
        RecurringDocument $recurringDocument,
        ChangeRecurringDocumentStatusAction $action,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($recurringDocument->branch_id);

        $document = $action->pause($recurringDocument, $request->user()?->id);

        return (new RecurringDocumentResource($this->loadDocument($document)))->response();
    }

    public function resume(
        Request $request,
        RecurringDocument $recurringDocument,
        ChangeRecurringDocumentStatusAction $action,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($recurringDocument->branch_id);

        $document = $action->resume($recurringDocument, $request->user()?->id);

        return (new RecurringDocumentResource($this->loadDocument($document)))->response();
    }

    public function runNow(
        Request $request,
        RecurringDocument $recurringDocument,
        ExecuteRecurringDocumentAction $action,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($recurringDocument->branch_id);

        $run = $action->execute($recurringDocument, $request->user()?->id, oncePerDay: true);
        $run->load(['customerInvoice:id,ulid,invoice_number,status', 'supplierBill:id,ulid,bill_number,status', 'executor:id,name']);

        $status = ($run->wasRecentlyCreated || $run->wasChanged()) ? 201 : 200;

        return (new RecurringDocumentRunResource($run))
            ->response()
            ->setStatusCode($status);
    }

    public function runs(Request $request, RecurringDocument $recurringDocument): JsonResponse
    {
        $this->abortUnlessBranchInScope($recurringDocument->branch_id);

        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);
        $runs = $recurringDocument->runs()
            ->with(['customerInvoice:id,ulid,invoice_number,status', 'supplierBill:id,ulid,bill_number,status', 'executor:id,name'])
            ->orderByDesc('id')
            ->paginate($perPage);

        return RecurringDocumentRunResource::collection($runs)->response();
    }

    /**
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [
            ...$this->companyScopeMiddleware(),
            [
                'middleware' => function (Request $request, Closure $next): Response {
                    if (! $request->isMethodSafe()) {
                        $this->ensurePayloadInBranchScope($request);
                    }

                    return $next($request);
                },
                'options' => [],
            ],
        ];
    }

    protected function resourceRelations(): array
    {
        return [
            'customer',
            'supplier',
            'branch',
            'creator',
            'updater',
            'lines.product',
            'lines.account',
            'lines.unit',
            'lines.taxRule',
        ];
    }

    protected function payloadReferences(): array
    {
        return [
            'customer_id' => Customer::class,
            'supplier_id' => Supplier::class,
            'lines.*.product_id' => Product::class,
            'lines.*.unit_id' => Unit::class,
            'lines.*.tax_rule_id' => TaxRule::class,
        ];
    }

    private function loadDocument(RecurringDocument $document): RecurringDocument
    {
        /** @var RecurringDocument $loaded */
        $loaded = $this->loadResourceRelations($document);
        $loaded->loadCount('runs');

        return $loaded;
    }

    private function ensurePayloadInBranchScope(Request $request): void
    {
        $branchId = $this->resolveBranchScope(null);

        if ($branchId === null) {
            return;
        }

        $payload = $request->all();

        $this->assertReferenceInBranchScope($payload['customer_id'] ?? null, Customer::class, $branchId);
        $this->assertReferenceInBranchScope($payload['supplier_id'] ?? null, Supplier::class, $branchId);

        foreach ((array) ($payload['lines'] ?? []) as $line) {
            if (is_array($line)) {
                $this->assertReferenceInBranchScope($line['product_id'] ?? null, Product::class, $branchId);
            }
        }
    }
}

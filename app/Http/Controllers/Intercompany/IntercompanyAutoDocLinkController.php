<?php

namespace App\Http\Controllers\Intercompany;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Models\CustomerInvoice;
use App\Models\IntercompanyAutoDocLink;
use App\Models\IntercompanyAutoDocRule;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\SupplierBill;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Jejak audit tautan dokumen hasil mirror antar perusahaan (#2310). Daftar dibatasi ke
 * perusahaan yang dapat diakses pengguna (sumber ATAU tujuan); admin `view_all_companies`
 * melihat seluruh tautan.
 */
class IntercompanyAutoDocLinkController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $scopeCompanyId = $this->scopeCompanyId($request);
        $scopedBranchId = $this->resolveBranchScope(null);
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $sourceType = $this->stringFilter($request, 'source_type');
        $targetType = $this->stringFilter($request, 'target_type');
        $ruleUlid = $this->stringFilter($request, 'rule_ulid');

        $links = IntercompanyAutoDocLink::query()
            ->with([
                'rule:id,ulid',
                'sourceCompany:id,ulid,code,name',
                'targetCompany:id,ulid,code,name',
            ])
            ->when($scopeCompanyId !== null, fn (Builder $query) => $query->where(function (Builder $inner) use ($scopeCompanyId): void {
                $inner->where('source_company_id', $scopeCompanyId)->orWhere('target_company_id', $scopeCompanyId);
            }))
            ->when($scopedBranchId !== null, fn (Builder $query) => $query->whereHas('rule', fn (Builder $rule) => $rule->where(function (Builder $inner) use ($scopedBranchId): void {
                $inner->where('buyer_branch_id', $scopedBranchId)->orWhere('seller_branch_id', $scopedBranchId);
            })))
            ->when($sourceType !== null, fn (Builder $query) => $query->where('source_type', $sourceType))
            ->when($targetType !== null, fn (Builder $query) => $query->where('target_type', $targetType))
            ->when($ruleUlid !== null, function (Builder $query) use ($ruleUlid): void {
                $ruleId = IntercompanyAutoDocRule::query()->where('ulid', strtolower($ruleUlid))->value('id');
                $query->where('rule_id', $ruleId ?? 0);
            })
            ->orderByDesc('generated_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        /** @var Collection<int, IntercompanyAutoDocLink> $items */
        $items = $links->getCollection();
        $sourceMaps = $this->documentMaps($items, 'source_type', 'source_id');
        $targetMaps = $this->documentMaps($items, 'target_type', 'target_id');

        $links->through(fn (IntercompanyAutoDocLink $link): array => $this->presentLink($link, $sourceMaps, $targetMaps));

        return response()->json($links);
    }

    private function scopeCompanyId(Request $request): ?int
    {
        if (app(CompanyScopeResolver::class)->userCanViewAllCompanies($request->user())) {
            return null;
        }

        return $this->activeCompanyId($request);
    }

    private function stringFilter(Request $request, string $key): ?string
    {
        $value = $request->input($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param  Collection<int, IntercompanyAutoDocLink>  $links
     * @return array<string, array<int, array{ulid: string, number: string|null}>>
     */
    private function documentMaps(Collection $links, string $typeField, string $idField): array
    {
        $idsByType = [];

        foreach ($links as $link) {
            $type = (string) $link->getAttribute($typeField);
            $idsByType[$type][(int) $link->getAttribute($idField)] = true;
        }

        $maps = [];

        foreach ($idsByType as $type => $ids) {
            $maps[$type] = $this->loadDocumentMap($type, array_keys($ids));
        }

        return $maps;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array{ulid: string, number: string|null}>
     */
    private function loadDocumentMap(string $type, array $ids): array
    {
        return match ($type) {
            IntercompanyAutoDocLink::SOURCE_PURCHASE_ORDER => PurchaseOrder::query()
                ->whereIn('id', $ids)
                ->get(['id', 'ulid', 'po_number'])
                ->mapWithKeys(fn (PurchaseOrder $po): array => [(int) $po->id => ['ulid' => (string) $po->ulid, 'number' => $po->po_number]])
                ->all(),
            IntercompanyAutoDocLink::SOURCE_CUSTOMER_INVOICE => CustomerInvoice::query()
                ->whereIn('id', $ids)
                ->get(['id', 'ulid', 'invoice_number'])
                ->mapWithKeys(fn (CustomerInvoice $invoice): array => [(int) $invoice->id => ['ulid' => (string) $invoice->ulid, 'number' => $invoice->invoice_number]])
                ->all(),
            IntercompanyAutoDocLink::TARGET_SALES_ORDER => SalesOrder::query()
                ->whereIn('id', $ids)
                ->get(['id', 'ulid', 'order_number'])
                ->mapWithKeys(fn (SalesOrder $order): array => [(int) $order->id => ['ulid' => (string) $order->ulid, 'number' => $order->order_number]])
                ->all(),
            IntercompanyAutoDocLink::TARGET_SUPPLIER_BILL => SupplierBill::query()
                ->whereIn('id', $ids)
                ->get(['id', 'ulid', 'bill_number'])
                ->mapWithKeys(fn (SupplierBill $bill): array => [(int) $bill->id => ['ulid' => (string) $bill->ulid, 'number' => $bill->bill_number]])
                ->all(),
            default => [],
        };
    }

    /**
     * @param  array<string, array<int, array{ulid: string, number: string|null}>>  $sourceMaps
     * @param  array<string, array<int, array{ulid: string, number: string|null}>>  $targetMaps
     * @return array<string, mixed>
     */
    private function presentLink(IntercompanyAutoDocLink $link, array $sourceMaps, array $targetMaps): array
    {
        $source = $sourceMaps[$link->source_type][(int) $link->source_id] ?? null;
        $target = $targetMaps[$link->target_type][(int) $link->target_id] ?? null;

        return [
            'id' => $link->id,
            'ulid' => $link->ulid,
            'rule_id' => $link->rule_id,
            'rule_ulid' => $link->rule?->ulid,
            'source_type' => $link->source_type,
            'source_id' => $link->source_id,
            'source_ulid' => $source['ulid'] ?? null,
            'source_number' => $source['number'] ?? null,
            'source_company_id' => $link->source_company_id,
            'source_company' => $link->sourceCompany?->only(['id', 'ulid', 'code', 'name']),
            'target_type' => $link->target_type,
            'target_id' => $link->target_id,
            'target_ulid' => $target['ulid'] ?? null,
            'target_number' => $target['number'] ?? null,
            'target_company_id' => $link->target_company_id,
            'target_company' => $link->targetCompany?->only(['id', 'ulid', 'code', 'name']),
            'generated_by' => $link->generated_by,
            'generated_at' => $link->generated_at->toIso8601String(),
            'created_at' => $link->created_at?->toIso8601String(),
        ];
    }
}

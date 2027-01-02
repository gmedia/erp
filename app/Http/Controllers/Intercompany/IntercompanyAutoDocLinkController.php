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
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Jejak audit tautan dokumen hasil mirror antar perusahaan (#2310). Daftar dibatasi ke
 * perusahaan yang dapat diakses pengguna (sumber ATAU tujuan); admin `view_all_companies`
 * melihat seluruh tautan.
 */
class IntercompanyAutoDocLinkController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    /**
     * @var list<string>
     */
    private const LIST_RELATIONS = [
        'rule:id,ulid',
        'sourceCompany:id,ulid,code,name',
        'targetCompany:id,ulid,code,name',
    ];

    public function index(Request $request): JsonResponse
    {
        $scopeCompanyId = $this->scopeCompanyId($request);
        $scopedBranchId = $this->resolveBranchScope(null);
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);

        $baseQuery = $this->filteredQuery($request, $scopedBranchId);

        $links = $scopeCompanyId === null
            ? $this->paginateAllCompanies($baseQuery, $perPage)
            : $this->paginateCompanyScoped($baseQuery, $scopeCompanyId, $perPage);

        /** @var Collection<int, IntercompanyAutoDocLink> $items */
        $items = $links->getCollection();
        $sourceMaps = $this->documentMaps($items, 'source_type', 'source_id');
        $targetMaps = $this->documentMaps($items, 'target_type', 'target_id');

        $links->through(fn (IntercompanyAutoDocLink $link): array => $this->presentLink($link, $sourceMaps, $targetMaps));

        return response()->json($links);
    }

    /**
     * Filter non-perusahaan yang berlaku di kedua sisi UNION dan jalur admin.
     *
     * @return Builder<IntercompanyAutoDocLink>
     */
    private function filteredQuery(Request $request, ?int $scopedBranchId): Builder
    {
        $sourceType = $this->stringFilter($request, 'source_type');
        $targetType = $this->stringFilter($request, 'target_type');
        $ruleUlid = $this->stringFilter($request, 'rule_ulid');
        $ruleId = $ruleUlid !== null
            ? (int) (IntercompanyAutoDocRule::query()->where('ulid', strtolower($ruleUlid))->value('id') ?? 0)
            : null;

        return IntercompanyAutoDocLink::query()
            ->when($scopedBranchId !== null, fn (Builder $query) => $query->whereHas('rule', fn (Builder $rule) => $rule->where(function (Builder $inner) use ($scopedBranchId): void {
                $inner->where('buyer_branch_id', $scopedBranchId)->orWhere('seller_branch_id', $scopedBranchId);
            })))
            ->when($sourceType !== null, fn (Builder $query) => $query->where('source_type', $sourceType))
            ->when($targetType !== null, fn (Builder $query) => $query->where('target_type', $targetType))
            ->when($ruleId !== null, fn (Builder $query) => $query->where('rule_id', $ruleId));
    }

    /**
     * @param  Builder<IntercompanyAutoDocLink>  $baseQuery
     */
    private function paginateAllCompanies(Builder $baseQuery, int $perPage): LengthAwarePaginator
    {
        return $baseQuery
            ->with(self::LIST_RELATIONS)
            ->orderByDesc('generated_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * Filter `source_company_id = ? OR target_company_id = ?` membuat optimizer memindai
     * seluruh tabel untuk mengurutkan `generated_at`. Ambil top-N id per sisi lewat UNION
     * yang masing-masing memakai indeks komposit (`source_company_id` / `target_company_id`,
     * `generated_at`), lalu join balik ke tabel utama. `UNION` (bukan UNION ALL) membuang
     * duplikat id bila tautan cocok di kedua sisi.
     *
     * @param  Builder<IntercompanyAutoDocLink>  $baseQuery
     */
    private function paginateCompanyScoped(Builder $baseQuery, int $companyId, int $perPage): LengthAwarePaginator
    {
        $total = $this->companyScopedTotal($baseQuery, $companyId);
        $page = max(1, (int) Paginator::resolveCurrentPage());
        $branchLimit = min($total, $page * $perPage);

        $sourceIds = $this->companyBranchIds($baseQuery, 'source_company_id', $companyId, $branchLimit);
        $targetIds = $this->companyBranchIds($baseQuery, 'target_company_id', $companyId, $branchLimit);

        return IntercompanyAutoDocLink::query()
            ->with(self::LIST_RELATIONS)
            ->joinSub(
                $sourceIds->union($targetIds),
                'company_scoped_links',
                'company_scoped_links.id',
                '=',
                'intercompany_auto_doc_links.id',
            )
            ->select('intercompany_auto_doc_links.*')
            ->orderByDesc('intercompany_auto_doc_links.generated_at')
            ->orderByDesc('intercompany_auto_doc_links.id')
            ->paginate($perPage, ['intercompany_auto_doc_links.*'], 'page', $page, $total);
    }

    /**
     * @param  Builder<IntercompanyAutoDocLink>  $baseQuery
     */
    private function companyBranchIds(Builder $baseQuery, string $companyColumn, int $companyId, ?int $limit): QueryBuilder
    {
        $query = (clone $baseQuery)
            ->select('id')
            ->where($companyColumn, $companyId);

        if ($limit !== null) {
            $query->orderByDesc('generated_at')
                ->orderByDesc('id')
                ->limit($limit);
        }

        return $query->toBase();
    }

    /**
     * Total tautan unik perusahaan lewat UNION (bukan UNION ALL) agar tautan yang cocok
     * di kedua sisi hanya dihitung sekali.
     *
     * @param  Builder<IntercompanyAutoDocLink>  $baseQuery
     */
    private function companyScopedTotal(Builder $baseQuery, int $companyId): int
    {
        $sourceIds = $this->companyBranchIds($baseQuery, 'source_company_id', $companyId, null);
        $targetIds = $this->companyBranchIds($baseQuery, 'target_company_id', $companyId, null);

        return (int) DB::query()
            ->fromSub($sourceIds->union($targetIds), 'company_scoped_links')
            ->count();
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

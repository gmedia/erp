<?php

namespace App\Http\Controllers\Pos\V1;

use App\Http\Controllers\Controller;
use App\Models\PaymentGatewayConfig;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductPrice;
use App\Models\StockMovement;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Services\Tax\TaxRuleLookupService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Katalog produk, harga, stok gudang terminal, pajak, dan metode bayar aplikasi kasir native
 * (T6C-POS-PR5, #1252). Semua data dikunci ke perusahaan/cabang/gudang terminal (anti-IDOR); baca-saja.
 */
class PosCatalogController extends Controller
{
    private const DEFAULT_PER_PAGE = 50;

    private const MAX_PER_PAGE = 100;

    public function __construct(private readonly TaxRuleLookupService $taxRules) {}

    private static function money(string|int|float|null $value): string
    {
        $normalized = $value === null || $value === '' ? '0' : (string) $value;

        return bcadd($normalized, '0', 2);
    }

    public function products(Request $request): JsonResponse
    {
        $terminal = PosBootstrapController::terminal($request);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:' . self::MAX_PER_PAGE],
        ]);

        $page = Product::query()
            ->with(['unit:id,name,symbol', 'category:id,name'])
            ->where('company_id', $terminal->company_id)
            ->where('status', 'active')
            ->where(fn (Builder $query) => $query->whereNull('branch_id')->orWhere('branch_id', $terminal->branch_id))
            ->when(
                isset($filters['search']) && $filters['search'] !== '',
                fn (Builder $query) => $query->where(function (Builder $inner) use ($filters): void {
                    $term = '%' . addcslashes((string) $filters['search'], '\\%_') . '%';
                    $inner->where('name', 'like', $term)->orWhere('code', 'like', $term);
                }),
            )
            ->when(isset($filters['category_id']), fn (Builder $query) => $query->where('product_category_id', (int) $filters['category_id']))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE));

        $products = $page->getCollection();
        $productIds = $products->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $prices = $this->effectivePrices($productIds, $terminal);
        $stocks = $this->stockByProduct($productIds, $terminal);
        $tax = $this->effectiveVatRule($terminal);

        $data = $products->map(fn (Product $product): array => [
            'id' => $product->id,
            'code' => $product->code,
            'sku' => $product->code,
            'name' => $product->name,
            'type' => $product->type,
            'tracking_mode' => $product->tracking_mode,
            'unit' => ['id' => $product->unit->id, 'name' => $product->unit->name, 'symbol' => $product->unit->symbol],
            'category' => ['id' => $product->category->id, 'name' => $product->category->name],
            'unit_price' => $prices[$product->id]['unit_price'] ?? self::money((string) $product->selling_price),
            'is_tax_inclusive' => $prices[$product->id]['is_tax_inclusive'] ?? false,
            'currency' => 'IDR',
            'available_quantity' => $stocks[$product->id] ?? '0.00',
            'tax' => $tax,
        ])->values();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function categories(Request $request): JsonResponse
    {
        $terminal = PosBootstrapController::terminal($request);

        $categories = ProductCategory::query()
            ->whereIn('id', Product::query()
                ->where('company_id', $terminal->company_id)
                ->where('status', 'active')
                ->where(fn (Builder $query) => $query->whereNull('branch_id')->orWhere('branch_id', $terminal->branch_id))
                ->select('product_category_id'))
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn (ProductCategory $category): array => ['id' => $category->id, 'name' => $category->name])
            ->values();

        return response()->json(['data' => $categories]);
    }

    public function chargesAndTaxes(Request $request): JsonResponse
    {
        $terminal = PosBootstrapController::terminal($request);

        return response()->json(['data' => [
            'taxes' => $this->vatTaxList($terminal),
            'rounding_step' => (int) $terminal->rounding_step,
        ]]);
    }

    public function applicableCharges(Request $request): JsonResponse
    {
        $terminal = PosBootstrapController::terminal($request);

        return response()->json(['data' => [
            'charges' => [],
            'taxes' => $this->vatTaxList($terminal),
            'rounding_step' => (int) $terminal->rounding_step,
        ]]);
    }

    public function paymentMethods(Request $request): JsonResponse
    {
        $terminal = PosBootstrapController::terminal($request);
        $proof = (bool) $terminal->require_payment_proof;

        $gatewayActive = $terminal->payment_gateway_config_id !== null
            && PaymentGatewayConfig::query()
                ->whereKey($terminal->payment_gateway_config_id)
                ->where('company_id', $terminal->company_id)
                ->where('is_active', true)
                ->exists();

        $methods = [
            ['code' => 'cash', 'enabled' => true, 'require_payment_proof' => false],
            ['code' => 'qris_dynamic', 'enabled' => $gatewayActive, 'require_payment_proof' => false],
            ['code' => 'qris_static', 'enabled' => true, 'require_payment_proof' => $proof],
            ['code' => 'card_edc', 'enabled' => true, 'require_payment_proof' => $proof],
            ['code' => 'bank_transfer', 'enabled' => true, 'require_payment_proof' => $proof],
        ];

        return response()->json(['data' => array_values(array_filter($methods, fn (array $method): bool => $method['enabled']))]);
    }

    /**
     * Harga jual efektif per produk (ProductPrice aktif IDR, cabang terminal atau umum, kuantitas 1).
     *
     * @param  list<int>  $productIds
     * @return array<int, array{unit_price: string, is_tax_inclusive: bool}>
     */
    private function effectivePrices(array $productIds, PosTerminal $terminal): array
    {
        if ($productIds === []) {
            return [];
        }

        $today = Carbon::today()->toDateString();

        return ProductPrice::query()
            ->whereIn('product_id', $productIds)
            ->where('is_active', true)
            ->where('currency', 'IDR')
            ->where('effective_from', '<=', $today)
            ->where(fn (Builder $query) => $query->whereNull('effective_until')->orWhere('effective_until', '>=', $today))
            ->where('min_qty', '<=', 1)
            ->where(fn (Builder $query) => $query->whereNull('company_id')->orWhere('company_id', $terminal->company_id))
            ->where(fn (Builder $query) => $query->whereNull('branch_id')->orWhere('branch_id', $terminal->branch_id))
            ->whereNull('customer_category_id')
            ->orderByRaw('branch_id IS NULL')
            ->orderByDesc('min_qty')
            ->orderByDesc('priority')
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->get()
            ->unique('product_id')
            ->mapWithKeys(fn (ProductPrice $price): array => [
                (int) $price->product_id => [
                    'unit_price' => self::money((string) $price->price),
                    'is_tax_inclusive' => (bool) $price->is_tax_inclusive,
                ],
            ])
            ->all();
    }

    /**
     * Stok tersedia per produk hanya pada gudang terminal (satu query agregat).
     *
     * @param  list<int>  $productIds
     * @return array<int, string>
     */
    private function stockByProduct(array $productIds, PosTerminal $terminal): array
    {
        if ($productIds === []) {
            return [];
        }

        /** @var Collection<int, StockMovement> $rows */
        $rows = StockMovement::query()
            ->where('warehouse_id', $terminal->warehouse_id)
            ->whereIn('product_id', $productIds)
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity_in) AS total_in, SUM(quantity_out) AS total_out')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $totalIn = $row->getAttribute('total_in');
            $totalOut = $row->getAttribute('total_out');

            $result[(int) $row->getAttribute('product_id')] = self::money(bcsub(
                $totalIn === null || $totalIn === '' ? '0' : (string) $totalIn,
                $totalOut === null || $totalOut === '' ? '0' : (string) $totalOut,
                2,
            ));
        }

        return $result;
    }

    /**
     * Aturan PPN keluaran efektif hari ini untuk grup pajak PPN aktif milik perusahaan terminal.
     *
     * @return array{tax_rule_id: int, code: string, name: string, rate: string, dpp_multiplier: string, is_inclusive: bool}|null
     */
    private function effectiveVatRule(PosTerminal $terminal): ?array
    {
        $today = Carbon::today();
        $groupIds = TaxGroup::query()
            ->where('is_active', true)
            ->where('tax_category', 'vat')
            ->where(fn (Builder $query) => $query->whereNull('company_id')->orWhere('company_id', $terminal->company_id))
            ->orderByRaw('company_id IS NULL')
            ->orderBy('id')
            ->pluck('id');

        foreach ($groupIds as $groupId) {
            /** @var TaxRule|null $rule */
            $rule = $this->taxRules->activeRulesFor((int) $groupId, $today, 'ppn_output')
                ->first(fn (TaxRule $candidate): bool => ! $candidate->is_withholding
                    && ($candidate->company_id === null || (int) $candidate->company_id === (int) $terminal->company_id));

            if ($rule !== null) {
                return [
                    'tax_rule_id' => $rule->id,
                    'code' => $rule->code,
                    'name' => $rule->name,
                    'rate' => (string) $rule->rate_percent,
                    'dpp_multiplier' => (string) $rule->dpp_multiplier,
                    'is_inclusive' => (bool) $rule->is_inclusive,
                ];
            }
        }

        return null;
    }

    /**
     * @return list<array{tax_rule_id: int, code: string, name: string, rate: string, dpp_multiplier: string, is_inclusive: bool}>
     */
    private function vatTaxList(PosTerminal $terminal): array
    {
        $rule = $this->effectiveVatRule($terminal);

        return $rule === null ? [] : [$rule];
    }
}

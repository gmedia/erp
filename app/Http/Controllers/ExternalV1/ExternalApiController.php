<?php

namespace App\Http\Controllers\ExternalV1;

use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\CustomerInvoice;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\StockMovement;
use App\Support\ApiKeys\FieldAllowlistFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Endpoint baca API eksternal v1 (T4E-PR1, #1088).
 *
 * - Selalu terlingkup ke `api_key.company_id` (dan `branch_id` bila key terikat cabang). Record
 *   perusahaan/cabang lain -> 404 seragam (tidak membocorkan eksistensi).
 * - Keluaran hanya lewat {@see FieldAllowlistFilter}: tidak ada `toArray()` model, tidak ada PII.
 * - Produk tanpa cabang (katalog bersama) tetap terlihat oleh key ber-cabang; transaksi tidak.
 * - Nilai uang tetap string desimal dari kolom (tanpa cast float).
 */
class ExternalApiController extends Controller
{
    private const MAX_PER_PAGE = 100;

    public function products(Request $request): JsonResponse
    {
        $apiKey = $this->apiKey($request);

        $paginator = $this->productQuery($apiKey)
            ->when($this->search($request), fn (Builder $q, string $term) => $q->where(
                fn (Builder $w) => $w->where('code', 'like', "%{$term}%")->orWhere('name', 'like', "%{$term}%"),
            ))
            ->orderBy('code')
            ->paginate($this->perPage($request));

        return $this->respond($paginator, fn (Product $p): array => $this->productRow($apiKey, $p));
    }

    public function product(Request $request, string $code): JsonResponse
    {
        $apiKey = $this->apiKey($request);
        $product = $this->productQuery($apiKey)->where('code', $code)->first();

        if ($product === null) {
            throw new NotFoundHttpException;
        }

        return response()->json(['data' => $this->productRow($apiKey, $product)]);
    }

    public function salesOrders(Request $request): JsonResponse
    {
        $apiKey = $this->apiKey($request);

        $paginator = $this->salesOrderQuery($apiKey)
            ->when($this->statusFilter($request), fn (Builder $q, string $status) => $q->where('status', $status))
            ->orderByDesc('order_date')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return $this->respond($paginator, fn (SalesOrder $o): array => $this->salesOrderRow($apiKey, $o));
    }

    public function salesOrder(Request $request, string $ulid): JsonResponse
    {
        $apiKey = $this->apiKey($request);
        $order = $this->salesOrderQuery($apiKey)->where('ulid', strtolower($ulid))->first();

        if ($order === null) {
            throw new NotFoundHttpException;
        }

        return response()->json(['data' => $this->salesOrderRow($apiKey, $order)]);
    }

    public function customerInvoices(Request $request): JsonResponse
    {
        $apiKey = $this->apiKey($request);

        $paginator = $this->invoiceQuery($apiKey)
            ->when($this->statusFilter($request), fn (Builder $q, string $status) => $q->where('status', $status))
            ->orderByDesc('invoice_date')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return $this->respond($paginator, fn (CustomerInvoice $i): array => $this->invoiceRow($apiKey, $i));
    }

    public function customerInvoice(Request $request, string $invoiceNumber): JsonResponse
    {
        $apiKey = $this->apiKey($request);
        $invoice = $this->invoiceQuery($apiKey)->where('invoice_number', $invoiceNumber)->first();

        if ($invoice === null) {
            throw new NotFoundHttpException;
        }

        return response()->json(['data' => $this->invoiceRow($apiKey, $invoice)]);
    }

    /**
     * Saldo terakhir (`balance_after` movement terbaru) per (gudang, produk).
     */
    public function stockOnHand(Request $request): JsonResponse
    {
        $apiKey = $this->apiKey($request);

        $query = StockMovement::query()
            ->join('products', 'products.id', '=', 'stock_movements.product_id')
            ->join('warehouses', 'warehouses.id', '=', 'stock_movements.warehouse_id')
            ->where('stock_movements.company_id', $apiKey->company_id)
            ->when($apiKey->branch_id !== null, fn (Builder $q) => $q->where('warehouses.branch_id', $apiKey->branch_id))
            ->whereNotExists(function ($newer): void {
                $newer->select(DB::raw(1))
                    ->from('stock_movements as newer')
                    ->whereColumn('newer.product_id', 'stock_movements.product_id')
                    ->whereColumn('newer.warehouse_id', 'stock_movements.warehouse_id')
                    ->where(function ($later): void {
                        $later->whereColumn('newer.moved_at', '>', 'stock_movements.moved_at')
                            ->orWhere(function ($tie): void {
                                $tie->whereColumn('newer.moved_at', 'stock_movements.moved_at')
                                    ->whereColumn('newer.id', '>', 'stock_movements.id');
                            });
                    });
            })
            ->when(is_string($request->query('product_code')) && $request->query('product_code') !== '',
                fn (Builder $q) => $q->where('products.code', (string) $request->query('product_code')))
            ->when(is_string($request->query('warehouse_code')) && $request->query('warehouse_code') !== '',
                fn (Builder $q) => $q->where('warehouses.code', (string) $request->query('warehouse_code')))
            ->select([
                'products.code as product_code',
                'products.name as product_name',
                'warehouses.code as warehouse_code',
                'warehouses.name as warehouse_name',
                'stock_movements.balance_after',
                'stock_movements.average_cost_after',
                'stock_movements.moved_at',
            ])
            ->orderBy('products.code')
            ->orderBy('warehouses.code');

        $paginator = $query->paginate($this->perPage($request));

        return $this->respond($paginator, fn (StockMovement $m): array => FieldAllowlistFilter::filter(
            $apiKey,
            FieldAllowlistFilter::STOCK,
            [
                'product_code' => $m->getAttribute('product_code'),
                'product_name' => $m->getAttribute('product_name'),
                'warehouse_code' => $m->getAttribute('warehouse_code'),
                'warehouse_name' => $m->getAttribute('warehouse_name'),
                'balance_after' => $m->balance_after,
                'average_cost_after' => $m->average_cost_after,
                'last_movement_at' => $this->iso($m->moved_at),
            ],
        ));
    }

    /**
     * @return Builder<Product>
     */
    private function productQuery(ApiKey $apiKey): Builder
    {
        return Product::query()
            ->with(['category:id,name', 'unit:id,name'])
            ->where('company_id', $apiKey->company_id)
            ->when($apiKey->branch_id !== null, fn (Builder $q) => $q->where(
                fn (Builder $w) => $w->where('branch_id', $apiKey->branch_id)->orWhereNull('branch_id'),
            ));
    }

    /**
     * @return Builder<SalesOrder>
     */
    private function salesOrderQuery(ApiKey $apiKey): Builder
    {
        return SalesOrder::query()
            ->with('branch:id,name')
            ->where('company_id', $apiKey->company_id)
            ->when($apiKey->branch_id !== null, fn (Builder $q) => $q->where('branch_id', $apiKey->branch_id));
    }

    /**
     * @return Builder<CustomerInvoice>
     */
    private function invoiceQuery(ApiKey $apiKey): Builder
    {
        return CustomerInvoice::query()
            ->where('company_id', $apiKey->company_id)
            ->whereNotNull('invoice_number')
            ->when($apiKey->branch_id !== null, fn (Builder $q) => $q->where('branch_id', $apiKey->branch_id));
    }

    /**
     * @return array<string, mixed>
     */
    private function productRow(ApiKey $apiKey, Product $product): array
    {
        return FieldAllowlistFilter::filter($apiKey, FieldAllowlistFilter::PRODUCTS, [
            'code' => $product->code,
            'name' => $product->name,
            'type' => $product->type,
            'category_name' => data_get($product, 'category.name'),
            'unit_name' => data_get($product, 'unit.name'),
            'selling_price' => $product->selling_price,
            'cost' => $product->cost,
            'is_active' => $product->status === 'active',
            'updated_at' => $this->iso($product->updated_at),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function salesOrderRow(ApiKey $apiKey, SalesOrder $order): array
    {
        return FieldAllowlistFilter::filter($apiKey, FieldAllowlistFilter::SALES_ORDERS, [
            'ulid' => $order->ulid,
            'order_number' => $order->order_number,
            'order_date' => $this->date($order->order_date),
            'delivery_date' => $this->date($order->expected_delivery_date),
            'status' => $order->status,
            'currency_code' => $order->currency,
            'subtotal' => $order->subtotal,
            'tax_amount' => $order->tax_amount,
            'total_amount' => $order->grand_total,
            'branch_name' => data_get($order, 'branch.name'),
            'updated_at' => $this->iso($order->updated_at),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceRow(ApiKey $apiKey, CustomerInvoice $invoice): array
    {
        return FieldAllowlistFilter::filter($apiKey, FieldAllowlistFilter::CUSTOMER_INVOICES, [
            'invoice_number' => $invoice->invoice_number,
            'invoice_date' => $this->date($invoice->invoice_date),
            'due_date' => $this->date($invoice->due_date),
            'status' => $invoice->status,
            'currency_code' => $invoice->currency,
            'subtotal' => $invoice->subtotal,
            'tax_amount' => $invoice->tax_amount,
            'total_amount' => $invoice->grand_total,
            'paid_amount' => $invoice->amount_received,
            'outstanding_amount' => $invoice->amount_due,
            'updated_at' => $this->iso($invoice->updated_at),
        ]);
    }

    /**
     * @template TModel
     *
     * @param  LengthAwarePaginator<int, TModel>  $paginator
     * @param  callable(TModel): array<string, mixed>  $mapper
     */
    private function respond(LengthAwarePaginator $paginator, callable $mapper): JsonResponse
    {
        return response()->json([
            'data' => $paginator->getCollection()->map($mapper)->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    private function apiKey(Request $request): ApiKey
    {
        $apiKey = $request->attributes->get('api_key');

        return $apiKey instanceof ApiKey ? $apiKey : throw new NotFoundHttpException;
    }

    private function perPage(Request $request): int
    {
        $raw = $request->query('per_page');
        $value = is_scalar($raw) && ctype_digit((string) $raw) ? (int) $raw : 15;

        return max(1, min(self::MAX_PER_PAGE, $value));
    }

    private function search(Request $request): ?string
    {
        $term = $request->query('search');

        return is_string($term) && trim($term) !== '' ? trim($term) : null;
    }

    private function statusFilter(Request $request): ?string
    {
        $status = $request->query('status');

        return is_string($status) && $status !== '' ? $status : null;
    }

    private function date(?Carbon $value): ?string
    {
        return $value?->toDateString();
    }

    private function iso(?Carbon $value): ?string
    {
        return $value?->toIso8601String();
    }
}

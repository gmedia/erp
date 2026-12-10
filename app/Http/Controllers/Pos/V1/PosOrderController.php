<?php

namespace App\Http\Controllers\Pos\V1;

use App\Actions\Pos\CreatePosOrderAction;
use App\Actions\Pos\UpdatePosOrderAction;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\V1\Concerns\ResolvesPosResources;
use App\Http\Requests\Pos\V1\StorePosOrderRequest;
use App\Http\Requests\Pos\V1\UpdatePosOrderRequest;
use App\Http\Resources\Pos\V1\PosOrderResource;
use App\Http\Resources\Pos\V1\PosPaymentResource;
use App\Models\PosOrder;
use App\Models\Setting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Pesanan POS native (T6C-POS-PR7, #1256): checkout online, open bill, riwayat, detail, struk, dan
 * status pelunasan. Konteks perusahaan/cabang selalu dari terminal pada token (anti-IDOR); URL publik
 * memakai `ulid` dan ULID lintas tenant menjadi 404 uniform.
 */
class PosOrderController extends Controller
{
    use ResolvesPosResources;

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = $this->scopedOrders($request);

        $status = $request->query('status');

        if (is_string($status) && $status !== '') {
            $query->where('status', $status);
        }

        $this->applyCommonFilters($request, $query);

        return PosOrderResource::collection(
            $query->with(['items.product', 'payments.paymentIntent'])
                ->orderByDesc('transacted_at')
                ->orderByDesc('id')
                ->paginate($this->perPage($request)),
        );
    }

    public function openBills(Request $request): AnonymousResourceCollection
    {
        $query = $this->scopedOrders($request)->where('status', PosOrder::STATUS_OPEN_BILL);

        $terminalId = $request->query('pos_terminal_id');

        if (is_numeric($terminalId) && (int) $terminalId > 0) {
            $query->where('pos_terminal_id', (int) $terminalId);
        }

        $this->applyCommonFilters($request, $query);

        return PosOrderResource::collection(
            $query->with(['items.product', 'payments.paymentIntent'])
                ->orderByDesc('transacted_at')
                ->orderByDesc('id')
                ->paginate($this->perPage($request)),
        );
    }

    public function store(StorePosOrderRequest $request, CreatePosOrderAction $action): JsonResponse
    {
        $order = $action->execute($this->posTerminal($request), $request->validated(), $request->user());

        return (new PosOrderResource($order))
            ->response()
            ->setStatusCode($order->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Request $request, string $posOrder): PosOrderResource
    {
        $order = $this->posOrder($request, $posOrder);

        return new PosOrderResource($order->load([
            'items.product',
            'payments.paymentIntent',
            'paymentIntents',
            'posShift',
            'customer',
        ]));
    }

    public function update(UpdatePosOrderRequest $request, string $posOrder, UpdatePosOrderAction $action): PosOrderResource
    {
        $order = $this->posOrder($request, $posOrder);

        return new PosOrderResource(
            $action->execute($this->posTerminal($request), $order, $request->validated()),
        );
    }

    public function receipt(Request $request, string $posOrder): JsonResponse
    {
        $order = $this->posOrder($request, $posOrder)->loadMissing([
            'items.product',
            'payments',
            'company',
            'branch',
            'posTerminal',
        ]);

        $company = $order->company;
        $branch = $order->branch;
        $terminal = $order->posTerminal;
        $companyName = (string) ($company->name ?? Setting::get('company_name', config('app.name')));

        return response()->json([
            'company' => [
                'name' => $companyName,
                'address' => Setting::get('company_address'),
            ],
            'branch' => [
                'name' => $branch->name,
                'address' => $branch->tax_address,
            ],
            'terminal' => [
                'code' => $terminal->code,
                'name' => $terminal->name,
                'header' => $terminal->receipt_header,
                'footer' => $terminal->receipt_footer,
            ],
            'order' => new PosOrderResource($order),
            'escpos' => [
                'width' => 42,
                'lines' => $this->receiptLines($order, $companyName),
            ],
        ]);
    }

    public function paymentStatus(Request $request, string $posOrder): JsonResponse
    {
        $order = $this->posOrder($request, $posOrder)->load([
            'payments.paymentIntent',
            'paymentIntents',
        ]);

        $remaining = bcsub((string) $order->grand_total, (string) $order->paid_total, 2);

        return response()->json([
            'order_ulid' => $order->ulid,
            'order_number' => $order->order_number,
            'status' => $order->status,
            'currency' => $order->currency,
            'grand_total' => (string) $order->grand_total,
            'paid_total' => (string) $order->paid_total,
            'remaining' => bccomp($remaining, '0.00', 2) > 0 ? $remaining : '0.00',
            'payments' => PosPaymentResource::collection($order->payments),
            'payment_intents' => $order->paymentIntents->map(fn ($intent): array => [
                'ulid' => $intent->ulid,
                'status' => $intent->status,
                'requested_amount' => (string) $intent->requested_amount,
                'provider_intent_id' => $intent->provider_intent_id,
                'presentation_payload' => $intent->presentation_payload,
                'expires_at' => $intent->expires_at->toIso8601String(),
            ])->values()->all(),
        ]);
    }

    private function scopedOrders(Request $request): Builder
    {
        $terminal = $this->posTerminal($request);

        return PosOrder::query()
            ->where('company_id', $terminal->company_id)
            ->where('branch_id', $terminal->branch_id);
    }

    private function applyCommonFilters(Request $request, Builder $query): void
    {
        $search = $request->query('search');

        if (is_string($search) && trim($search) !== '') {
            $query->where('order_number', 'like', '%' . trim($search) . '%');
        }

        foreach (['date_from' => '>=', 'date_to' => '<='] as $key => $operator) {
            $value = $request->query($key);

            if (is_string($value) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) === 1) {
                $query->whereDate('transacted_at', $operator, $value);
            }
        }
    }

    private function perPage(Request $request): int
    {
        $value = $request->query('per_page');

        return is_numeric($value) ? max(1, min(100, (int) $value)) : 15;
    }

    /**
     * Baris struk ESC/POS dinamis dari data perusahaan/cabang/terminal di DB — tanpa merek hardcoded.
     *
     * @return list<string>
     */
    private function receiptLines(PosOrder $order, string $companyName): array
    {
        $terminal = $order->posTerminal;
        $lines = [mb_strtoupper($companyName)];

        $lines[] = $order->branch->name;

        if ($terminal->receipt_header !== null && $terminal->receipt_header !== '') {
            $lines[] = $terminal->receipt_header;
        }

        $lines[] = str_repeat('-', 42);
        $lines[] = $order->order_number;
        $lines[] = $order->transacted_at->format('Y-m-d H:i');
        $lines[] = str_repeat('-', 42);

        foreach ($order->items as $item) {
            $name = $item->product->name;
            $lines[] = sprintf(
                '%-18s %5s x %12s %12s',
                mb_substr($name, 0, 18),
                (string) $item->quantity,
                $this->formatMoney((string) $item->unit_price),
                $this->formatMoney((string) $item->line_total),
            );
        }

        $lines[] = str_repeat('-', 42);
        $lines[] = sprintf('%34s %7s', 'Subtotal', $this->formatMoney((string) $order->subtotal));

        if (bccomp((string) $order->discount_amount, '0.00', 2) > 0) {
            $lines[] = sprintf('%34s %7s', 'Discount', $this->formatMoney((string) $order->discount_amount));
        }

        if (bccomp((string) $order->tax_amount, '0.00', 2) > 0) {
            $lines[] = sprintf('%34s %7s', 'PPN', $this->formatMoney((string) $order->tax_amount));
        }

        if (bccomp((string) $order->rounding_amount, '0.00', 2) !== 0) {
            $lines[] = sprintf('%34s %7s', 'Rounding', $this->formatMoney((string) $order->rounding_amount));
        }

        $lines[] = sprintf('%34s %7s', 'Total', $this->formatMoney((string) $order->grand_total));
        $lines[] = sprintf('%34s %7s', 'Paid', $this->formatMoney((string) $order->paid_total));

        if (bccomp((string) $order->change_amount, '0.00', 2) > 0) {
            $lines[] = sprintf('%34s %7s', 'Change', $this->formatMoney((string) $order->change_amount));
        }

        if ($terminal->receipt_footer !== null && $terminal->receipt_footer !== '') {
            $lines[] = str_repeat('-', 42);
            $lines[] = $terminal->receipt_footer;
        }

        return $lines;
    }

    /**
     * Format rupiah tampilan tanpa cast float (pemisah ribuan titik, desimal koma).
     */
    private function formatMoney(string $value): string
    {
        $negative = str_starts_with($value, '-');
        $value = ltrim($value, '-');
        [$integer, $decimal] = array_pad(explode('.', $value, 2), 2, '00');
        $grouped = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $integer === '' ? '0' : $integer);

        return ($negative ? '-' : '') . $grouped . ',' . str_pad(substr($decimal, 0, 2), 2, '0');
    }
}

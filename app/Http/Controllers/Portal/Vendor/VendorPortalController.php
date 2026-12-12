<?php

namespace App\Http\Controllers\Portal\Vendor;

use App\Actions\Portal\Vendor\AcknowledgePurchaseOrderAction;
use App\Actions\Portal\Vendor\SubmitVendorBillAction;
use App\Actions\Portal\Vendor\VendorPortalQueryAction;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\Concerns\InteractsWithPortalAccount;
use App\Http\Requests\Portal\Vendor\SubmitVendorBillRequest;
use App\Http\Resources\Portal\Vendor\VendorPortalBillResource;
use App\Http\Resources\Portal\Vendor\VendorPortalPaymentResource;
use App\Http\Resources\Portal\Vendor\VendorPortalPurchaseOrderResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * API self-service vendor (T5B-PR4, #1295).
 *
 * Seluruh endpoint dilindungi `EnsureExternalPortalContext:supplier`; kueri selalu dikunci ke
 * `(company_id, supplier_id)` akun portal. Parameter rute memakai ULID, bukan id numerik.
 */
class VendorPortalController extends Controller
{
    use InteractsWithPortalAccount;

    public function summary(Request $request, VendorPortalQueryAction $action): JsonResponse
    {
        return response()->json(['data' => $action->summary($this->portalAccount($request))]);
    }

    public function purchaseOrders(Request $request, VendorPortalQueryAction $action): JsonResponse
    {
        return VendorPortalPurchaseOrderResource::collection(
            $action->purchaseOrders($this->portalAccount($request), $request),
        )->response();
    }

    public function purchaseOrder(
        Request $request,
        string $purchaseOrderUlid,
        VendorPortalQueryAction $action,
    ): JsonResponse {
        return (new VendorPortalPurchaseOrderResource(
            $action->purchaseOrder($this->portalAccount($request), $purchaseOrderUlid),
        ))->response();
    }

    public function acknowledgePurchaseOrder(
        Request $request,
        string $purchaseOrderUlid,
        AcknowledgePurchaseOrderAction $action,
    ): JsonResponse {
        return (new VendorPortalPurchaseOrderResource(
            $action->execute($this->portalAccount($request), $purchaseOrderUlid),
        ))->response();
    }

    public function bills(Request $request, VendorPortalQueryAction $action): JsonResponse
    {
        return VendorPortalBillResource::collection(
            $action->bills($this->portalAccount($request), $request),
        )->response();
    }

    public function bill(Request $request, string $billUlid, VendorPortalQueryAction $action): JsonResponse
    {
        return (new VendorPortalBillResource(
            $action->bill($this->portalAccount($request), $billUlid),
        ))->response();
    }

    public function storeBill(SubmitVendorBillRequest $request, SubmitVendorBillAction $action): JsonResponse
    {
        $bill = $action->execute($this->portalAccount($request), $request->validated());

        return (new VendorPortalBillResource($bill))->response()->setStatusCode(201);
    }

    public function payments(Request $request, VendorPortalQueryAction $action): JsonResponse
    {
        return VendorPortalPaymentResource::collection(
            $action->payments($this->portalAccount($request), $request),
        )->response();
    }

    public function payment(Request $request, string $paymentUlid, VendorPortalQueryAction $action): JsonResponse
    {
        return (new VendorPortalPaymentResource(
            $action->payment($this->portalAccount($request), $paymentUlid),
        ))->response();
    }
}

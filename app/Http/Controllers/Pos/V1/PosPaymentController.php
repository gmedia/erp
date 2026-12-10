<?php

namespace App\Http\Controllers\Pos\V1;

use App\Actions\Pos\AttachPosPaymentProofAction;
use App\Actions\Pos\ConfirmPosPaymentAction;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\V1\Concerns\ResolvesPosResources;
use App\Http\Requests\Pos\V1\AttachPosPaymentProofRequest;
use App\Http\Requests\Pos\V1\ConfirmPosPaymentRequest;
use App\Http\Resources\Pos\V1\PosOrderResource;
use App\Http\Resources\Pos\V1\PosPaymentResource;
use Illuminate\Http\JsonResponse;

/**
 * Pembayaran POS native (T6C-POS-PR7, #1256): pelunasan / split payment dan unggahan bukti bayar fase
 * kedua. Pembayaran milik perusahaan/cabang lain selalu 404 (anti-IDOR).
 */
class PosPaymentController extends Controller
{
    use ResolvesPosResources;

    public function store(ConfirmPosPaymentRequest $request, string $posOrder, ConfirmPosPaymentAction $action): JsonResponse
    {
        $order = $this->posOrder($request, $posOrder);

        $updated = $action->execute(
            $this->posTerminal($request),
            $order,
            $request->validated(),
            $request->user(),
        );

        return (new PosOrderResource($updated))->response()->setStatusCode(200);
    }

    public function attachProof(
        AttachPosPaymentProofRequest $request,
        string $posPayment,
        AttachPosPaymentProofAction $action,
    ): PosPaymentResource {
        $updated = $action->execute(
            $this->posTerminal($request),
            $this->posPayment($request, $posPayment),
            (string) $request->validated('upload_id'),
        );

        return new PosPaymentResource($updated->load('paymentIntent'));
    }
}

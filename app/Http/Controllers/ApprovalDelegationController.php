<?php

namespace App\Http\Controllers;

use App\Actions\ApprovalDelegations\ExportApprovalDelegationsAction;
use App\Actions\ApprovalDelegations\IndexApprovalDelegationsAction;
use App\Domain\ApprovalDelegations\ApprovalDelegationAccess;
use App\DTOs\ApprovalDelegations\UpdateApprovalDelegationData;
use App\Http\Controllers\Concerns\LoadsResourceRelations;
use App\Http\Requests\ApprovalDelegations\ExportApprovalDelegationRequest;
use App\Http\Requests\ApprovalDelegations\IndexApprovalDelegationRequest;
use App\Http\Requests\ApprovalDelegations\StoreApprovalDelegationRequest;
use App\Http\Requests\ApprovalDelegations\UpdateApprovalDelegationRequest;
use App\Http\Resources\ApprovalDelegations\ApprovalDelegationCollection;
use App\Http\Resources\ApprovalDelegations\ApprovalDelegationResource;
use App\Models\ApprovalDelegation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ApprovalDelegationController extends Controller
{
    use LoadsResourceRelations;

    public function __construct(private readonly ApprovalDelegationAccess $access) {}

    public function index(
        IndexApprovalDelegationRequest $request,
        IndexApprovalDelegationsAction $action,
    ): ApprovalDelegationCollection {
        $delegations = $action->execute($request, $this->access->scopeFilters($request));

        return new ApprovalDelegationCollection($delegations);
    }

    public function store(StoreApprovalDelegationRequest $request): JsonResponse
    {
        $delegation = ApprovalDelegation::create($request->validated());

        return response()->json([
            'message' => __('approval_delegation_api.created'),
            'data' => new ApprovalDelegationResource($this->loadResourceRelations($delegation)),
        ], 201);
    }

    public function show(Request $request, ApprovalDelegation $approvalDelegation): ApprovalDelegationResource
    {
        $this->access->assertAccessible($request, $approvalDelegation, false);

        return new ApprovalDelegationResource($this->loadResourceRelations($approvalDelegation));
    }

    public function update(
        UpdateApprovalDelegationRequest $request,
        ApprovalDelegation $approvalDelegation,
    ): JsonResponse {
        $dto = UpdateApprovalDelegationData::fromArray($request->validated());

        $approvalDelegation->update($dto->toArray());

        return response()->json([
            'message' => __('approval_delegation_api.updated'),
            'data' => new ApprovalDelegationResource($this->loadResourceRelations($approvalDelegation)),
        ]);
    }

    public function destroy(Request $request, ApprovalDelegation $approvalDelegation): JsonResponse
    {
        $this->access->assertAccessible($request, $approvalDelegation, true);

        return $this->destroyModel($approvalDelegation);
    }

    public function export(
        ExportApprovalDelegationRequest $request,
        ExportApprovalDelegationsAction $action,
    ): JsonResponse {
        return $action->execute($request, $this->access->scopeFilters($request));
    }

    protected function resourceRelations(): array
    {
        return ['delegator:id,name', 'delegate:id,name'];
    }
}

<?php

namespace App\Http\Controllers;

use App\Actions\PersonalDataIncidents\ExportPersonalDataIncidentPdfAction;
use App\Actions\PersonalDataIncidents\IndexPersonalDataIncidentsAction;
use App\Actions\PersonalDataIncidents\PersonalDataIncidentWorkflowAction;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\RespondsWithDocumentPdf;
use App\Http\Requests\PersonalDataIncidents\IndexPersonalDataIncidentRequest;
use App\Http\Requests\PersonalDataIncidents\PersonalDataIncidentStepRequest;
use App\Http\Requests\PersonalDataIncidents\StorePersonalDataIncidentRequest;
use App\Http\Requests\PersonalDataIncidents\UpdatePersonalDataIncidentRequest;
use App\Http\Resources\PersonalDataIncidents\PersonalDataIncidentResource;
use App\Models\PersonalDataIncident;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Register insiden kebocoran data pribadi (#2282). Insiden perusahaan atau cabang lain dijawab 404.
 */
class PersonalDataIncidentController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;
    use RespondsWithDocumentPdf;

    public function __construct(private readonly PersonalDataIncidentWorkflowAction $workflow) {}

    public function index(IndexPersonalDataIncidentRequest $request, IndexPersonalDataIncidentsAction $action): JsonResponse
    {
        $incidents = $action->execute($request, $this->activeCompanyId($request), $this->resolveBranchScope(null));

        return PersonalDataIncidentResource::collection($incidents)->response();
    }

    public function store(StorePersonalDataIncidentRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $this->enforceBranchOnStore($validated);

        $incident = $this->workflow->register(
            $validated,
            $this->activeCompanyId($request),
            $this->actor($request),
        );

        return $this->itemResponse($incident)->setStatusCode(201);
    }

    public function show(PersonalDataIncident $personalDataIncident): JsonResponse
    {
        $this->abortUnlessBranchInScope($personalDataIncident->branch_id);

        return $this->itemResponse($personalDataIncident);
    }

    public function update(UpdatePersonalDataIncidentRequest $request, PersonalDataIncident $personalDataIncident): JsonResponse
    {
        $this->abortUnlessBranchInScope($personalDataIncident->branch_id);

        $validated = $request->validated();
        $this->stripBranchIfScoped($validated);

        return $this->itemResponse($this->workflow->update($personalDataIncident, $validated));
    }

    public function destroy(PersonalDataIncident $personalDataIncident): Response
    {
        $this->abortUnlessBranchInScope($personalDataIncident->branch_id);
        $this->workflow->delete($personalDataIncident);

        return response()->noContent();
    }

    public function assess(PersonalDataIncidentStepRequest $request, PersonalDataIncident $personalDataIncident): JsonResponse
    {
        $this->abortUnlessBranchInScope($personalDataIncident->branch_id);

        return $this->itemResponse($this->workflow->assess(
            $personalDataIncident,
            $request->validated('containment_actions'),
        ));
    }

    public function notify(PersonalDataIncidentStepRequest $request, PersonalDataIncident $personalDataIncident): JsonResponse
    {
        $this->abortUnlessBranchInScope($personalDataIncident->branch_id);

        return $this->itemResponse($this->workflow->notify(
            $personalDataIncident,
            $request->validated(),
        ));
    }

    public function requestClose(PersonalDataIncidentStepRequest $request, PersonalDataIncident $personalDataIncident): JsonResponse
    {
        $this->abortUnlessBranchInScope($personalDataIncident->branch_id);

        return $this->itemResponse($this->workflow->requestClose(
            $personalDataIncident,
            (string) $request->validated('closure_notes'),
            $this->actor($request),
        ));
    }

    public function approveClose(Request $request, PersonalDataIncident $personalDataIncident): JsonResponse
    {
        $this->abortUnlessBranchInScope($personalDataIncident->branch_id);

        return $this->itemResponse($this->workflow->approveClose(
            $personalDataIncident,
            $this->actor($request),
        ));
    }

    public function reportPdf(
        Request $request,
        PersonalDataIncident $personalDataIncident,
        ExportPersonalDataIncidentPdfAction $action,
    ): Response {
        $this->abortUnlessBranchInScope($personalDataIncident->branch_id);

        return $this->documentPdfResponse($request, $action->execute($personalDataIncident));
    }

    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    private function itemResponse(PersonalDataIncident $item): JsonResponse
    {
        $item->refresh()->load(PersonalDataIncident::RESOURCE_RELATIONS);

        return (new PersonalDataIncidentResource($item))->response();
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}

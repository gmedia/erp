<?php

namespace App\Http\Controllers;

use App\Actions\PersonalDataRequests\DeletionPreconditions;
use App\Actions\PersonalDataRequests\ExecutePersonalDataDeletionAction;
use App\Actions\PersonalDataRequests\ExportDeletionRecordPdfAction;
use App\Actions\PersonalDataRequests\ExportPersonalDataAction;
use App\Actions\PersonalDataRequests\IndexPersonalDataRequestsAction;
use App\Actions\PersonalDataRequests\PersonalDataRequestWorkflowAction;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\RespondsWithDocumentPdf;
use App\Http\Requests\PersonalDataRequests\IndexPersonalDataRequestRequest;
use App\Http\Requests\PersonalDataRequests\IndexPersonalDataSubjectRequest;
use App\Http\Requests\PersonalDataRequests\PersonalDataRequestStepRequest;
use App\Http\Requests\PersonalDataRequests\StorePersonalDataRequestRequest;
use App\Http\Resources\PersonalDataRequests\PersonalDataRequestResource;
use App\Models\PersonalDataRequest;
use App\Models\User;
use App\Support\Privacy\PersonalDataInventory;
use App\Support\Privacy\PersonalDataSubjectLocator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Register permintaan data pribadi: akses, perbaikan, dan penghapusan (#2263). Permintaan perusahaan atau cabang lain
 * dijawab 404.
 */
class PersonalDataRequestController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;
    use RespondsWithDocumentPdf;

    private const SUBJECT_LIMIT = 50;

    public function __construct(private readonly PersonalDataRequestWorkflowAction $workflow) {}

    public function index(IndexPersonalDataRequestRequest $request, IndexPersonalDataRequestsAction $action): JsonResponse
    {
        $requests = $action->execute($request, $this->activeCompanyId($request), $this->resolveBranchScope(null));

        return PersonalDataRequestResource::collection($requests)->response();
    }

    public function store(StorePersonalDataRequestRequest $request): JsonResponse
    {
        $item = $this->workflow->register(
            $request->validated(),
            $this->activeCompanyId($request),
            $this->resolveBranchScope(null),
            $this->actor($request),
        );

        return $this->itemResponse($item)->setStatusCode(201);
    }

    public function show(PersonalDataRequest $personalDataRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($personalDataRequest->branch_id);

        return $this->itemResponse($personalDataRequest);
    }

    /**
     * Pilihan subjek untuk formulir pencatatan. Email ikut ditampilkan agar orang yang namanya sama tidak tertukar.
     */
    public function subjects(IndexPersonalDataSubjectRequest $request, PersonalDataSubjectLocator $subjects): JsonResponse
    {
        $subjectType = $request->string('subject_type')->toString();
        $query = $subjects->query($subjectType, $this->activeCompanyId($request), $this->resolveBranchScope(null));

        if ($request->filled('search')) {
            PersonalDataSubjectLocator::search($query, $request->string('search')->toString());
        }

        $rows = $query->orderBy('name')->orderBy('id')->limit(self::SUBJECT_LIMIT)->get();

        return response()->json(['data' => $rows->map(fn (Model $subject): array => $subject->only(['id', 'name', 'email']))]);
    }

    public function verify(PersonalDataRequestStepRequest $request, PersonalDataRequest $personalDataRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($personalDataRequest->branch_id);

        return $this->itemResponse($this->workflow->verify(
            $personalDataRequest,
            (string) $request->validated('verification_note'),
            $this->actor($request),
        ));
    }

    public function reject(PersonalDataRequestStepRequest $request, PersonalDataRequest $personalDataRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($personalDataRequest->branch_id);

        return $this->itemResponse($this->workflow->reject(
            $personalDataRequest,
            (string) $request->validated('rejection_reason'),
            $this->actor($request),
        ));
    }

    public function complete(PersonalDataRequestStepRequest $request, PersonalDataRequest $personalDataRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($personalDataRequest->branch_id);

        return $this->itemResponse($this->workflow->complete(
            $personalDataRequest,
            $request->validated('completion_note'),
            $this->actor($request),
        ));
    }

    public function notify(PersonalDataRequestStepRequest $request, PersonalDataRequest $personalDataRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($personalDataRequest->branch_id);

        return $this->itemResponse($this->workflow->recordNotification(
            $personalDataRequest,
            (string) $request->validated('notified_at'),
            $this->actor($request),
        ));
    }

    /**
     * Berkas data pribadi untuk permintaan akses. POST karena waktu dan pelaku unduhan dicatat.
     */
    public function export(Request $request, PersonalDataRequest $personalDataRequest, ExportPersonalDataAction $action): Response
    {
        $this->abortUnlessBranchInScope($personalDataRequest->branch_id);
        $content = $action->execute($personalDataRequest, $this->actor($request));

        return response($content, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                $personalDataRequest->request_number . '.xlsx',
            ),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Pratinjau penghapusan: yang akan dianonimkan, yang disimpan beserta alasannya, dan yang menahan.
     */
    public function preview(
        PersonalDataRequest $personalDataRequest,
        PersonalDataInventory $inventory,
        DeletionPreconditions $preconditions,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($personalDataRequest->branch_id);

        if ($personalDataRequest->type !== PersonalDataRequest::TYPE_DELETION) {
            throw PersonalDataRequestWorkflowAction::typeMismatch();
        }

        if (! $personalDataRequest->isOpen()) {
            throw PersonalDataRequestWorkflowAction::invalidStatus($personalDataRequest);
        }

        return response()->json(['data' => [
            ...$inventory->summary($personalDataRequest->subject_type, $personalDataRequest->subject_id, $personalDataRequest->company_id),
            'holds' => array_map(
                static fn (array $hold): array => [...$hold, 'message' => DeletionPreconditions::holdLabel($hold)],
                $preconditions->holds($personalDataRequest),
            ),
        ]]);
    }

    public function approve(PersonalDataRequestStepRequest $request, PersonalDataRequest $personalDataRequest): JsonResponse
    {
        $this->abortUnlessBranchInScope($personalDataRequest->branch_id);

        return $this->itemResponse($this->workflow->approve(
            $personalDataRequest,
            $request->boolean('documents_archived'),
            $this->actor($request),
        ));
    }

    public function execute(Request $request, PersonalDataRequest $personalDataRequest, ExecutePersonalDataDeletionAction $action): JsonResponse
    {
        $this->abortUnlessBranchInScope($personalDataRequest->branch_id);

        return $this->itemResponse($action->execute($personalDataRequest, $this->actor($request)));
    }

    /**
     * Berita acara penghapusan yang sudah dilaksanakan.
     */
    public function pdf(Request $request, PersonalDataRequest $personalDataRequest, ExportDeletionRecordPdfAction $action): Response
    {
        $this->abortUnlessBranchInScope($personalDataRequest->branch_id);

        return $this->documentPdfResponse($request, $action->execute($personalDataRequest));
    }

    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    private function itemResponse(PersonalDataRequest $item): JsonResponse
    {
        $item->refresh()->load(PersonalDataRequest::RESOURCE_RELATIONS);
        app(IndexPersonalDataRequestsAction::class)->loadSubjectNames(new Collection([$item]), $item->company_id);

        return (new PersonalDataRequestResource($item))->response();
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}

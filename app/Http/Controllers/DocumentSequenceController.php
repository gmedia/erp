<?php

namespace App\Http\Controllers;

use App\Actions\DocumentSequences\GenerateDocumentNumberAction;
use App\Http\Requests\DocumentSequences\PreviewDocumentNumberRequest;
use App\Http\Requests\DocumentSequences\StoreDocumentSequenceRequest;
use App\Http\Requests\DocumentSequences\UpdateDocumentSequenceRequest;
use App\Http\Resources\DocumentSequences\DocumentSequenceResource;
use App\Models\DocumentSequence;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/**
 * Admin definisi nomor dokumen (document_sequences).
 */
class DocumentSequenceController extends Controller
{
    public function index(): JsonResponse
    {
        $sequences = DocumentSequence::query()
            ->where('period_key', DocumentSequence::PERIOD_ALL)
            ->with('branch:id,name')
            ->orderBy('document_type')
            ->orderBy('branch_id')
            ->paginate(15);

        return DocumentSequenceResource::collection($sequences)->response();
    }

    public function store(StoreDocumentSequenceRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $sequence = DocumentSequence::create([
            ...$validated,
            'company_id' => $validated['company_id'] ?? DocumentSequence::DEFAULT_COMPANY_ID,
            'period_key' => DocumentSequence::PERIOD_ALL,
            'format_pattern' => $validated['format_pattern'] ?? '{PREFIX}-{YYYY}-{SEQ}',
            'padding' => $validated['padding'] ?? 6,
            'is_active' => $validated['is_active'] ?? true,
            'last_number' => 0,
        ]);

        return (new DocumentSequenceResource($sequence))
            ->response()
            ->setStatusCode(201);
    }

    public function show(DocumentSequence $documentSequence): JsonResponse
    {
        return (new DocumentSequenceResource($documentSequence->load('branch:id,name')))->response();
    }

    public function update(UpdateDocumentSequenceRequest $request, DocumentSequence $documentSequence): JsonResponse
    {
        $documentSequence->update($request->validated());

        return (new DocumentSequenceResource($documentSequence))->response();
    }

    public function destroy(DocumentSequence $documentSequence): JsonResponse
    {
        return $this->destroyModel($documentSequence);
    }

    /**
     * Pratinjau nomor berikutnya tanpa mengubah last_number.
     */
    public function preview(PreviewDocumentNumberRequest $request, GenerateDocumentNumberAction $action): JsonResponse
    {
        $validated = $request->validated();

        $number = $action->preview(
            $validated['document_type'],
            $validated['branch_id'] ?? null,
            isset($validated['date']) ? Carbon::parse($validated['date']) : null,
        );

        return response()->json(['number' => $number]);
    }
}

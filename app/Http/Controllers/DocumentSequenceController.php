<?php

namespace App\Http\Controllers;

use App\Actions\DocumentSequences\GenerateDocumentNumberAction;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\DocumentSequences\PreviewDocumentNumberRequest;
use App\Http\Requests\DocumentSequences\StoreDocumentSequenceRequest;
use App\Http\Requests\DocumentSequences\UpdateDocumentSequenceRequest;
use App\Http\Resources\DocumentSequences\DocumentSequenceResource;
use App\Models\DocumentSequence;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Admin definisi nomor dokumen (document_sequences).
 *
 * Baris counter per periode (period_key selain ALL) hanya dibaca lewat pratinjau/generator;
 * API tidak boleh mengubah atau menghapusnya.
 */
class DocumentSequenceController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $scopedBranchId = $this->resolveBranchFromRequest($request);

        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $search = trim((string) $request->string('search'));

        $sequences = DocumentSequence::query()
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $this->activeCompanyId($request)))
            ->where('period_key', DocumentSequence::PERIOD_ALL)
            ->when($scopedBranchId !== null, fn (Builder $query) => $query->where('branch_id', $scopedBranchId))
            ->when($search !== '', function (Builder $query) use ($search) {
                $term = '%' . addcslashes($search, '%_\\') . '%';

                $query->where(function (Builder $inner) use ($term) {
                    $inner->where('document_type', 'like', $term)
                        ->orWhere('prefix', 'like', $term)
                        ->orWhere('format_pattern', 'like', $term);
                });
            })
            ->when($request->filled('is_active'), fn (Builder $query) => $query->where('is_active', $request->boolean('is_active')))
            ->with('branch:id,name')
            ->orderBy('document_type')
            ->orderBy('branch_id')
            ->paginate($perPage);

        return DocumentSequenceResource::collection($sequences)->response();
    }

    public function store(StoreDocumentSequenceRequest $request): JsonResponse
    {
        $validated = $request->validated();

        // Operator ber-cabang hanya boleh membuat definisi untuk cabangnya sendiri (bukan global).
        // Cast eksplisit: aturan `integer` menerima numeric string ("5") dan mempertahankannya sebagai string.
        $scopedBranchId = $this->resolveBranchScope(null);
        $targetBranchId = isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;

        if ($scopedBranchId !== null && $targetBranchId !== $scopedBranchId) {
            abort(403);
        }

        $this->stampActiveCompany($request, $validated);

        $sequence = DocumentSequence::create([
            ...$validated,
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
        $this->abortUnlessDefinition($documentSequence);

        return (new DocumentSequenceResource($documentSequence->load('branch:id,name')))->response();
    }

    public function update(UpdateDocumentSequenceRequest $request, DocumentSequence $documentSequence): JsonResponse
    {
        $this->abortUnlessDefinition($documentSequence);

        $documentSequence->update($request->validated());

        return (new DocumentSequenceResource($documentSequence))->response();
    }

    public function destroy(DocumentSequence $documentSequence): JsonResponse
    {
        $this->abortUnlessDefinition($documentSequence);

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
            $this->resolveBranchScope($validated['branch_id'] ?? null),
            isset($validated['date']) ? Carbon::parse($validated['date']) : null,
            $this->activeCompanyId($request),
        );

        return response()->json(['number' => $number]);
    }

    /**
     * Hanya definisi (period_key = ALL) di dalam cabang yang diizinkan. Baris counter → 404; cabang lain → 404.
     */
    private function abortUnlessDefinition(DocumentSequence $documentSequence): void
    {
        abort_if($documentSequence->period_key !== DocumentSequence::PERIOD_ALL, 404);

        $this->abortUnlessBranchInScope($documentSequence->branch_id);
    }
}

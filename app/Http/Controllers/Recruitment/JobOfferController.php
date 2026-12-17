<?php

namespace App\Http\Controllers\Recruitment;

use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Recruitment\SaveJobOfferRequest;
use App\Http\Resources\Recruitment\JobOfferResource;
use App\Models\JobOffer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Penawaran kerja (T6D-PR1, #1391). Perusahaan diturunkan dari pelamar dan selalu perusahaan aktif.
 */
class JobOfferController extends Controller
{
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $offers = JobOffer::query()
            ->where('company_id', $this->activeCompanyId($request))
            ->with('applicant.vacancy')
            ->when($request->query('status'), fn ($query, mixed $status) => $query->where('status', (string) $status))
            ->orderByDesc('id')
            ->paginate(min(max((int) $request->query('per_page', 15), 1), 100));

        return JobOfferResource::collection($offers)->response();
    }

    public function store(SaveJobOfferRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $this->stampActiveCompany($request, $validated);

        $offer = JobOffer::query()->create($validated);
        $offer->refresh()->load('applicant.vacancy');

        return (new JobOfferResource($offer))->response()->setStatusCode(201);
    }

    public function show(Request $request, JobOffer $jobOffer): JsonResponse
    {
        $this->ensureRecordAccessible($request, $jobOffer);
        $jobOffer->loadMissing('applicant.vacancy');

        return (new JobOfferResource($jobOffer))->response();
    }

    public function update(SaveJobOfferRequest $request, JobOffer $jobOffer): JsonResponse
    {
        $jobOffer->update($request->validated());
        $jobOffer->refresh()->load('applicant.vacancy');

        return (new JobOfferResource($jobOffer))->response();
    }

    public function destroy(Request $request, JobOffer $jobOffer): JsonResponse
    {
        $this->ensureRecordAccessible($request, $jobOffer);

        $jobOffer->delete();

        return response()->json(null, 204);
    }

    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    private function ensureRecordAccessible(Request $request, JobOffer $offer): void
    {
        if ((int) $offer->company_id !== $this->activeCompanyId($request)) {
            abort(404);
        }
    }
}

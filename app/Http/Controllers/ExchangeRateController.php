<?php

namespace App\Http\Controllers;

use App\Actions\Currency\ResolveExchangeRateAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Requests\ExchangeRates\StoreExchangeRateRequest;
use App\Http\Requests\ExchangeRates\UpdateExchangeRateRequest;
use App\Http\Resources\ExchangeRates\ExchangeRateResource;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Currency;
use App\Models\ExchangeRate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Kurs bertanggal efektif (T2A-PR2, #1004). Route key `ulid` (Rule 10).
 *
 * Otorisasi cabang (SEBELUM validasi, seragam 404 untuk cabang lain):
 * - Kurs cabang lain tidak pernah terlihat atau berubah oleh user ber-cabang.
 * - Kurs global (branch null) boleh dibaca semua cabang, tetapi hanya user tanpa cabang yang boleh mengubahnya.
 */
class ExchangeRateController extends Controller
{
    use ResolvesBranchScope;

    private const SORTABLE = ['effective_from', 'from_currency', 'rate_type', 'rate', 'created_at'];

    public function index(Request $request): JsonResponse
    {
        $requestedBranchId = $this->requestedBranchId($request);
        $this->abortUnlessRequestedBranchAllowed($requestedBranchId);
        $scopedBranchId = $this->resolveBranchScope($requestedBranchId);

        $rates = ExchangeRate::query()
            ->with(['branch', 'creator'])
            ->when(
                $scopedBranchId !== null,
                fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                    ->where('branch_id', $scopedBranchId)
                    ->orWhereNull('branch_id')),
            )
            ->when(
                $scopedBranchId === null && $requestedBranchId !== null,
                fn (Builder $query) => $query->where('branch_id', $requestedBranchId),
            )
            ->when($this->stringInput($request, 'scope') === 'global', fn (Builder $query) => $query->whereNull('branch_id'))
            ->when($this->stringInput($request, 'search') !== null, fn (Builder $query) => $this->applySearch(
                $query,
                (string) $this->stringInput($request, 'search'),
            ))
            ->when($this->stringInput($request, 'from_currency') !== null, fn (Builder $query) => $query->where(
                'from_currency',
                strtoupper((string) $this->stringInput($request, 'from_currency')),
            ))
            ->when($this->stringInput($request, 'to_currency') !== null, fn (Builder $query) => $query->where(
                'to_currency',
                strtoupper((string) $this->stringInput($request, 'to_currency')),
            ))
            ->when($this->stringInput($request, 'rate_type') !== null, fn (Builder $query) => $query->where(
                'rate_type',
                (string) $this->stringInput($request, 'rate_type'),
            ))
            ->when($this->stringInput($request, 'effective_on') !== null, fn (Builder $query) => $this->applyEffectiveOn(
                $query,
                (string) $this->stringInput($request, 'effective_on'),
            ))
            ->orderBy($this->sortColumn($request), $request->input('direction') === 'desc' ? 'desc' : 'asc')
            ->orderBy('id')
            ->paginate(min(max((int) $request->integer('per_page', 15), 1), 100));

        return ExchangeRateResource::collection($rates)->response();
    }

    public function store(StoreExchangeRateRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $branchId = isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;

        $rate = ExchangeRate::create([
            ...$validated,
            'branch_id' => $branchId,
            'company_id' => $this->resolveCompanyId($branchId),
            'created_by' => $request->user()?->id,
        ]);

        return (new ExchangeRateResource($rate->load(['branch', 'creator'])))
            ->response()
            ->setStatusCode(201);
    }

    public function show(ExchangeRate $exchangeRate): JsonResponse
    {
        $this->abortUnlessReadable($exchangeRate);

        return (new ExchangeRateResource($exchangeRate->load(['branch', 'creator'])))->response();
    }

    public function update(UpdateExchangeRateRequest $request, ExchangeRate $exchangeRate): JsonResponse
    {
        $validated = $request->validated();

        if (array_key_exists('branch_id', $validated)) {
            $validated['branch_id'] = $validated['branch_id'] === null ? null : (int) $validated['branch_id'];
            $validated['company_id'] = $this->resolveCompanyId($validated['branch_id']);
        }

        $exchangeRate->update($validated);

        return (new ExchangeRateResource($exchangeRate->refresh()->load(['branch', 'creator'])))->response();
    }

    public function destroy(ExchangeRate $exchangeRate): JsonResponse
    {
        $this->abortUnlessMutable($exchangeRate);

        return $this->destroyModel($exchangeRate);
    }

    /**
     * Harus didaftarkan sebelum `/{exchangeRate}` (lihat routes/api/exchange-rates.php).
     */
    public function resolve(Request $request, ResolveExchangeRateAction $action): JsonResponse
    {
        $validated = $request->validate([
            'from_currency' => ['required', 'string', 'size:3'],
            'to_currency' => ['nullable', 'string', 'size:3'],
            'rate_type' => ['required', 'string', Rule::in(ExchangeRate::RATE_TYPES)],
            'date' => ['required', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $from = strtoupper(trim((string) $validated['from_currency']));
        $to = strtoupper(trim((string) ($validated['to_currency'] ?? Currency::BASE_IDR)));
        $requestedBranchId = isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;
        $this->abortUnlessRequestedBranchAllowed($requestedBranchId);
        $branchId = $this->resolveBranchScope($requestedBranchId);

        $rate = $action->execute($from, $to, $validated['rate_type'], $validated['date'], $branchId);
        $record = $from === $to
            ? null
            : $action->resolveRecord($from, $to, $validated['rate_type'], $validated['date'], $branchId);

        return response()->json(['data' => [
            'from_currency' => $from,
            'to_currency' => $to,
            'rate_type' => $validated['rate_type'],
            'date' => $validated['date'],
            'branch_id' => $branchId,
            'rate' => $rate,
            'exchange_rate_ulid' => $record?->ulid,
            'effective_from' => $record?->effective_from?->format('Y-m-d'),
            'effective_to' => $record?->effective_to?->format('Y-m-d'),
            'source' => $record?->source,
        ]]);
    }

    /**
     * Permintaan `branch_id` cabang lain oleh user ber-cabang -> 404 seragam (tanpa membocorkan data cabang lain).
     */
    private function abortUnlessRequestedBranchAllowed(?int $requestedBranchId): void
    {
        if ($requestedBranchId === null) {
            return;
        }

        $this->abortUnlessBranchInScope($requestedBranchId);
    }

    /**
     * Kurs cabang lain -> 404 (seragam); kurs global boleh dibaca semua cabang.
     */
    private function abortUnlessReadable(ExchangeRate $rate): void
    {
        if ($rate->branch_id === null) {
            return;
        }

        $this->abortUnlessBranchInScope($rate->branch_id);
    }

    /**
     * Ubah/hapus: cabang lain -> 404; kurs global oleh user ber-cabang -> 403. Dipanggil sebelum validasi.
     */
    private function abortUnlessMutable(ExchangeRate $rate): void
    {
        $scopedBranchId = $this->resolveBranchScope(null);

        if ($scopedBranchId === null) {
            return;
        }

        if ($rate->branch_id === null) {
            throw ApiErrorException::translated(403, 'fx.global_rate_forbidden', 'fx.global_rate_forbidden');
        }

        $this->abortUnlessBranchInScope($rate->branch_id);
    }

    /**
     * FK-safe `company_id`: dari cabang bila ada, lalu perusahaan pertama yang tersedia.
     */
    private function resolveCompanyId(?int $branchId): ?int
    {
        if ($branchId !== null) {
            return Branch::query()->whereKey($branchId)->value('company_id');
        }

        return Company::query()->orderBy('id')->value('id');
    }

    private function requestedBranchId(Request $request): ?int
    {
        $raw = $request->query('branch_id');

        return is_numeric($raw) ? (int) $raw : null;
    }

    private function stringInput(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function sortColumn(Request $request): string
    {
        $sort = $request->query('sort');

        return is_string($sort) && in_array($sort, self::SORTABLE, true) ? $sort : 'effective_from';
    }

    private function applySearch(Builder $query, string $search): void
    {
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $query->where(fn (Builder $inner) => $inner
            ->where('from_currency', 'like', $term)
            ->orWhere('to_currency', 'like', $term)
            ->orWhere('source', 'like', $term)
            ->orWhere('notes', 'like', $term));
    }

    private function applyEffectiveOn(Builder $query, string $date): void
    {
        $query->where('effective_from', '<=', $date)
            ->where(fn (Builder $inner) => $inner
                ->whereNull('effective_to')
                ->orWhere('effective_to', '>=', $date));
    }
}

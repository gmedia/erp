<?php

namespace App\Http\Controllers;

use App\Http\Requests\Currencies\IndexCurrencyRequest;
use App\Http\Requests\Currencies\UpdateCurrencyRequest;
use App\Http\Resources\Currencies\CurrencyResource;
use App\Models\Currency;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/**
 * Master mata uang FX (T2A-PR2, #1004). Route key `ulid` (Rule 10).
 *
 * Mata uang bersifat global (tanpa cabang), sehingga tidak ada branch scoping di sini.
 * Kode dan penanda basis tidak dapat diubah lewat API.
 */
class CurrencyController extends Controller
{
    private const SORTABLE = ['code', 'name', 'is_base', 'is_active', 'created_at'];

    public function index(IndexCurrencyRequest $request): JsonResponse
    {
        $sort = in_array($request->input('sort'), self::SORTABLE, true)
            ? (string) $request->input('sort')
            : 'code';
        $direction = $request->input('direction') === 'desc' ? 'desc' : 'asc';

        $currencies = Currency::query()
            ->when(
                is_string($request->input('search')) && $request->input('search') !== '',
                fn (Builder $query) => $this->applySearch($query, (string) $request->input('search')),
            )
            ->when(
                $request->has('is_active') && $request->input('is_active') !== null,
                fn (Builder $query) => $query->where('is_active', $request->boolean('is_active')),
            )
            ->when(
                $request->has('is_base') && $request->input('is_base') !== null,
                fn (Builder $query) => $query->where('is_base', $request->boolean('is_base')),
            )
            ->orderBy($sort, $direction)
            ->orderBy('id')
            ->paginate((int) $request->integer('per_page', 15));

        return CurrencyResource::collection($currencies)->response();
    }

    public function show(Currency $currency): JsonResponse
    {
        return (new CurrencyResource($currency))->response();
    }

    public function update(UpdateCurrencyRequest $request, Currency $currency): JsonResponse
    {
        $currency->update($request->safe()->except(['code', 'is_base']));

        return (new CurrencyResource($currency->refresh()))->response();
    }

    private function applySearch(Builder $query, string $search): void
    {
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $query->where(fn (Builder $inner) => $inner
            ->where('code', 'like', $term)
            ->orWhere('name', 'like', $term)
            ->orWhere('symbol', 'like', $term));
    }
}

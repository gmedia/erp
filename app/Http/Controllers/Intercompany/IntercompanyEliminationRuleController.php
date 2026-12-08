<?php

namespace App\Http\Controllers\Intercompany;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Intercompany\SaveIntercompanyEliminationRuleRequest;
use App\Http\Resources\Intercompany\IntercompanyEliminationRuleResource;
use App\Models\IntercompanyEliminationRule;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Aturan eliminasi antar perusahaan (T4D-PR4, #1093). Konfigurasi global (tanpa cakupan perusahaan): tulis hanya untuk `view_all_companies`.
 * Duplikat (source_account_code, target_account_code, rule_type) ditolak 422, baik lewat pra-cek
 * maupun lewat UniqueConstraintViolationException bila kalah balapan.
 */
class IntercompanyEliminationRuleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $search = $request->input('search');
        $ruleType = $request->input('rule_type');

        $rules = IntercompanyEliminationRule::query()
            ->when(is_string($ruleType) && in_array($ruleType, IntercompanyEliminationRule::RULE_TYPES, true), fn ($query) => $query->where('rule_type', $ruleType))
            ->when($request->has('is_active') && $request->input('is_active') !== null && $request->input('is_active') !== '', fn ($query) => $query->where('is_active', $request->boolean('is_active')))
            ->when(is_string($search) && $search !== '', function ($query) use ($search): void {
                $term = '%' . addcslashes($search, '%_\\') . '%';
                $query->where(fn ($inner) => $inner->where('name', 'like', $term)
                    ->orWhere('source_account_code', 'like', $term)
                    ->orWhere('target_account_code', 'like', $term));
            })
            ->orderBy('rule_type')
            ->orderBy('source_account_code')
            ->orderBy('id')
            ->paginate($perPage);

        return IntercompanyEliminationRuleResource::collection($rules)->response();
    }

    public function show(IntercompanyEliminationRule $intercompanyEliminationRule): JsonResponse
    {
        return (new IntercompanyEliminationRuleResource($intercompanyEliminationRule))->response();
    }

    public function store(Request $request): JsonResponse
    {
        $this->ensureGlobalConfigurationAllowed($request);

        $validated = $request->validate(SaveIntercompanyEliminationRuleRequest::rulesFor(true));
        $this->assertNotDuplicate($validated, null);

        $rule = $this->persist(fn (): IntercompanyEliminationRule => IntercompanyEliminationRule::query()->create([
            ...$validated,
            'created_by' => Auth::id(),
        ]));

        return (new IntercompanyEliminationRuleResource($rule->refresh()))->response()->setStatusCode(201);
    }

    public function update(Request $request, IntercompanyEliminationRule $intercompanyEliminationRule): JsonResponse
    {
        $this->ensureGlobalConfigurationAllowed($request);

        $validated = $request->validate(SaveIntercompanyEliminationRuleRequest::rulesFor(false));
        $this->assertNotDuplicate([...$intercompanyEliminationRule->only(['source_account_code', 'target_account_code', 'rule_type']), ...$validated], $intercompanyEliminationRule->id);

        $rule = $this->persist(function () use ($intercompanyEliminationRule, $validated): IntercompanyEliminationRule {
            $intercompanyEliminationRule->update($validated);

            return $intercompanyEliminationRule;
        });

        return (new IntercompanyEliminationRuleResource($rule->refresh()))->response();
    }

    public function destroy(Request $request, IntercompanyEliminationRule $intercompanyEliminationRule): JsonResponse
    {
        $this->ensureGlobalConfigurationAllowed($request);

        return $this->destroyModel($intercompanyEliminationRule);
    }

    /**
     * Aturan eliminasi bersifat GLOBAL (memengaruhi konsolidasi semua perusahaan): hanya pengguna dengan
     * `view_all_companies` boleh mengubahnya; pengguna satu perusahaan ditolak 403 sebelum validasi (anti-oracle).
     */
    private function ensureGlobalConfigurationAllowed(Request $request): void
    {
        if (! app(CompanyScopeResolver::class)->userCanViewAllCompanies($request->user())) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function assertNotDuplicate(array $attributes, ?int $ignoreId): void
    {
        $exists = IntercompanyEliminationRule::query()
            ->where('source_account_code', $attributes['source_account_code'])
            ->where('target_account_code', $attributes['target_account_code'])
            ->where('rule_type', $attributes['rule_type'])
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();

        if ($exists) {
            throw $this->duplicate();
        }
    }

    /**
     * @param  callable(): IntercompanyEliminationRule  $callback
     */
    private function persist(callable $callback): IntercompanyEliminationRule
    {
        try {
            return $callback();
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicate();
        }
    }

    private function duplicate(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'intercompany.elimination_rule_duplicate', 'intercompany.elimination_rule_duplicate');
    }
}

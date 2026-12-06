<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;
use App\Services\Assistant\Tools\Concerns\ResolvesAssistantBranchScope;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Basis tool daftar yang dibatasi cabang (mis. aset, PO): skema argumen baku,
 * cakupan cabang strict, clamp limit, escape LIKE, filter persis, dan pembungkus
 * hasil daftar. Subclass hanya mengisi metadata, filter, dan proyeksi kolom.
 */
abstract class AbstractBranchListTool extends AbstractAssistantTool
{
    use ResolvesAssistantBranchScope;

    protected const DEFAULT_LIMIT = 20;

    protected const MAX_LIMIT = 50;

    public function scopeMode(): string
    {
        return 'branch';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => array_merge($this->filterProperties(), [
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => self::MAX_LIMIT,
                    'default' => self::DEFAULT_LIMIT,
                    'description' => 'Maximum number of rows to return (1-50, default 20).',
                ],
            ]),
        ];
    }

    /**
     * Properti skema khusus tool (tanpa limit, yang ditambahkan basis).
     *
     * @return array<string, array<string, mixed>>
     */
    abstract protected function filterProperties(): array;

    /**
     * Cabang efektif: null = semua cabang (view_all_branches), int = cabang yang diizinkan.
     */
    protected function resolveBranch(User $user, array $args): ?int
    {
        $this->assertPositiveBranchId($args);

        return $this->resolveStrictBranch($user, isset($args['branch_id']) ? (int) $args['branch_id'] : null);
    }

    protected function clampLimit(array $args): int
    {
        return min(max((int) ($args['limit'] ?? self::DEFAULT_LIMIT), 1), self::MAX_LIMIT);
    }

    protected function searchTerm(array $args): string
    {
        return isset($args['search']) ? trim((string) $args['search']) : '';
    }

    /**
     * Pola LIKE dengan karakter wildcard di input di-escape.
     */
    protected function likePattern(string $term): string
    {
        return '%' . addcslashes($term, '%_\\') . '%';
    }

    /**
     * Filter kesamaan persis untuk kolom yang juga nama argumen. Nilai kosong diabaikan.
     *
     * @param  list<string>  $columns
     */
    protected function applyExactFilters(Builder $query, array $args, array $columns): void
    {
        foreach ($columns as $column) {
            if (isset($args[$column]) && $args[$column] !== '') {
                $query->where($column, (string) $args[$column]);
            }
        }
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  Closure(TModel): array<string, mixed>  $project
     * @return list<array<string, mixed>>
     */
    protected function collectRows(Builder $query, int $limit, Closure $project): array
    {
        return $query
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->map($project)
            ->values()
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    protected function listResult(string $key, array $rows, array $args): ToolInvocationResult
    {
        return new ToolInvocationResult(
            data: [$key => $rows],
            rowCount: count($rows),
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }
}

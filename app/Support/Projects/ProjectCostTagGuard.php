<?php

namespace App\Support\Projects;

use App\Models\JournalEntry;
use App\Models\Project;
use App\Models\ProjectTask;
use Illuminate\Validation\ValidationException;

/**
 * Validasi penandaan biaya proyek pada baris dokumen/jurnal (T4C-PR3a, #1105).
 *
 * Aturan (fail-closed, 422):
 * - `project_task_id` terisi wajib disertai `project_id`;
 * - proyek harus ada, satu perusahaan dengan dokumen/jurnal, dan (bila `$allowedBranchId` diberikan)
 *   satu cabang, serta belum `cancelled`/`completed` (kecuali jalur pembalikan PHP-only);
 * - tugas wajib milik proyek yang sama.
 *
 * Semua penolakan proyek memakai kode seragam `project_cost.project_invalid` (tanpa oracle keberadaan
 * lintas perusahaan/cabang). Perusahaan proyek = `projects.company_id` ?? `branches.company_id`; fallback
 * ke perusahaan default hanya bila keduanya kosong.
 *
 * Baris tanpa tag diabaikan sepenuhnya sehingga dokumen lama tetap berperilaku sama.
 */
final class ProjectCostTagGuard
{
    /** @var list<string> */
    private const CLOSED_STATUSES = ['cancelled', 'completed'];

    /**
     * @param  array<int|string, mixed>  $lines  baris mentah (key `project_id`/`project_task_id` opsional)
     * @param  string  $attribute  awalan atribut galat, mis. `lines` atau `items`
     * @param  int|null  $allowedBranchId  bila terisi, proyek wajib berada di cabang ini
     * @param  bool  $allowClosedProjects  hanya jalur pembalikan PHP-only (bukan dari payload API) yang boleh true
     *
     * @throws ValidationException
     */
    public static function assertLines(
        array $lines,
        ?int $companyId,
        string $attribute,
        ?int $allowedBranchId = null,
        bool $allowClosedProjects = false,
    ): void {
        $tags = [];

        foreach (array_values($lines) as $index => $line) {
            if (! is_array($line)) {
                continue;
            }

            $projectId = self::positiveInt($line['project_id'] ?? null);
            $taskId = self::positiveInt($line['project_task_id'] ?? null);

            // Nilai yang diisi tetapi cacat (bukan bilangan bulat positif) ditolak, bukan dianggap tanpa tag.
            if (self::isPresent($line['project_id'] ?? null) && $projectId === null) {
                self::fail("{$attribute}.{$index}.project_id", 'project_cost.project_invalid');
            }

            if (self::isPresent($line['project_task_id'] ?? null) && $taskId === null) {
                self::fail("{$attribute}.{$index}.project_task_id", 'project_cost.task_project_mismatch');
            }

            if ($projectId !== null || $taskId !== null) {
                $tags[$index] = [$projectId, $taskId];
            }
        }

        if ($tags === []) {
            return;
        }

        $projectIds = array_values(array_unique(array_filter(array_column($tags, 0))));
        $taskIds = array_values(array_unique(array_filter(array_column($tags, 1))));

        $projects = [];

        foreach (Project::query()->select(['id', 'company_id', 'branch_id', 'status'])->with('branch:id,company_id')->whereIn('id', $projectIds)->get() as $found) {
            $projects[(int) $found->id] = $found;
        }

        /** @var array<int, int> $taskProjects */
        $taskProjects = ProjectTask::query()->whereIn('id', $taskIds)->pluck('project_id', 'id')->all();

        $expectedCompanyId = $companyId ?? JournalEntry::defaultCompanyId();
        $defaultCompanyId = null;

        foreach ($tags as $index => [$projectId, $taskId]) {
            if ($projectId === null) {
                self::fail("{$attribute}.{$index}.project_id", 'project_cost.project_required_for_task');
            }

            $project = $projects[$projectId] ?? null;

            if ($project === null) {
                self::fail("{$attribute}.{$index}.project_id", 'project_cost.project_invalid');
            }

            $projectCompany = $project->company_id ?? $project->branch?->company_id ?? ($defaultCompanyId ??= JournalEntry::defaultCompanyId());

            $invalid = ($expectedCompanyId !== null && (int) $projectCompany !== $expectedCompanyId)
                || ($allowedBranchId !== null && (int) $project->branch_id !== $allowedBranchId)
                || (! $allowClosedProjects && in_array($project->status, self::CLOSED_STATUSES, true));

            if ($invalid) {
                self::fail("{$attribute}.{$index}.project_id", 'project_cost.project_invalid');
            }

            if ($taskId !== null && (int) ($taskProjects[$taskId] ?? 0) !== $projectId) {
                self::fail("{$attribute}.{$index}.project_task_id", 'project_cost.task_project_mismatch');
            }
        }
    }

    private static function isPresent(mixed $value): bool
    {
        return $value !== null && $value !== '';
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        return is_string($value) && preg_match('/\A[1-9]\d{0,17}\z/', $value) === 1 ? (int) $value : null;
    }

    /**
     * @throws ValidationException
     */
    private static function fail(string $attribute, string $translationKey): never
    {
        throw ValidationException::withMessages([$attribute => [__($translationKey)]]);
    }
}

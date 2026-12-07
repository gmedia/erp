<?php

namespace App\Actions\Projects;

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Models\Branch;
use App\Models\Project;
use App\Support\Database\TransactionRetrier;
use App\Support\Projects\ProjectRuleSet;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Menyimpan proyek (create/update) dalam satu transaksi (T4C-PR1, #1073).
 *
 * - Create: nomor `PRJ-YYYY-NNNN`, status default draft, `company_id` mengikuti cabang.
 * - Lampiran: token chunk upload dipromosikan di dalam transaksi bisnis yang sama.
 * - Kolom NOT NULL ber-default tidak pernah menerima `null` eksplisit.
 */
class SaveProjectAction
{
    /** @var list<string> */
    private const NOT_NULL_DEFAULTED = ['contract_value', 'budget_amount', 'status'];

    public function __construct(
        private readonly GenerateProjectNumberAction $numbers,
        private readonly PromoteChunkedUploadAction $promoteUpload,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function create(array $validated): Project
    {
        return TransactionRetrier::run(function () use ($validated): Project {
            $data = $this->prepare($validated);
            $branchId = (int) $data['branch_id'];
            $companyId = Branch::query()->whereKey($branchId)->value('company_id');

            $project = Project::query()->create([
                ...$data,
                'company_id' => $companyId,
                'project_number' => $this->numbers->execute($branchId, Carbon::now(), $companyId === null ? null : (int) $companyId),
                'status' => $data['status'] ?? Project::STATUS_DRAFT,
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);

            // Muat ulang agar kolom default DB (contract_value, budget_amount) ikut terisi pada respons.
            return $project->refresh()->load(Project::RESOURCE_RELATIONS);
        }, 'concurrency.conflict');
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function update(Project $project, array $validated): Project
    {
        return TransactionRetrier::run(function () use ($project, $validated): Project {
            $data = $this->prepare($validated);
            unset($data['branch_id']);

            $oldAttachment = $project->attachment_path;
            $project->update([...$data, 'updated_by' => Auth::id()]);

            $newAttachment = $data['attachment_path'] ?? null;

            if (is_string($oldAttachment) && $oldAttachment !== '' && is_string($newAttachment) && $newAttachment !== $oldAttachment) {
                DB::afterCommit(fn () => Storage::disk(PromoteChunkedUploadAction::diskFor('project_attachment'))->delete($oldAttachment));
            }

            return $project->refresh()->load(Project::RESOURCE_RELATIONS);
        }, 'concurrency.conflict');
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function prepare(array $validated): array
    {
        $uploadId = $validated['attachment_upload_id'] ?? null;
        unset($validated['attachment_upload_id']);

        $validated = ProjectRuleSet::dropNulls($validated, self::NOT_NULL_DEFAULTED);

        if (is_string($uploadId) && $uploadId !== '') {
            $validated['attachment_path'] = $this->promoteUpload->execute($uploadId, 'project_attachment');
        }

        return $validated;
    }
}

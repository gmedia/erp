<?php

namespace App\Actions\Crm;

use App\Actions\EntityStates\ExecuteTransitionAction;
use App\Exceptions\ApiErrorException;
use App\Models\CrmOpportunity;
use App\Models\PipelineEntityState;
use App\Models\PipelineTransition;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;

/**
 * Pindah tahap peluang CRM (T2C-PR3, #1009).
 *
 * Satu transaksi di bawah kunci baris opportunity. Bila peluang sudah punya state pipeline
 * `crm_opportunity_lifecycle`, transisi dijalankan lewat ExecuteTransitionAction agar riwayat
 * `pipeline_state_logs` ikut tercatat. Tanpa seeder pipeline, kolom `stage` tetap diperbarui.
 */
class TransitionCrmOpportunityStageAction
{
    public function __construct(
        private readonly ExecuteTransitionAction $executeTransition,
    ) {}

    /**
     * @param  int|null  $probability  Probabilitas eksplisit untuk tahap non-final (opsional).
     * @param  bool  $enforcePipelinePermission  false hanya bila pemanggil sudah mengotorisasi
     *                                           perpindahan tahap lewat izin rutenya sendiri.
     */
    public function execute(
        CrmOpportunity $opportunity,
        string $toStage,
        ?string $lostReason = null,
        ?string $comment = null,
        ?int $probability = null,
        bool $enforcePipelinePermission = true,
    ): CrmOpportunity {
        return TransactionRetrier::run(function () use ($opportunity, $toStage, $lostReason, $comment, $probability, $enforcePipelinePermission): CrmOpportunity {
            /** @var CrmOpportunity $locked */
            $locked = CrmOpportunity::query()->whereKey($opportunity->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== CrmOpportunity::STATUS_OPEN) {
                throw ApiErrorException::translated(422, 'crm.opportunity_closed', 'crm.opportunity_closed');
            }

            $this->guardTransition($locked->stage, $toStage);

            $reason = $toStage === CrmOpportunity::STAGE_LOST ? $this->resolveLostReason($lostReason, $comment) : null;

            // Riwayat pipeline selalu membawa alasan kalah bila komentar kosong (tidak NULL).
            $pipelineComment = $toStage === CrmOpportunity::STAGE_LOST
                ? ($comment !== null && trim($comment) !== '' ? trim($comment) : $reason)
                : $comment;

            $this->runPipelineTransition($locked, $toStage, $pipelineComment, $enforcePipelinePermission);

            $locked->forceFill($this->attributesFor($toStage, $reason, $probability))->save();

            return $locked->refresh();
        }, 'concurrency.conflict');
    }

    private function guardTransition(string $fromStage, string $toStage): void
    {
        $allowed = CrmOpportunity::TRANSITIONS[$fromStage] ?? [];

        if (! in_array($toStage, $allowed, true)) {
            throw ApiErrorException::translated(422, 'crm.opportunity_invalid_transition', 'crm.opportunity_invalid_transition');
        }
    }

    private function resolveLostReason(?string $lostReason, ?string $comment): string
    {
        $reason = trim((string) ($lostReason ?? $comment ?? ''));

        if ($reason === '') {
            throw ApiErrorException::translated(422, 'crm.opportunity_lost_reason_required', 'crm.opportunity_lost_reason_required');
        }

        return mb_substr($reason, 0, 255);
    }

    private function runPipelineTransition(CrmOpportunity $opportunity, string $toStage, ?string $comment, bool $checkPermission): void
    {
        /** @var PipelineEntityState|null $entityState */
        $entityState = $opportunity->pipelineEntityState()->first();

        if ($entityState === null) {
            return;
        }

        /** @var PipelineTransition|null $transition */
        $transition = PipelineTransition::query()
            ->where('pipeline_id', $entityState->pipeline_id)
            ->where('from_state_id', $entityState->current_state_id)
            ->whereHas('toState', fn ($q) => $q->where('code', $toStage))
            ->first();

        if ($transition === null) {
            return;
        }

        $this->executeTransition->execute(
            $entityState,
            $transition,
            $opportunity,
            $comment,
            checkPermission: $checkPermission,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function attributesFor(string $toStage, ?string $reason, ?int $probability): array
    {
        $isWon = $toStage === CrmOpportunity::STAGE_WON;
        $isLost = $toStage === CrmOpportunity::STAGE_LOST;
        $isFinal = $isWon || $isLost;

        return [
            'stage' => $toStage,
            'probability' => $isFinal || $probability === null
                ? CrmOpportunity::STAGE_PROBABILITIES[$toStage]
                : $probability,
            'status' => match (true) {
                $isWon => CrmOpportunity::STATUS_WON,
                $isLost => CrmOpportunity::STATUS_LOST,
                default => CrmOpportunity::STATUS_OPEN,
            },
            'closed_at' => $isFinal ? Carbon::now() : null,
            'lost_reason' => $isLost ? $reason : null,
        ];
    }
}

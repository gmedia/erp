<?php

namespace App\Actions\Projects;

use App\Models\CustomerInvoice;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Support\Database\TransactionRetrier;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * Mengembalikan milestone proyek ke `achieved` saat faktur draf yang menagihnya dihapus atau dibatalkan (#2032).
 *
 * Milestone di faktur yang sudah dikirim tidak pernah dilepas. Status faktur dibaca setelah faktur terkunci, supaya
 * faktur yang baru saja dikirim tidak dianggap draf.
 *
 * Urutan kunci sama dengan BillProjectAction: projects, project_milestones, lalu faktur.
 */
class ReleaseProjectMilestonesFromInvoiceAction
{
    /** @var list<string|null> null = faktur sudah dihapus */
    private const INACTIVE_INVOICE_STATUSES = [null, 'cancelled', 'void'];

    /**
     * @param  Closure(): void  $change  Perubahan faktur; dijalankan di dalam transaksi setelah milestone terkunci.
     */
    public function execute(CustomerInvoice $invoice, Closure $change): void
    {
        TransactionRetrier::run(function () use ($invoice, $change): void {
            $milestones = $this->lockBilledMilestones($invoice);

            if ($milestones->isEmpty()) {
                $change();

                return;
            }

            $wasDraft = $this->lockedStatus($invoice) === 'draft';

            $change();

            if ($wasDraft && in_array($this->lockedStatus($invoice), self::INACTIVE_INVOICE_STATUSES, true)) {
                $this->release($milestones);
            }
        }, 'concurrency.conflict');
    }

    /**
     * @return EloquentCollection<int, ProjectMilestone>
     */
    private function lockBilledMilestones(CustomerInvoice $invoice): EloquentCollection
    {
        $billed = ProjectMilestone::query()
            ->where('customer_invoice_id', $invoice->getKey())
            ->where('status', ProjectMilestone::STATUS_BILLED);

        $projectIds = (clone $billed)->distinct()->orderBy('project_id')->pluck('project_id');

        if ($projectIds->isEmpty()) {
            return new EloquentCollection;
        }

        Project::query()->whereKey($projectIds)->orderBy('id')->lockForUpdate()->get(['id']);

        return $billed->orderBy('id')->lockForUpdate()->get();
    }

    private function lockedStatus(CustomerInvoice $invoice): ?string
    {
        return CustomerInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->value('status');
    }

    /**
     * Disimpan per model, bukan UPDATE massal, supaya pelepasan tercatat di log audit.
     *
     * @param  EloquentCollection<int, ProjectMilestone>  $milestones
     */
    private function release(EloquentCollection $milestones): void
    {
        foreach ($milestones as $milestone) {
            $milestone->forceFill([
                'customer_invoice_id' => null,
                'status' => ProjectMilestone::STATUS_ACHIEVED,
            ])->save();
        }
    }
}

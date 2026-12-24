<?php

namespace App\Actions\Projects;

use App\Models\CustomerInvoice;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\ProjectTimesheetEntry;
use App\Support\Database\TransactionRetrier;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;

/**
 * Melepas yang ditagih faktur proyek saat faktur drafnya dihapus atau dibatalkan, supaya bisa ditagih lagi:
 * milestone kembali ke `achieved` (#2032) dan jam timesheet T&M tidak lagi tertaut ke faktur (#2059).
 *
 * Milestone dan jam di faktur yang sudah dikirim tidak pernah dilepas. Status faktur dibaca setelah faktur terkunci,
 * supaya faktur yang baru saja dikirim tidak dianggap draf.
 *
 * Urutan kunci sama dengan BillProjectAction: projects, project_milestones atau project_timesheet_entries, lalu faktur.
 */
class ReleaseProjectBillingFromInvoiceAction
{
    /** @var list<string|null> null = faktur sudah dihapus */
    private const INACTIVE_INVOICE_STATUSES = [null, 'cancelled', 'void'];

    /**
     * @param  Closure(): void  $change  Perubahan faktur; dijalankan di dalam transaksi setelah milestone dan jam terkunci.
     */
    public function execute(CustomerInvoice $invoice, Closure $change): void
    {
        TransactionRetrier::run(function () use ($invoice, $change): void {
            $milestones = $this->lockBilled(ProjectMilestone::query()
                ->where('customer_invoice_id', $invoice->getKey())
                ->where('status', ProjectMilestone::STATUS_BILLED));
            $entries = $this->lockBilled(ProjectTimesheetEntry::query()
                ->where('customer_invoice_id', $invoice->getKey()));

            if ($milestones->isEmpty() && $entries->isEmpty()) {
                $change();

                return;
            }

            $wasDraft = $this->lockedStatus($invoice) === 'draft';

            $change();

            if ($wasDraft && in_array($this->lockedStatus($invoice), self::INACTIVE_INVOICE_STATUSES, true)) {
                $this->releaseMilestones($milestones);
                $this->releaseEntries($entries);
            }
        }, 'concurrency.conflict');
    }

    /**
     * Tanpa baris tertagih tidak ada yang dikunci, supaya faktur biasa tidak ikut mengunci tabel proyek.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $billed
     * @return EloquentCollection<int, TModel>
     */
    private function lockBilled(Builder $billed): EloquentCollection
    {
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
    private function releaseMilestones(EloquentCollection $milestones): void
    {
        foreach ($milestones as $milestone) {
            $milestone->forceFill([
                'customer_invoice_id' => null,
                'status' => ProjectMilestone::STATUS_ACHIEVED,
            ])->save();
        }
    }

    /**
     * UPDATE massal seperti BillProjectAction: baris jam tidak punya log audit. Bila faktur dihapus, foreign key sudah
     * mengosongkan tautannya.
     *
     * @param  EloquentCollection<int, ProjectTimesheetEntry>  $entries
     */
    private function releaseEntries(EloquentCollection $entries): void
    {
        ProjectTimesheetEntry::query()->whereKey($entries->modelKeys())->update(['customer_invoice_id' => null]);
    }
}

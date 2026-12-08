<?php

namespace App\Http\Controllers\Projects;

use App\Actions\Projects\BillProjectAction;
use App\Http\Controllers\Concerns\ScopesProjectChildren;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\BillProjectRequest;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\ProjectTimesheet;
use App\Models\ProjectTimesheetEntry;
use App\Services\Projects\ProjectContractPositionService;
use App\Support\Projects\ProjectRuleSet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Penagihan proyek T&M / milestone (T4C-PR3b, #1113). Cakupan cabang di perusahaan aktif diperiksa SEBELUM
 * validasi body dan seragam 404 (tanpa oracle lintas cabang/perusahaan). Rute memakai ULID.
 */
class ProjectBillingController extends Controller
{
    use ScopesProjectChildren;

    public function __construct(
        private readonly BillProjectAction $bill,
        private readonly ProjectContractPositionService $positions,
    ) {}

    public function bill(Request $request, Project $project): JsonResponse
    {
        $this->ensureBranchInCompanyScope($request, $project->branch_id);

        $validated = $request->validate(BillProjectRequest::rulesFor($project->resolvedCompanyId()));
        ProjectRuleSet::assertOrdered($validated['date_from'] ?? null, $validated['date_to'] ?? null, 'date_to');

        $invoice = $this->bill->execute($project, $validated, $request->user()?->id);

        return response()->json(['data' => $this->present($invoice, $project)], 201);
    }

    /**
     * Item yang layak ditagih untuk wizard penagihan (T4C-PR6, #1120). Mode mengikuti jenis penagihan proyek:
     * `time_and_material` menagih jam kerja timesheet disetujui; selain itu menagih milestone `achieved`.
     * Syarat layak identik dengan BillProjectAction sehingga daftar tidak menawarkan baris yang akan ditolak.
     */
    public function billableItems(Request $request, Project $project): JsonResponse
    {
        $this->ensureBranchInCompanyScope($request, $project->branch_id);

        $isTimeAndMaterial = $project->billing_type === 'time_and_material';

        return response()->json(['data' => [
            'mode' => $isTimeAndMaterial ? 'time_and_material' : 'milestone',
            'billable' => $project->billing_type !== 'internal' && $project->status !== 'cancelled' && $project->customer_id !== null,
            'entries' => $isTimeAndMaterial ? $this->billableEntries($project) : [],
            'milestones' => $isTimeAndMaterial ? [] : $this->billableMilestones($project),
        ]]);
    }

    public function position(Request $request, Project $project): JsonResponse
    {
        $this->ensureBranchInCompanyScope($request, $project->branch_id);

        $billed = $this->positions->cumulativeBilled((int) $project->id);
        $recognized = $this->positions->cumulativeRecognized((int) $project->id);
        $balances = $this->positions->balances((int) $project->id);

        return response()->json(['data' => [
            'project_id' => $project->id,
            'ulid' => $project->ulid,
            'contract_value' => bcadd((string) $project->contract_value, '0', 2),
            'cumulative_billed' => $billed,
            'cumulative_recognized_revenue' => $recognized,
            'unbilled_revenue' => $balances['unbilled'],
            'deferred_revenue' => $balances['deferred'],
        ]]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function billableEntries(Project $project): array
    {
        return ProjectTimesheetEntry::query()
            ->with(['timesheet.employee:id,name', 'task:id,code,name'])
            ->where('project_id', $project->id)
            ->where('is_billable', true)
            ->whereNull('customer_invoice_id')
            ->where('billable_amount', '>', 0)
            ->whereHas('timesheet', fn ($query) => $query->where('status', ProjectTimesheet::STATUS_APPROVED))
            ->orderBy('work_date')
            ->orderBy('id')
            ->limit(500)
            ->get()
            ->map(fn (ProjectTimesheetEntry $entry): array => [
                'id' => $entry->id,
                'work_date' => $entry->work_date->toDateString(),
                'timesheet_number' => $entry->timesheet?->timesheet_number,
                'employee_name' => $entry->timesheet?->employee?->name,
                'task_name' => $entry->task?->name,
                'hours' => (string) $entry->hours,
                'hourly_bill_rate' => (string) $entry->hourly_bill_rate,
                'billable_amount' => (string) $entry->billable_amount,
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function billableMilestones(Project $project): array
    {
        return ProjectMilestone::query()
            ->where('project_id', $project->id)
            ->where('status', 'achieved')
            ->whereNull('customer_invoice_id')
            ->where('amount', '>', 0)
            ->orderBy('sequence')
            ->get()
            ->map(fn (ProjectMilestone $milestone): array => [
                'id' => $milestone->id,
                'sequence' => $milestone->sequence,
                'name' => $milestone->name,
                'due_date' => $milestone->due_date?->toDateString(),
                'amount' => bcadd((string) $milestone->amount, '0', 2),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(CustomerInvoice $invoice, Project $project): array
    {
        return [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'project_id' => $project->id,
            'project_ulid' => $project->ulid,
            'customer_id' => $invoice->customer_id,
            'branch_id' => $invoice->branch_id,
            'invoice_date' => $invoice->invoice_date->toDateString(),
            'due_date' => $invoice->due_date->toDateString(),
            'status' => $invoice->status,
            'subtotal' => (string) $invoice->subtotal,
            'tax_amount' => (string) $invoice->tax_amount,
            'grand_total' => (string) $invoice->grand_total,
            'amount_due' => (string) $invoice->amount_due,
            'items' => $invoice->items->map(fn (CustomerInvoiceItem $item): array => [
                'account_id' => $item->account_id,
                'description' => $item->description,
                'quantity' => (string) $item->quantity,
                'unit_price' => (string) $item->unit_price,
                'tax_percent' => (string) $item->tax_percent,
                'line_total' => (string) $item->line_total,
            ])->values()->all(),
        ];
    }
}

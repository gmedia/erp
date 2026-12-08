<?php

namespace App\Http\Controllers\Projects;

use App\Actions\Projects\BillProjectAction;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\ScopesProjectChildren;
use App\Http\Controllers\Controller;
use App\Http\Requests\Projects\BillProjectRequest;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\Project;
use App\Services\Projects\ProjectContractPositionService;
use App\Support\Projects\ProjectRuleSet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Penagihan proyek T&M / milestone (T4C-PR3b, #1113). Cakupan cabang (404) dan perusahaan (403) diperiksa
 * SEBELUM validasi body, sehingga tidak ada oracle lintas cabang/perusahaan. Rute memakai ULID.
 */
class ProjectBillingController extends Controller
{
    use ResolvesCompanyScope;
    use ScopesProjectChildren;

    public function __construct(
        private readonly BillProjectAction $bill,
        private readonly ProjectContractPositionService $positions,
    ) {}

    public function bill(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProjectScope($request, $project);

        $validated = $request->validate(BillProjectRequest::rulesFor());
        ProjectRuleSet::assertOrdered($validated['date_from'] ?? null, $validated['date_to'] ?? null, 'date_to');

        $invoice = $this->bill->execute($project, $validated, $request->user()?->id);

        return response()->json(['data' => $this->present($invoice, $project)], 201);
    }

    public function position(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProjectScope($request, $project);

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
     * Cabang (404) lalu perusahaan (403), keduanya sebelum validasi.
     */
    private function authorizeProjectScope(Request $request, Project $project): void
    {
        $this->authorizeProject($project);
        $this->abortUnlessCompanyInScope($request, $project->company_id !== null ? (int) $project->company_id : null);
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

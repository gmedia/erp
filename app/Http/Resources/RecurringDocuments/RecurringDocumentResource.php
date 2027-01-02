<?php

namespace App\Http\Resources\RecurringDocuments;

use App\Models\Account;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\RecurringDocument;
use App\Models\RecurringDocumentLine;
use App\Models\Supplier;
use App\Models\TaxRule;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property RecurringDocument $resource
 */
class RecurringDocumentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $document = $this->resource;
        $branch = $document->relationLoaded('branch') ? $document->branch : null;
        $customer = $document->relationLoaded('customer') ? $document->customer : null;
        $supplier = $document->relationLoaded('supplier') ? $document->supplier : null;
        $creator = $document->relationLoaded('creator') ? $document->creator : null;
        $updater = $document->relationLoaded('updater') ? $document->updater : null;
        $linesLoaded = $document->relationLoaded('lines');

        return [
            'id' => $document->id,
            'ulid' => $document->ulid,
            'company_id' => $document->company_id,
            'branch_id' => $document->branch_id,
            'branch' => $branch instanceof Branch ? [
                'id' => $branch->id,
                'name' => $branch->name,
            ] : null,
            'document_type' => $document->document_type,
            'code' => $document->code,
            'name' => $document->name,
            'customer_id' => $document->customer_id,
            'customer' => $customer instanceof Customer ? [
                'id' => $customer->id,
                'ulid' => $customer->ulid,
                'name' => $customer->name,
            ] : null,
            'supplier_id' => $document->supplier_id,
            'supplier' => $supplier instanceof Supplier ? [
                'id' => $supplier->id,
                'ulid' => $supplier->ulid,
                'name' => $supplier->name,
            ] : null,
            'currency' => $document->currency,
            'exchange_rate' => $document->exchange_rate !== null ? (string) $document->exchange_rate : null,
            'payment_term_days' => $document->payment_term_days,
            'frequency' => $document->frequency,
            'interval_count' => $document->interval_count,
            'start_date' => $document->start_date->toDateString(),
            'end_date' => $document->end_date?->toDateString(),
            'next_run_date' => $document->next_run_date->toDateString(),
            'last_run_at' => $document->last_run_at?->toIso8601String(),
            'max_occurrences' => $document->max_occurrences,
            'run_count' => $document->run_count,
            'generation_mode' => $document->generation_mode,
            'status' => $document->status,
            'notes' => $document->notes,
            'created_by' => $document->created_by !== null ? [
                'id' => $document->created_by,
                'name' => $creator instanceof User ? $creator->name : null,
            ] : null,
            'updated_by' => $document->updated_by !== null ? [
                'id' => $document->updated_by,
                'name' => $updater instanceof User ? $updater->name : null,
            ] : null,
            'lines' => $linesLoaded
                ? $document->lines->map(fn (RecurringDocumentLine $line): array => $this->lineData($line))->values()->all()
                : [],
            'lines_count' => $document->lines_count ?? ($linesLoaded ? $document->lines->count() : null),
            'runs_count' => $document->runs_count ?? ($document->relationLoaded('runs') ? $document->runs->count() : null),
            'created_at' => $document->created_at?->toIso8601String(),
            'updated_at' => $document->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function lineData(RecurringDocumentLine $line): array
    {
        $product = $line->relationLoaded('product') ? $line->product : null;
        $account = $line->relationLoaded('account') ? $line->account : null;
        $unit = $line->relationLoaded('unit') ? $line->unit : null;
        $taxRule = $line->relationLoaded('taxRule') ? $line->taxRule : null;

        return [
            'id' => $line->id,
            'line_order' => $line->line_order,
            'product_id' => $line->product_id,
            'product' => $product instanceof Product ? [
                'id' => $product->id,
                'ulid' => $product->ulid,
                'code' => $product->code,
                'name' => $product->name,
            ] : null,
            'account_id' => $line->account_id,
            'account' => $account instanceof Account ? [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
            ] : null,
            'unit_id' => $line->unit_id,
            'unit' => $unit instanceof Unit ? [
                'id' => $unit->id,
                'name' => $unit->name,
                'symbol' => $unit->symbol,
            ] : null,
            'description' => $line->description,
            'quantity' => (string) $line->quantity,
            'unit_price' => (string) $line->unit_price,
            'discount_percent' => (string) $line->discount_percent,
            'tax_rule_id' => $line->tax_rule_id,
            'tax_rule' => $taxRule instanceof TaxRule ? [
                'id' => $taxRule->id,
                'ulid' => $taxRule->ulid,
                'code' => $taxRule->code,
                'name' => $taxRule->name,
                'rate_percent' => (string) $taxRule->rate_percent,
                'dpp_multiplier' => (string) $taxRule->dpp_multiplier,
                'tax_type' => $taxRule->tax_type,
            ] : null,
            'tax_percent' => (string) $line->tax_percent,
            'notes' => $line->notes,
        ];
    }
}

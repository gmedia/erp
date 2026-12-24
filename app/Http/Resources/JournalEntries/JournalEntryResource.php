<?php

namespace App\Http\Resources\JournalEntries;

use App\Models\JournalEntry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property JournalEntry $resource */
/**
 * @mixin JournalEntry
 */
class JournalEntryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'entry_number' => $this->resource->entry_number,
            'entry_date' => $this->resource->entry_date->format('Y-m-d'),
            'reference' => $this->resource->reference,
            'description' => $this->resource->description,
            'status' => $this->resource->status,
            'fiscal_year' => [
                'id' => $this->resource->fiscal_year_id,
                'name' => $this->resource->fiscalYear?->name,
            ],
            'branch' => $this->resource->branch_id === null ? null : [
                'id' => $this->resource->branch_id,
                'name' => $this->resource->branch?->name,
            ],
            'lines' => $this->resource->lines->map(fn ($line) => [
                'id' => $line->id,
                'account_id' => $line->account_id,
                'account_name' => $line->account?->name,
                'account_code' => $line->account?->code,
                'department_id' => $line->department_id,
                'department_name' => $line->department?->name,
                'project_id' => $line->project_id,
                'project_task_id' => $line->project_task_id,
                'debit' => (float) $line->debit,
                'credit' => (float) $line->credit,
                'memo' => $line->memo,
            ]),
            'total_debit' => $this->resource->total_debit,
            'total_credit' => $this->resource->total_credit,
            ...$this->resource->attachmentSummary(),
            // Hanya di rincian: daftar tidak memuat relasinya.
            'can_be_reversed' => $this->when(
                $this->resource->relationLoaded('reversal'),
                fn (): bool => $this->resource->isReversible(),
            ),
            'reversed_by' => $this->whenLoaded('reversal', fn (): ?array => $this->link($this->resource->reversal)),
            'reverses' => $this->whenLoaded('source', fn (): ?array => $this->link($this->resource->source)),
            'created_by' => [
                'id' => $this->resource->created_by,
                'name' => $this->resource->createdBy?->name,
            ],
            'created_at' => $this->resource->created_at->toIso8601String(),
            'updated_at' => $this->resource->updated_at->toIso8601String(),
        ];
    }

    /**
     * @return array{id: int, ulid: string, entry_number: string, entry_date: string}|null
     */
    private function link(?Model $entry): ?array
    {
        return $entry instanceof JournalEntry ? [
            'id' => $entry->id,
            'ulid' => $entry->ulid,
            'entry_number' => $entry->entry_number,
            'entry_date' => $entry->entry_date->format('Y-m-d'),
        ] : null;
    }
}

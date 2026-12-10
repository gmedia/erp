<?php

declare(strict_types=1);

namespace App\Http\Resources\Pos;

use App\Models\Branch;
use App\Models\PosShift;
use App\Models\PosTerminal;
use App\Models\User;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Bentuk JSON shift POS bersama antara endpoint kasir V1 dan back-office (T6C-POS-PR12, #1268).
 * Back-office menambahkan label relasi cabang/terminal/kasir di atas payload dasar.
 *
 * @property PosShift $resource
 */
class PosShiftResource extends JsonResource
{
    public function __construct(
        PosShift $resource,
        private readonly bool $withBackofficeRelations = false,
    ) {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        if ($this->withBackofficeRelations) {
            $this->resource->loadMissing(['branch:id,name', 'posTerminal:id,code,name', 'cashier:id,name']);
        }

        $data = [
            'id' => (int) $this->resource->id,
            'ulid' => $this->resource->ulid,
            'company_id' => (int) $this->resource->company_id,
            'branch_id' => (int) $this->resource->branch_id,
            'warehouse_id' => (int) $this->resource->warehouse_id,
            'pos_terminal_id' => (int) $this->resource->pos_terminal_id,
            'shift_number' => $this->resource->shift_number,
            'cashier_user_id' => (int) $this->resource->cashier_user_id,
            'closed_by_user_id' => $this->resource->closed_by_user_id !== null
                ? (int) $this->resource->closed_by_user_id
                : null,
            'approved_variance_by_user_id' => $this->resource->approved_variance_by_user_id !== null
                ? (int) $this->resource->approved_variance_by_user_id
                : null,
            'status' => $this->resource->status,
            'opened_at' => $this->resource->opened_at->toIso8601String(),
            'closed_at' => $this->resource->closed_at?->toIso8601String(),
            'opening_cash_amount' => bcadd((string) $this->resource->opening_cash_amount, '0', 2),
            'expected_cash_amount' => bcadd((string) $this->resource->expected_cash_amount, '0', 2),
            'counted_cash_amount' => $this->resource->counted_cash_amount !== null
                ? bcadd((string) $this->resource->counted_cash_amount, '0', 2)
                : null,
            'cash_variance_amount' => bcadd((string) $this->resource->cash_variance_amount, '0', 2),
            'closing_journal_entry_id' => $this->resource->closing_journal_entry_id !== null
                ? (int) $this->resource->closing_journal_entry_id
                : null,
            'notes' => $this->resource->notes,
        ];

        if ($this->withBackofficeRelations) {
            /** @var Branch|null $branch */
            $branch = $this->resource->branch;
            /** @var PosTerminal|null $posTerminal */
            $posTerminal = $this->resource->posTerminal;
            /** @var User|null $cashier */
            $cashier = $this->resource->cashier;

            $data['branch_name'] = $branch?->name;
            $data['terminal_code'] = $posTerminal?->code;
            $data['terminal_name'] = $posTerminal?->name;
            $data['cashier_name'] = $cashier?->name;
        }

        return $data;
    }
}

<?php

namespace App\Http\Resources\Intercompany;

use App\Models\IntercompanyAutoDocRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Aturan pairing dokumen otomatis antar perusahaan (#2310). Pemanggil WAJIB eager-load
 * {@see IntercompanyAutoDocRule::RESOURCE_RELATIONS}.
 *
 * @property IntercompanyAutoDocRule $resource
 *
 * @mixin IntercompanyAutoDocRule
 */
class IntercompanyAutoDocRuleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $rule = $this->resource;

        return [
            'id' => $rule->id,
            'ulid' => $rule->ulid,
            'buyer_company_id' => $rule->buyer_company_id,
            'seller_company_id' => $rule->seller_company_id,
            'buyer_company' => $rule->buyerCompany?->only(['id', 'ulid', 'code', 'name']),
            'seller_company' => $rule->sellerCompany?->only(['id', 'ulid', 'code', 'name']),
            'buyer_branch_id' => $rule->buyer_branch_id,
            'seller_branch_id' => $rule->seller_branch_id,
            'buyer_branch' => $rule->buyerBranch?->only(['id', 'name']),
            'seller_branch' => $rule->sellerBranch?->only(['id', 'name']),
            'buyer_supplier_id' => $rule->buyer_supplier_id,
            'seller_customer_id' => $rule->seller_customer_id,
            'buyer_supplier' => $rule->buyerSupplier?->only(['id', 'ulid', 'name']),
            'seller_customer' => $rule->sellerCustomer?->only(['id', 'ulid', 'name']),
            'buyer_warehouse_id' => $rule->buyer_warehouse_id,
            'seller_warehouse_id' => $rule->seller_warehouse_id,
            'buyer_warehouse' => $rule->buyerWarehouse?->only(['id', 'ulid', 'name']),
            'seller_warehouse' => $rule->sellerWarehouse?->only(['id', 'ulid', 'name']),
            'is_enabled' => (bool) $rule->is_enabled,
            'auto_generate_so_from_po' => (bool) $rule->auto_generate_so_from_po,
            'auto_generate_bill_from_invoice' => (bool) $rule->auto_generate_bill_from_invoice,
            'notes' => $rule->notes,
            'created_by' => $rule->created_by,
            'updated_by' => $rule->updated_by,
            'created_at' => $rule->created_at?->toIso8601String(),
            'updated_at' => $rule->updated_at?->toIso8601String(),
        ];
    }
}

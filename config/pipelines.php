<?php

use App\Models\Asset;
use App\Models\CrmOpportunity;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;

/*
 * Pipeline engine hardening (#1180). Pipeline definitions are data edited at runtime, so every
 * class/model/field a transition can reach must be explicitly allowlisted here (fail-closed).
 */
return [
    /*
     * Model yang boleh dijangkau endpoint /api/entity-states/{entityType}/{id}. Kunci = segmen URL.
     * Hanya model ber-trait HasPipeline; model lain (User, ApiKey, Setting, ...) selalu ditolak 404.
     */
    'entity_types' => [
        'asset' => Asset::class,
        'purchase_order' => PurchaseOrder::class,
        'purchase_request' => PurchaseRequest::class,
        'crm_opportunity' => CrmOpportunity::class,
    ],

    /*
     * Allowlist class untuk aksi transisi `custom` (config.class). Kosong = semua aksi custom ditolak.
     *
     * @var list<class-string>
     */
    'allowed_custom_actions' => [],

    /*
     * Allowlist class untuk guard `custom_rule`. Kosong = semua custom_rule ditolak (fail-closed).
     *
     * @var list<class-string>
     */
    'allowed_custom_guards' => [],

    /*
     * Kolom yang tidak pernah boleh diubah aksi `update_field` (identitas, tenant, audit, otorisasi, nominal).
     *
     * @var list<string>
     */
    'denied_update_fields' => [
        'id',
        'ulid',
        'company_id',
        'branch_id',
        'approved_by',
        'approved_at',
        'created_by',
        'updated_by',
        'is_admin',
        'password',
        'remember_token',
        'grand_total',
        'total_amount',
        'net_amount',
        'subtotal',
        'tax_amount',
        'discount_amount',
        'base_subtotal',
        'base_tax_amount',
        'base_grand_total',
        'estimated_amount',
        'purchase_cost',
        'base_purchase_cost',
        'book_value',
        'accumulated_depreciation',
        'salvage_value',
        'expected_amount',
        'rejection_reason',
    ],
];

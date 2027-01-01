<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Opt-in MCP Server (HTTP JSON-RPC 2.0, read-only)
    |--------------------------------------------------------------------------
    |
    | Default false: instalasi yang tidak mengaktifkan MCP tidak mengekspos
    | endpoint apa pun (permintaan ke POST /api/mcp dijawab HTTP 404).
    |
    */

    'enabled' => (bool) env('MCP_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Autentikasi Scoped API Key
    |--------------------------------------------------------------------------
    */

    'required_scope' => 'mcp:read',

    /*
    |--------------------------------------------------------------------------
    | Identitas Server & Protokol MCP
    |--------------------------------------------------------------------------
    */

    'server_name' => 'erp-mcp',
    'server_version' => '1.0.0',
    'protocol_version' => '2025-03-26',
    'supported_protocol_versions' => [
        '2025-03-26',
        '2024-11-05',
    ],

    /*
    |--------------------------------------------------------------------------
    | Batas Payload & Sanitasi PII
    |--------------------------------------------------------------------------
    */

    'max_result_bytes' => max(1024, (int) env('MCP_MAX_RESULT_BYTES', 65536)),
    'pseudonymize_people' => (bool) env('MCP_PSEUDONYMIZE_PEOPLE', true),

    /*
    |--------------------------------------------------------------------------
    | Allowlist Ketat Tool Read-Only
    |--------------------------------------------------------------------------
    |
    | Hanya tool baca dari katalog F1 Asisten yang diizinkan. Seluruh tool
    | `draft_*` (F2) dan tool tak terdaftar ditolak mutlak di tingkat server.
    |
    */

    'allowed_tools' => [
        'report_link',
        'search_user_guide',
        'my_pending_approvals',
        'my_vehicle_loans',
        'stock_on_hand',
        'ar_aging_summary',
        'ap_aging_summary',
        'asset_lookup',
        'purchase_order_status',
        'customer_outstanding',
        'supplier_outstanding',
        'sales_order_status',
        'tax_compliance_summary',
        'crm_pipeline_summary',
        'cash_flow_forecast',
        'payroll_summary',
        'project_profitability',
        'subscription_mrr_summary',
        'manufacturing_summary',
        'consolidation_summary',
        'business_health_summary',
        'month_end_close_readiness',
    ],

];

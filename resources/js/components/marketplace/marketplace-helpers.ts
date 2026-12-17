export const MARKETPLACE_PROVIDERS = [
    'shopee',
    'tokopedia',
    'lazada',
    'tiktok_shop',
    'other',
] as const;

export type MarketplaceProvider = (typeof MARKETPLACE_PROVIDERS)[number];

export const MARKETPLACE_CREDENTIAL_FIELDS: Record<
    MarketplaceProvider,
    string[]
> = {
    shopee: ['partner_id', 'partner_key', 'shop_id'],
    tokopedia: ['client_id', 'client_secret', 'shop_id'],
    lazada: ['app_key', 'app_secret', 'access_token'],
    tiktok_shop: ['app_key', 'app_secret', 'shop_cipher'],
    other: ['api_key', 'api_secret'],
};

export const MARKETPLACE_DIRECTIONS = ['inbound', 'outbound'] as const;
export const MARKETPLACE_SYNC_STATUSES = [
    'pending',
    'success',
    'failed',
] as const;
export const MARKETPLACE_ENTITY_TYPES = ['order', 'stock', 'price'] as const;

export type MarketplaceConnection = {
    id: number;
    ulid: string;
    company_id: number | null;
    branch_id: number | null;
    provider: string;
    name: string;
    config: Record<string, unknown> | null;
    has_credentials: boolean;
    has_webhook_secret: boolean;
    is_active: boolean;
    safety_buffer_qty: string;
    last_synced_at: string | null;
    product_mappings_count?: number | null;
    sync_logs_count?: number | null;
    company?: { id: number; name: string } | null;
    branch?: { id: number; name: string } | null;
    created_at: string | null;
    updated_at: string | null;
};

export type MarketplaceProductMapping = {
    id: number;
    ulid: string;
    marketplace_connection_id: number;
    product_id: number;
    external_product_id: string;
    external_sku: string | null;
    safety_buffer_qty: string | null;
    is_active: boolean;
    product?: {
        id: number;
        ulid: string;
        name: string;
        code: string;
    } | null;
    created_at: string | null;
    updated_at: string | null;
};

export type MarketplaceSyncLog = {
    id: number;
    marketplace_connection_id: number;
    direction: string;
    entity_type: string;
    entity_id: number | null;
    status: string;
    message: string | null;
    payload: Record<string, unknown> | null;
    created_at: string;
};

export type MarketplacePaginationMeta = {
    current_page: number;
    per_page: number;
    total: number;
    last_page: number;
    from?: number;
    to?: number;
};

export type MarketplacePaginatedResponse<T> = {
    data: T[];
    meta: MarketplacePaginationMeta;
};

export type MarketplaceSyncSummary = {
    total: number;
    success: number;
    failed: number;
    results: Array<Record<string, unknown>>;
};

export type MarketplaceOrderSyncSummary = {
    fetched: number;
    imported: number;
    mappings: Array<{
        id: number;
        ulid: string;
        external_order_id: string;
        external_status: string | null;
        sales_order_id: number | null;
        synced_at: string | null;
    }>;
};

export type MarketplaceSyncKind = 'stock' | 'prices' | 'orders';

export type MarketplaceNamedOption = {
    id: number;
    name: string;
    code?: string;
};

export function namedOptionLabel(item: MarketplaceNamedOption): string {
    return item.name;
}

export function namedOptionValue(item: MarketplaceNamedOption): string {
    return String(item.id);
}

export function productOptionLabel(item: MarketplaceNamedOption): string {
    return item.code ? `${item.name} (${item.code})` : item.name;
}

export function providerLabelKey(provider: string): string {
    return `page.marketplace_connections.provider_${provider}`;
}

export function credentialLabelKey(field: string): string {
    return `page.marketplace_connections.credential_${field}`;
}

export function directionLabelKey(direction: string): string {
    return `page.marketplace_connections.direction_${direction}`;
}

export function entityTypeLabelKey(entityType: string): string {
    if ((MARKETPLACE_ENTITY_TYPES as readonly string[]).includes(entityType)) {
        return `page.marketplace_connections.entity_${entityType}`;
    }

    return entityType;
}

export function syncStatusLabelKey(status: string): string {
    return `page.marketplace_connections.status_${status}`;
}

export function configString(
    config: Record<string, unknown> | null | undefined,
    key: string,
): string {
    const value = config?.[key];

    return typeof value === 'string' ? value : '';
}

export function configBool(
    config: Record<string, unknown> | null | undefined,
    key: string,
    fallback: boolean,
): boolean {
    const value = config?.[key];

    return typeof value === 'boolean' ? value : fallback;
}

export function credentialFieldsForProvider(provider: string): string[] {
    return (
        MARKETPLACE_CREDENTIAL_FIELDS[provider as MarketplaceProvider] ??
        MARKETPLACE_CREDENTIAL_FIELDS.other
    );
}

export function formatSafetyBufferQty(
    value: string | number | null | undefined,
): string {
    if (value === null || value === undefined || value === '') {
        return '';
    }

    const raw = String(value).trim();

    if (!/^-?\d+(\.\d+)?$/.test(raw)) {
        return raw;
    }

    return raw.replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '') || '0';
}

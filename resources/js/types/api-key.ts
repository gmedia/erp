export type ApiKeyStatus = 'active' | 'revoked' | 'expired';

export interface ApiKey {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number | null;
    branch?: { id: number; name: string } | null;
    name: string;
    key_prefix: string;
    last4: string;
    masked_key: string;
    scopes: string[];
    allowed_fields: Record<string, string[]> | string[] | null;
    allowed_ips: string[] | null;
    rate_limit_per_minute: number;
    expires_at: string | null;
    revoked_at: string | null;
    last_used_at: string | null;
    status: ApiKeyStatus;
    created_at: string | null;
}

export interface ApiKeyFormData {
    name: string;
    company_id: string;
    branch_id: string;
    scopes: string[];
    allowed_fields: Record<string, string[]>;
    allowed_ips: string;
    rate_limit_per_minute: string;
    expires_at: string;
}

export interface ApiKeyPayload {
    name: string;
    branch_id: number | null;
    scopes: string[];
    allowed_fields: Record<string, string[]>;
    allowed_ips: string[];
    rate_limit_per_minute: number;
    /** undefined = tidak diubah (PUT parsial). */
    expires_at?: string | null;
}

export interface ApiKeyUsageLog {
    id: number;
    method: string;
    path: string;
    status_code: number;
    ip_address: string | null;
    user_agent: string | null;
    duration_ms: number | null;
    created_at: string;
}

export type WebhookDeliveryStatus =
    | 'pending'
    | 'delivered'
    | 'failed'
    | 'dead_letter';

export interface WebhookEndpoint {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number | null;
    branch?: { id: number; name: string } | null;
    name: string;
    url: string;
    events: string[];
    is_active: boolean;
    consecutive_failures: number;
    disabled_at: string | null;
    disabled_reason: string | null;
    last_delivered_at: string | null;
    rotation_grace_active: boolean;
    previous_secret_expires_at: string | null;
    created_at: string | null;
}

export interface WebhookFormData {
    name: string;
    url: string;
    company_id: string;
    branch_id: string;
    events: string[];
    is_active: boolean;
}

export interface WebhookPayload {
    name: string;
    url: string;
    branch_id: number | null;
    events: string[];
    is_active: boolean;
}

export interface WebhookDelivery {
    id: number;
    ulid: string;
    event: string;
    idempotency_key: string;
    status: WebhookDeliveryStatus;
    attempts: number;
    http_status: number | null;
    response_body: string | null;
    error_message: string | null;
    next_retry_at: string | null;
    delivered_at: string | null;
    created_at: string | null;
}

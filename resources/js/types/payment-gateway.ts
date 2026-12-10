export type PaymentGatewayFeeMode = 'merchant' | 'customer';

export type PaymentGatewayChannelCategory = 'virtual_account' | 'qris';

/** Bentuk `supported_channels` tersimpan: kategori -> kode kanal -> konfigurasi. */
export type PaymentGatewayChannelMap = Record<
    string,
    Record<string, boolean | PaymentGatewayChannelSettings>
>;

export interface PaymentGatewayChannelSettings {
    is_active?: boolean;
    flat_fee?: string | null;
    percent_fee?: string | null;
}

export interface PaymentGatewayAccountSummary {
    id: number;
    code: string;
    name: string;
}

export interface PaymentGatewayConfig {
    id: number;
    ulid: string;
    company_id: number;
    driver: string;
    display_label: string;
    is_active: boolean;
    is_sandbox: boolean;
    supported_channels: PaymentGatewayChannelMap;
    fee_bearing_mode: PaymentGatewayFeeMode;
    has_credentials: boolean;
    configured_credential_keys: string[];
    has_webhook_secret: boolean;
    webhook_url: string;
    clearing_account_id: number;
    settlement_bank_account_id: number;
    fee_expense_account_id: number;
    clearing_account: PaymentGatewayAccountSummary | null;
    settlement_bank_account: PaymentGatewayAccountSummary | null;
    fee_expense_account: PaymentGatewayAccountSummary | null;
    created_at: string | null;
    updated_at: string | null;
}

export type PaymentGatewayCredentialKind = 'secret' | 'text' | 'url' | 'cidrs';

export interface PaymentGatewayCredentialField {
    key: string;
    kind: PaymentGatewayCredentialKind;
    required: boolean;
}

export interface PaymentGatewayDriverCatalog {
    key: string;
    credential_fields: PaymentGatewayCredentialField[];
    channels: Record<string, string[]>;
}

export interface PaymentGatewayFormData {
    driver: string;
    display_label: string;
    is_active: boolean;
    is_sandbox: boolean;
    fee_bearing_mode: PaymentGatewayFeeMode;
    credentials: Record<string, string>;
    webhook_secret: string;
    /** `kategori:kode` -> dicentang. */
    enabled_channels: string[];
    /** `kategori:kode` -> nominal/persen biaya pelanggan (string desimal). */
    flat_fees: Record<string, string>;
    percent_fees: Record<string, string>;
    clearing_account_id: string;
    settlement_bank_account_id: string;
    fee_expense_account_id: string;
}

export interface PaymentGatewayPayload {
    driver?: string;
    display_label: string;
    is_active: boolean;
    is_sandbox: boolean;
    fee_bearing_mode: PaymentGatewayFeeMode;
    credentials: Record<string, string | string[]>;
    webhook_secret?: string;
    supported_channels: PaymentGatewayChannelMap;
    clearing_account_id: number;
    settlement_bank_account_id: number;
    fee_expense_account_id: number;
}

/** Kanal aktif untuk dialog bayar faktur (`GET /api/payment-gateway-configs/available`). */
export interface AvailablePaymentGateway {
    id: number;
    ulid: string;
    driver: string;
    display_label: string;
    is_sandbox: boolean;
    fee_bearing_mode: PaymentGatewayFeeMode;
    channels: Record<
        string,
        Array<{
            code: string;
            flat_fee: string | null;
            percent_fee: string | null;
        }>
    >;
}

export type PaymentIntentStatus =
    | 'created'
    | 'awaiting_payment'
    | 'succeeded'
    | 'partially_paid'
    | 'overpaid_settled'
    | 'late_period_review'
    | 'expired'
    | 'cancelled'
    | 'failed';

export interface PaymentIntent {
    id: number;
    ulid: string;
    customer_invoice_id: number | null;
    merchant_reference: string;
    channel_category: string;
    channel_code: string;
    currency: string;
    requested_amount: string;
    customer_surcharge_amount: string;
    presentation_payload: {
        va_number?: string;
        qr_string?: string;
        redirect_url?: string;
        payment_code?: string;
    } | null;
    status: PaymentIntentStatus;
    expires_at: string;
    paid_at: string | null;
    cancelled_at: string | null;
}

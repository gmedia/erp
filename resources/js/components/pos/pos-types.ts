export type PosTerminal = {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number;
    branch_name: string | null;
    warehouse_id: number;
    warehouse_name: string | null;
    code: string;
    name: string;
    device_bound: boolean;
    cash_drawer_account_id: number;
    cash_drawer_account_label: string | null;
    default_walkin_customer_id: number | null;
    default_walkin_customer_name: string | null;
    payment_gateway_config_id: number | null;
    payment_gateway_config_label: string | null;
    require_payment_proof: boolean;
    rounding_step: number;
    receipt_header: string | null;
    receipt_footer: string | null;
    is_active: boolean;
    created_at: string | null;
};

export type TerminalPayload = {
    code: string;
    name: string;
    branch_id: number;
    warehouse_id: number;
    cash_drawer_account_id: number;
    default_walkin_customer_id: number | null;
    payment_gateway_config_id: number | null;
    require_payment_proof: boolean;
    rounding_step: number;
    receipt_header: string | null;
    receipt_footer: string | null;
    is_active: boolean;
};

export type NamedOption = { id: number; name: string };
export type AccountOption = { id: number; code: string; name: string };
export type GatewayOption = { id: number; display_label: string };

export type ShiftStatus = 'open' | 'closing_review' | 'closed';

export type PosShift = {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number;
    branch_name: string | null;
    warehouse_id: number;
    pos_terminal_id: number;
    terminal_code: string | null;
    terminal_name: string | null;
    shift_number: string;
    cashier_user_id: number;
    cashier_name: string | null;
    closed_by_user_id: number | null;
    approved_variance_by_user_id: number | null;
    status: ShiftStatus;
    opened_at: string | null;
    closed_at: string | null;
    opening_cash_amount: string;
    expected_cash_amount: string;
    counted_cash_amount: string | null;
    cash_variance_amount: string;
    closing_journal_entry_id: number | null;
    notes: string | null;
};

export type PosCashMovement = {
    ulid: string;
    movement_type: string;
    amount: string;
    counter_account_id: number;
    journal_entry_id: number | null;
    reason: string | null;
    created_by: number;
    created_at: string | null;
};

export type ShiftDetail = PosShift & {
    report_type: 'x_report' | 'z_report';
    cash_sales_amount: string;
    cash_refunds_amount: string;
    cash_in_amount: string;
    cash_drop_amount: string;
    petty_expense_amount: string;
    movements: PosCashMovement[];
    generated_at: string;
};

export type ShiftDetailResponse = { data: ShiftDetail };

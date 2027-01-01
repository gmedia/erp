export const SUPPORT_TICKETS_ENDPOINT = '/api/support-tickets';
export const SUPPORT_TICKETS_QUERY_KEY = ['support-tickets'] as const;

export const TICKET_CATEGORIES = [
    'billing',
    'delivery',
    'product',
    'technical',
    'general',
] as const;

export const TICKET_PRIORITIES = ['low', 'normal', 'high', 'urgent'] as const;

export const TICKET_STATUSES = [
    'open',
    'in_progress',
    'waiting_customer',
    'resolved',
    'closed',
] as const;

export const TICKET_SLA_STATES = [
    'on_track',
    'approaching',
    'overdue',
    'met',
] as const;

export type TicketCategory = (typeof TICKET_CATEGORIES)[number];
export type TicketPriority = (typeof TICKET_PRIORITIES)[number];
export type TicketStatus = (typeof TICKET_STATUSES)[number];
export type TicketSlaState = (typeof TICKET_SLA_STATES)[number];

export interface SupportTicketComment {
    id: number;
    ulid: string;
    author_type: 'staff' | 'customer';
    author_user_id: number | null;
    portal_account_id: number | null;
    author_name: string | null;
    body: string;
    is_internal: boolean;
    created_at: string | null;
}

export interface SupportTicket {
    id: number;
    ulid: string;
    ticket_number: string;
    company_id: number;
    branch_id: number | null;
    branch?: { id: number; name: string } | null;
    customer_id: number | null;
    customer?: { id: number; ulid: string; name: string } | null;
    customer_invoice_id: number | null;
    customer_invoice?: {
        id: number;
        ulid: string;
        invoice_number: string | null;
    } | null;
    sales_order_id: number | null;
    sales_order?: { id: number; ulid: string; order_number: string } | null;
    assigned_to_user_id: number | null;
    assignee?: { id: number; name: string } | null;
    created_by_user_id: number | null;
    creator?: { id: number; name: string } | null;
    portal_account_id: number | null;
    portal_account?: { id: number; name: string; email: string } | null;
    subject: string;
    description: string;
    category: TicketCategory;
    priority: TicketPriority;
    status: TicketStatus;
    first_response_due_at: string;
    resolution_due_at: string;
    first_responded_at: string | null;
    resolved_at: string | null;
    closed_at: string | null;
    sla_state: TicketSlaState;
    allowed_transitions: TicketStatus[];
    comments_count?: number;
    comments?: SupportTicketComment[];
    created_at: string | null;
    updated_at: string | null;
}

export const SUPPORT_TICKETS_ENDPOINT = '/api/support-tickets';
export const SUPPORT_TICKETS_QUERY_KEY = ['support-tickets'] as const;
export const SUPPORT_TICKET_ASSIGNMENT_RULES_ENDPOINT =
    '/api/support-tickets/assignment-rules';
export const SUPPORT_TICKET_ASSIGNMENT_RULES_QUERY_KEY = [
    'support-tickets',
    'assignment-rules',
] as const;
export const SUPPORT_TICKET_ESCALATIONS_ENDPOINT =
    '/api/support-tickets/escalations';
export const SUPPORT_TICKET_ESCALATIONS_QUERY_KEY = [
    'support-tickets',
    'escalations',
] as const;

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

export const ESCALATION_LEVELS = ['warning', 'breach'] as const;
export const ESCALATION_SLA_TYPES = ['response', 'resolution'] as const;

export type EscalationLevel = (typeof ESCALATION_LEVELS)[number];
export type EscalationSlaType = (typeof ESCALATION_SLA_TYPES)[number];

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
    assignment_rule_id: number | null;
    assignment_rule?: { id: number; ulid: string; name: string } | null;
    escalation_level: number;
    escalated_at: string | null;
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

export interface SupportTicketAssignmentRule {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number | null;
    branch: { id: number; name: string } | null;
    name: string;
    category: TicketCategory | null;
    priority: TicketPriority | null;
    assignee_id: number;
    assignee: { id: number; name: string } | null;
    escalation_target_id: number | null;
    escalation_target: { id: number; name: string } | null;
    sort_order: number;
    is_active: boolean;
    created_by: number | null;
    creator: { id: number; name: string } | null;
    updated_by: number | null;
    updater: { id: number; name: string } | null;
    created_at: string | null;
    updated_at: string | null;
}

export interface SupportTicketEscalation {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number | null;
    branch: { id: number; name: string } | null;
    support_ticket_id: number;
    ticket: {
        id: number;
        ulid: string;
        ticket_number: string;
        subject: string;
    } | null;
    sla_type: EscalationSlaType;
    level: EscalationLevel;
    idempotency_key: string;
    escalated_to_user_id: number | null;
    escalated_to: { id: number; name: string } | null;
    previous_priority: TicketPriority | null;
    new_priority: TicketPriority | null;
    notes: string | null;
    triggered_at: string;
    created_at: string | null;
    updated_at: string | null;
}

import { BaseEntity } from './entity';
import type {
    PartyTaxIdentity,
    PartyTaxIdentityFormData,
} from './tax-identity';

export interface Customer extends BaseEntity, PartyTaxIdentity {
    ulid: string;
    name: string;
    email: string;
    phone: string | null;
    address: string;
    branch: { id: number; name: string } | string;
    category: { id: number; name: string } | string;
    category_id: number | string;
    status: 'active' | 'inactive';
    notes: string | null;
    /** Decimal string; `0.00` means no credit limit. */
    credit_limit: string;
    payment_reminders_enabled: boolean;
    custom_fields?: Record<string, unknown>;
}

export interface CustomerFormData extends PartyTaxIdentityFormData {
    name: string;
    email: string;
    phone: string;
    address: string;
    branch_id: string;
    category_id: string;
    status: 'active' | 'inactive';
    notes: string;
    credit_limit: string;
    payment_reminders_enabled: boolean;
    custom_fields?: Record<string, unknown>;
}

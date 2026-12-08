import type { SelectOption } from '@/components/common/filters';
import {
    SUBSCRIPTION_BILLING_INTERVALS,
    SUBSCRIPTION_BILLING_RECORD_STATUSES,
    SUBSCRIPTION_STATUSES,
    type CustomerSubscription,
} from '@/types/subscription';

export const SUBSCRIPTION_PLAN_API = '/api/subscription-plans';
export const SUBSCRIPTION_PLAN_QUERY_KEY = ['subscription-plans'];
export const SUBSCRIPTION_API = '/api/subscriptions';
export const SUBSCRIPTION_QUERY_NAME = 'subscriptions';
export const SUBSCRIPTION_QUERY_KEY = [SUBSCRIPTION_QUERY_NAME];
export const SUBSCRIPTION_BILLING_RECORD_API =
    '/api/subscription-billing-records';
export const SUBSCRIPTION_BILLING_RUN_API = '/api/subscription-billing-runs';
export const SUBSCRIPTION_BILLING_RECORD_QUERY_NAME =
    'subscription-billing-records';
export const SUBSCRIPTION_BILLING_RUN_SUMMARY_KEY = [
    'subscription-billing-run-summary',
];

export const BILLING_INTERVAL_OPTIONS: SelectOption[] =
    SUBSCRIPTION_BILLING_INTERVALS.map((value) => ({
        value,
        label: {
            key: `page.subscriptions.interval.${value}`,
            fallback: value,
        },
    }));

export const SUBSCRIPTION_STATUS_OPTIONS: SelectOption[] =
    SUBSCRIPTION_STATUSES.map((value) => ({
        value,
        label: { key: `page.subscriptions.status.${value}`, fallback: value },
    }));

export const BILLING_RECORD_STATUS_OPTIONS: SelectOption[] =
    SUBSCRIPTION_BILLING_RECORD_STATUSES.map((value) => ({
        value,
        label: {
            key: `page.subscriptions.billing.status.${value}`,
            fallback: value,
        },
    }));

/** Izin `subscription.*` pemakai yang membatasi aksi mutasi di UI. */
export interface SubscriptionPermissions {
    canCreate: boolean;
    canEdit: boolean;
    canDelete: boolean;
    canManageLifecycle: boolean;
}

/** Tautan faktur pelanggan: faktur tidak memiliki ULID, pakai pencarian nomor. */
export function customerInvoiceSearchUrl(invoiceNumber: string): string {
    return `/customer-invoices?search=${encodeURIComponent(invoiceNumber)}`;
}

/** Aksi tersedia = status backend mengizinkan DAN pemakai punya izin (1:1 TRANSITIONS). */
export function resolveSubscriptionActions(
    item: Pick<CustomerSubscription, 'status'>,
    permissions: SubscriptionPermissions,
) {
    const lifecycle = permissions.canManageLifecycle;

    return {
        edit: permissions.canEdit && item.status === 'draft',
        delete: permissions.canDelete && item.status === 'draft',
        activate:
            lifecycle && (item.status === 'draft' || item.status === 'trial'),
        pause: lifecycle && item.status === 'active',
        resume: lifecycle && item.status === 'paused',
        changePlan: lifecycle && item.status === 'active',
        cancel:
            lifecycle &&
            ['draft', 'trial', 'active', 'paused', 'past_due'].includes(
                item.status,
            ),
    };
}

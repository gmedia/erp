import type { BadgeVariant } from '@/components/ui/badge';

export const LOT_STATUSES = [
    'active',
    'quarantine',
    'expired',
    'depleted',
] as const;

export const SERIAL_STATUSES = [
    'in_stock',
    'reserved',
    'dispatched',
    'returned',
    'scrapped',
] as const;

export const EXPIRING_WINDOW_DAYS = [30, 60, 90] as const;

export const LOT_STATUS_VARIANT: Record<string, BadgeVariant> = {
    active: 'success',
    quarantine: 'warning',
    expired: 'destructive-soft',
    depleted: 'neutral',
};

export const SERIAL_STATUS_VARIANT: Record<string, BadgeVariant> = {
    in_stock: 'success',
    reserved: 'warning',
    dispatched: 'info',
    returned: 'outline',
    scrapped: 'destructive-soft',
};

export function statusLabelKey(prefix: 'lot' | 'serial', status: string) {
    return {
        key: `page.${prefix === 'lot' ? 'product_lots' : 'product_serials'}.status_${status}`,
        fallback: status.replace(/_/g, ' '),
    };
}

export function daysUntilExpiry(
    expiryDate: string | null | undefined,
    now: Date = new Date(),
): number | null {
    if (!expiryDate) return null;
    const target = new Date(`${expiryDate}T00:00:00`);
    const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
    return Math.round((target.getTime() - today.getTime()) / 86_400_000);
}

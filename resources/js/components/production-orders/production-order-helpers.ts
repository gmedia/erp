import type { BadgeVariant } from '@/components/ui/badge';
import type {
    ProductionOrderItem,
    ProductionOrderStatus,
} from '@/types/manufacturing-production-order';

export const PRODUCTION_ORDER_API_ENDPOINT = '/api/production-orders';
export const PRODUCTION_ORDER_QUERY_KEY = ['production-orders'];

/** Sama dengan aturan backend `SaveProductionOrderRequest` / `ProductionOrderActionRequest` (tanpa notasi ilmiah). */
export const ORDER_QUANTITY_PATTERN = /^\d{1,13}(\.\d{1,2})?$/;
export const ACTION_QUANTITY_PATTERN = /^\d{1,11}(\.\d{1,4})?$/;
export const MONEY_PATTERN = /^\d{1,13}(\.\d{1,2})?$/;
export const DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/;

export const PRODUCTION_ORDER_STATUSES: readonly ProductionOrderStatus[] = [
    'draft',
    'released',
    'in_progress',
    'completed',
    'cancelled',
];

export const PRODUCTION_ORDER_STATUS_VARIANT: Record<
    ProductionOrderStatus,
    BadgeVariant
> = {
    draft: 'neutral',
    released: 'info',
    in_progress: 'warning',
    completed: 'success',
    cancelled: 'destructive-soft',
};

export type ProductionOrderConfirmAction = 'submit' | 'release' | 'cancel';

export function productionOrderPath(
    order: Pick<ProductionOrderItem, 'ulid'>,
    action?: string,
): string {
    const base = `${PRODUCTION_ORDER_API_ENDPOINT}/${order.ulid}`;

    return action ? `${base}/${action}` : base;
}

/** Order draft yang belum diajukan boleh diubah/dihapus (sama dengan `ProductionOrderGuard::assertEditable`). */
export function isEditableOrder(order: ProductionOrderItem): boolean {
    return order.status === 'draft' && order.submitted_at === null;
}

/** Tautan ke daftar jurnal yang dicari lewat nomor jurnal (bukan id/ulid). */
export function journalSearchPath(entryNumber: string): string {
    return `/journal-entries?search=${encodeURIComponent(entryNumber)}`;
}

export function warehouseOfLine(
    order: ProductionOrderItem,
    line: ProductionOrderItem['items'][number],
): number | null {
    return line.warehouse_id ?? order.source_warehouse_id;
}

/** Nilai string desimal tanpa float: pangkas nol ekor tanpa mengubah presisi. */
export function trimDecimal(value: string | null | undefined): string {
    if (value === null || value === undefined || value === '') {
        return '0';
    }

    return value.includes('.')
        ? value.replace(/0+$/, '').replace(/\.$/, '')
        : value;
}

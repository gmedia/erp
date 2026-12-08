import type { BadgeVariant } from '@/components/ui/badge';
import type {
    MrpGeneratedProductionOrder,
    MrpGeneratedPurchaseRequest,
    MrpRecommendedAction,
    MrpRunItem,
    MrpRunLineItem,
} from '@/types/manufacturing-mrp';

export const MRP_API_ENDPOINT = '/api/mrp-runs';
export const MRP_RUNS_QUERY_KEY = ['mrp-runs'];

/** Istilah UI: buy = draf PR, make = draf perintah produksi, sufficient = stok cukup. */
export type MrpActionKind = 'buy' | 'make' | 'sufficient';

export const MRP_ACTION_KINDS: readonly MrpActionKind[] = [
    'buy',
    'make',
    'sufficient',
];

const ACTION_TO_KIND: Record<MrpRecommendedAction, MrpActionKind> = {
    purchase_request: 'buy',
    production_order: 'make',
    none: 'sufficient',
};

export const MRP_ACTION_VARIANT: Record<MrpActionKind, BadgeVariant> = {
    buy: 'info',
    make: 'warning',
    sufficient: 'success',
};

export const DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/;

export function actionKind(action: MrpRecommendedAction): MrpActionKind {
    return ACTION_TO_KIND[action] ?? 'sufficient';
}

export function mrpRunPath(run: Pick<MrpRunItem, 'ulid'>, action?: string) {
    const base = `${MRP_API_ENDPOINT}/${run.ulid}`;

    return action ? `${base}/${action}` : base;
}

export function mrpDetailQueryKey(ulid: string | null) {
    return [...MRP_RUNS_QUERY_KEY, 'detail', ulid];
}

/** Baris kekurangan: net_shortage > 0 (string desimal, tanpa float). */
export function hasShortage(line: MrpRunLineItem): boolean {
    const value = line.net_shortage_qty;

    return !value.startsWith('-') && /[1-9]/.test(value);
}

/** Baris kekurangan belum punya dokumen draf, sehingga boleh dihasilkan. */
export function isGeneratable(line: MrpRunLineItem): boolean {
    return (
        hasShortage(line) &&
        line.recommended_action !== 'none' &&
        line.generated_purchase_request === null &&
        line.generated_production_order === null
    );
}

/** Tautan ke daftar PR yang dicari lewat nomor (bukan id). */
export function purchaseRequestSearchPath(number: string): string {
    return `/purchase-requests?search=${encodeURIComponent(number)}`;
}

/** Tautan ke daftar perintah produksi yang dicari lewat nomor (bukan id). */
export function productionOrderSearchPath(number: string): string {
    return `/manufacturing/production-orders?search=${encodeURIComponent(number)}`;
}

export interface GeneratedDrafts {
    purchaseRequests: MrpGeneratedPurchaseRequest[];
    productionOrders: MrpGeneratedProductionOrder[];
}

/** Dokumen draf hasil rekomendasi, unik per dokumen (satu PR bisa dipakai banyak baris). */
export function collectDrafts(lines: MrpRunLineItem[]): GeneratedDrafts {
    const requests = new Map<number, MrpGeneratedPurchaseRequest>();
    const orders = new Map<number, MrpGeneratedProductionOrder>();

    for (const line of lines) {
        if (line.generated_purchase_request) {
            requests.set(
                line.generated_purchase_request.id,
                line.generated_purchase_request,
            );
        }
        if (line.generated_production_order) {
            orders.set(
                line.generated_production_order.id,
                line.generated_production_order,
            );
        }
    }

    return {
        purchaseRequests: [...requests.values()],
        productionOrders: [...orders.values()],
    };
}

export interface MrpLineFilters {
    search: string;
    type: string;
    shortage_only: string;
}

export const EMPTY_LINE_FILTERS: MrpLineFilters = {
    search: '',
    type: '',
    shortage_only: '',
};

/** Saring baris di klien: pencarian produk/gudang, tipe rekomendasi, dan hanya kekurangan. */
export function filterLines(
    lines: MrpRunLineItem[],
    filters: MrpLineFilters,
): MrpRunLineItem[] {
    const needle = filters.search.trim().toLowerCase();

    return lines.filter((line) => {
        if (
            filters.type &&
            actionKind(line.recommended_action) !== filters.type
        ) {
            return false;
        }
        if (filters.shortage_only === '1' && !hasShortage(line)) {
            return false;
        }

        return (
            needle === '' ||
            [
                line.product.code,
                line.product.name,
                line.warehouse.code,
                line.warehouse.name,
            ].some((value) => value.toLowerCase().includes(needle))
        );
    });
}

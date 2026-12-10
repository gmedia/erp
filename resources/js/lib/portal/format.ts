import type {
    PortalDelivery,
    PortalInvoice,
    PortalPaymentIntent,
} from '@/types/portal';

/**
 * Helper murni portal pelanggan (T5B-PR3, #1294) — tanpa React/DOM agar dapat diuji
 * dengan `npm run test:frontend-unit` (node:test + esbuild).
 */

export type PortalBadgeVariant =
    | 'success'
    | 'warning'
    | 'destructive-soft'
    | 'neutral';

const SUCCESS_STATUSES = new Set([
    'paid',
    'succeeded',
    'overpaid_settled',
    'delivered',
    'completed',
    'reconciled',
    'active',
    'confirmed',
    'approved',
]);

const WARNING_STATUSES = new Set([
    'sent',
    'partially_paid',
    'partially_delivered',
    'partially_billed',
    'awaiting_payment',
    'created',
    'pending',
    'pending_approval',
    'in_transit',
    'dispatched',
    'scheduled',
    'on_hold',
    'late_period_review',
]);

const DANGER_STATUSES = new Set([
    'overdue',
    'expired',
    'failed',
    'cancelled',
    'void',
    'rejected',
]);

/** Kunci terjemahan status portal (`portal_ui.status_*`). */
export function portalStatusKey(status: string): string {
    return `portal_ui.status_${status}`;
}

/** Warna badge status sesuai semantik UI (`docs/ui-design-rules.md` §2.5). */
export function portalStatusVariant(status: string): PortalBadgeVariant {
    if (SUCCESS_STATUSES.has(status)) {
        return 'success';
    }

    if (DANGER_STATUSES.has(status)) {
        return 'destructive-soft';
    }

    if (WARNING_STATUSES.has(status)) {
        return 'warning';
    }

    return 'neutral';
}

/**
 * Instruksi pembayaran dari payload gateway: VA dan QRIS tidak pernah tampil bersamaan.
 */
export function paymentInstruction(intent: PortalPaymentIntent | null): {
    vaNumber: string | null;
    qrString: string | null;
} {
    const payload = intent?.presentation_payload ?? null;
    const vaNumber =
        typeof payload?.va_number === 'string' && payload.va_number !== ''
            ? payload.va_number
            : null;
    const qrString =
        typeof payload?.qr_string === 'string' && payload.qr_string !== ''
            ? payload.qr_string
            : null;

    return { vaNumber, qrString };
}

/** Pokok tagihan = total diminta - biaya layanan pelanggan (skala 2, tanpa float). */
export function principalAmount(
    requestedAmount: string,
    surchargeAmount: string,
): string {
    const requested = Math.round(Number(requestedAmount) * 100);
    const surcharge = Math.round(Number(surchargeAmount) * 100);
    const principal = (requested - surcharge) / 100;

    return Number.isFinite(principal) ? principal.toFixed(2) : '0.00';
}

/**
 * Faktur bisa dibayar online bila gateway aktif, belum lunas, dan bermata uang IDR.
 */
export function isInvoicePayable(
    invoice: PortalInvoice | null,
    gatewayAvailable: boolean,
): boolean {
    if (!invoice || !gatewayAvailable) {
        return false;
    }

    return (
        invoice.currency === 'IDR' &&
        !['paid', 'cancelled', 'void'].includes(invoice.status) &&
        Number(invoice.outstanding_amount) > 0
    );
}

/** Instruksi aktif yang masih bisa dilanjutkan pelanggan. */
export function resumablePaymentIntent(
    intents: PortalPaymentIntent[],
): PortalPaymentIntent | null {
    return (
        intents.find((intent) =>
            ['created', 'awaiting_payment'].includes(intent.status),
        ) ?? null
    );
}

export type PortalTimelineStep = 'prepared' | 'shipped' | 'delivered';

export interface PortalTimelineEntry {
    step: PortalTimelineStep;
    at: string | null;
    done: boolean;
}

/**
 * Linimasa pemenuhan surat jalan: disiapkan -> dikirim -> diterima.
 * `cancelled` tidak menghasilkan langkah selesai (dokumen batal bukan progres).
 */
export function deliveryTimeline(
    delivery: PortalDelivery | null,
): PortalTimelineEntry[] {
    if (!delivery) {
        return [];
    }

    const active = delivery.status !== 'cancelled';
    const shipped = active && delivery.shipped_at !== null;
    const delivered =
        active &&
        (delivery.status === 'delivered' || delivery.delivered_at !== null);

    return [
        { step: 'prepared', at: delivery.delivery_date, done: active },
        {
            step: 'shipped',
            at: delivery.shipped_at,
            done: shipped || delivered,
        },
        {
            step: 'delivered',
            at: delivery.delivered_at,
            done: delivered,
        },
    ];
}

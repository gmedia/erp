import { formatStatusLabel, statusTranslationKey } from '@/lib/status-badge';
import type { PortalAccount, PortalPurchaseOrder } from '@/types/portal';

/**
 * Helper murni portal vendor (T5B-PR5, #1296).
 *
 * Semua fungsi di sini bebas React agar bisa diuji unit tanpa DOM:
 * payload tagihan, path chunk upload portal, dan validasi kecil yang dipakai
 * dialog submit. Kontrak backend T5B-PR4: nominal dikirim sebagai string
 * desimal dan lampiran hanya berupa token `attachment_upload_id`.
 */

export const PORTAL_VENDOR_UPLOAD_BASE_PATH = '/api/portal/v1/vendor/uploads';

export const VENDOR_BILL_ATTACHMENT_PURPOSE = 'vendor_portal_bill_attachment';

export const VENDOR_BILL_ATTACHMENT_ACCEPT =
    'application/pdf,image/jpeg,image/png';

/** Sinkron dengan `uploads.purposes.vendor_portal_bill_attachment.max_kb` (10 MB). */
export const VENDOR_BILL_ATTACHMENT_MAX_MB = 10;

/** Sinkron dengan `uploads.chunk_size` backend (1 MB). */
export const PORTAL_UPLOAD_CHUNK_SIZE = 1024 * 1024;

const DECIMAL_PATTERN = /^\d{1,13}(\.\d{1,2})?$/;

export interface PortalUploadPaths {
    init: string;
    chunk: (uploadId: string, index: number) => string;
    complete: (uploadId: string) => string;
}

export function portalVendorUploadPaths(
    basePath: string = PORTAL_VENDOR_UPLOAD_BASE_PATH,
): PortalUploadPaths {
    const base = basePath.replace(/\/+$/, '');

    return {
        init: base,
        chunk: (uploadId, index) =>
            `${base}/${encodeURIComponent(uploadId)}/chunks/${index}`,
        complete: (uploadId) =>
            `${base}/${encodeURIComponent(uploadId)}/complete`,
    };
}

export function isVendorPortalAccount(
    account: PortalAccount | null | undefined,
): account is PortalAccount {
    return account?.portal_type === 'supplier';
}

export function canAcknowledgePurchaseOrder(
    purchaseOrder: Pick<
        PortalPurchaseOrder,
        'status' | 'supplier_acknowledged_at'
    >,
): boolean {
    return (
        purchaseOrder.supplier_acknowledged_at === null &&
        ['confirmed', 'partially_received'].includes(purchaseOrder.status)
    );
}

export function isValidPortalDecimal(value: string): boolean {
    return DECIMAL_PATTERN.test(value.trim());
}

export function isPositivePortalDecimal(value: string): boolean {
    if (!isValidPortalDecimal(value)) {
        return false;
    }

    return Number(value) > 0;
}

/**
 * Persentase diskon/pajak: desimal valid dalam rentang 0..100.
 * Sinkron dengan validasi `SubmitVendorBillRequest` (T5B-PR4).
 */
export function isPortalPercent(value: string): boolean {
    if (!isValidPortalDecimal(value)) {
        return false;
    }

    const percent = Number(value);

    return percent >= 0 && percent <= 100;
}

export function isPortalDateRangeValid(
    billDate: string,
    dueDate: string,
): boolean {
    return billDate !== '' && dueDate !== '' && dueDate >= billDate;
}

export interface VendorBillLineInput {
    purchaseOrderItemId: number;
    quantity: string;
    unitPrice: string;
    discountPercent?: string;
    taxPercent?: string;
    description?: string;
}

export interface VendorBillInput {
    purchaseOrderId: number;
    supplierInvoiceNumber: string;
    supplierInvoiceDate?: string | null;
    billDate: string;
    dueDate: string;
    paymentTerms?: string | null;
    notes?: string | null;
    attachmentUploadId: string;
    items: VendorBillLineInput[];
}

/**
 * Bentuk payload persis `SubmitVendorBillRequest` (T5B-PR4): FK numerik,
 * nominal string desimal, tanpa field berkas multipart.
 */
export function buildVendorBillPayload(
    input: VendorBillInput,
): Record<string, unknown> {
    return {
        purchase_order_id: input.purchaseOrderId,
        supplier_invoice_number: input.supplierInvoiceNumber.trim(),
        supplier_invoice_date: input.supplierInvoiceDate || null,
        bill_date: input.billDate,
        due_date: input.dueDate,
        payment_terms: input.paymentTerms?.trim() || null,
        notes: input.notes?.trim() || null,
        attachment_upload_id: input.attachmentUploadId,
        items: input.items.map((item) => ({
            purchase_order_item_id: item.purchaseOrderItemId,
            quantity: item.quantity.trim(),
            unit_price: item.unitPrice.trim(),
            discount_percent: item.discountPercent?.trim() || '0',
            tax_percent: item.taxPercent?.trim() || '0',
            description: item.description?.trim() || null,
        })),
    };
}

interface PortalErrorPayload {
    message?: string;
    errors?: Record<string, string[] | undefined>;
}

interface PortalApiErrorShape {
    isAxiosError?: boolean;
    message?: string;
    response?: { data?: PortalErrorPayload };
}

function asPortalApiError(error: unknown): PortalApiErrorShape | null {
    if (typeof error !== 'object' || error === null) {
        return null;
    }

    const candidate = error as PortalApiErrorShape;

    return candidate.isAxiosError === true ? candidate : null;
}

function firstFieldError(
    errors: Record<string, string[] | undefined> | undefined,
): string | null {
    for (const messages of Object.values(errors ?? {})) {
        if (messages?.[0]) {
            return messages[0];
        }
    }

    return null;
}

export function extractPortalFieldErrors(
    error: unknown,
): Record<string, string> {
    const payload = asPortalApiError(error)?.response?.data;
    const result: Record<string, string> = {};

    for (const [field, messages] of Object.entries(payload?.errors ?? {})) {
        if (messages?.[0]) {
            result[field] = messages[0];
        }
    }

    return result;
}

export function extractPortalErrorMessage(error: unknown): string {
    const apiError = asPortalApiError(error);

    if (apiError) {
        return (
            firstFieldError(apiError.response?.data?.errors) ??
            apiError.response?.data?.message ??
            apiError.message ??
            'Request failed'
        );
    }

    return error instanceof Error ? error.message : String(error);
}

/** Label status portal: terjemahan `status.*` bila ada, selain itu Title Case. */
export function portalStatusLabel(
    status: string,
    translate: (key: string) => string,
): string {
    const key = statusTranslationKey(status);

    if (key) {
        const translated = translate(key);

        if (translated !== key) {
            return translated;
        }
    }

    return formatStatusLabel(status);
}

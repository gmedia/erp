import { useEffect, useRef, useState } from 'react';

/**
 * Helper prefill formulir dari draf Asisten AI (F2, T2D-PR4/PR5).
 *
 * Kontrak mengikuti `AbstractDraftActionTool::draftResult()` di backend apa adanya.
 * Draf TIDAK PERNAH menulis ke database: klien hanya menyimpan payload di
 * `sessionStorage`, lalu formulir tujuan membaca dan menghapusnya sekali pakai.
 */

export const ASSISTANT_DRAFT_TYPES = [
    'vehicle_loan',
    'purchase_request',
    'sales_quotation',
    'sales_order',
] as const;

export type AssistantDraftType = (typeof ASSISTANT_DRAFT_TYPES)[number];

export interface DraftActionItem {
    type: AssistantDraftType;
    title: string;
    target_route: string;
    prefill: Record<string, unknown>;
    summary_lines: string[];
    warnings: string[];
}

/** Pemetaan 1:1 jenis draf ke rute formulir tujuan. Selain ini ditolak. */
export const DRAFT_ROUTE_BY_TYPE: Readonly<Record<AssistantDraftType, string>> =
    {
        vehicle_loan: '/vehicle-loans/request',
        purchase_request: '/purchase-requests',
        sales_quotation: '/sales-quotations',
        sales_order: '/sales-orders',
    };

export const ASSISTANT_DRAFT_EVENT = 'assistant-draft-prefill';

const STORAGE_PREFIX = 'assistant-draft-prefill:';

/** Masa berlaku payload di sessionStorage. */
export const ASSISTANT_DRAFT_PREFILL_TTL_MS = 5 * 60 * 1000;

interface StoredDraftPrefill {
    savedAt: number;
    action: DraftActionItem;
}

function isDraftType(value: unknown): value is AssistantDraftType {
    return (
        typeof value === 'string' &&
        (ASSISTANT_DRAFT_TYPES as readonly string[]).includes(value)
    );
}

function isStringArray(value: unknown): value is string[] {
    return (
        Array.isArray(value) && value.every((item) => typeof item === 'string')
    );
}

function isPlainObject(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

/**
 * Validasi ketat satu item draf. Mengembalikan `null` bila bentuk tidak sesuai
 * kontrak atau rute tujuan tidak ada di whitelist.
 */
export function parseAssistantDraftAction(
    value: unknown,
): DraftActionItem | null {
    if (!isPlainObject(value)) {
        return null;
    }

    const { type, title, target_route, prefill, summary_lines, warnings } =
        value;

    if (
        !isDraftType(type) ||
        typeof title !== 'string' ||
        typeof target_route !== 'string' ||
        !isPlainObject(prefill) ||
        !isStringArray(summary_lines) ||
        !isStringArray(warnings)
    ) {
        return null;
    }

    if (DRAFT_ROUTE_BY_TYPE[type] !== target_route) {
        return null;
    }

    return {
        type,
        title,
        target_route,
        prefill,
        summary_lines,
        warnings,
    };
}

export function prefillId(value: unknown): string {
    if (typeof value === 'number' && Number.isFinite(value)) {
        return String(value);
    }

    return typeof value === 'string' ? value : '';
}

export function prefillNumber(value: unknown, fallback = 0): number {
    const parsed =
        typeof value === 'string' && value.trim() !== ''
            ? Number(value)
            : value;

    return typeof parsed === 'number' && Number.isFinite(parsed)
        ? parsed
        : fallback;
}

export function prefillString(value: unknown): string | null {
    return typeof value === 'string' && value !== '' ? value : null;
}

export function prefillArray(value: unknown): Record<string, unknown>[] {
    return Array.isArray(value)
        ? value.filter((item): item is Record<string, unknown> =>
              isPlainObject(item),
          )
        : [];
}

function storageKey(type: AssistantDraftType): string {
    return `${STORAGE_PREFIX}${type}`;
}

function getSessionStorage(): Storage | null {
    try {
        return typeof window === 'undefined' ? null : window.sessionStorage;
    } catch {
        // Akses storage bisa ditolak browser (mode privat/ketat).
        return null;
    }
}

/**
 * Simpan draf untuk formulir tujuan. Mengembalikan `false` bila item ditolak
 * (tipe/rute tidak valid) atau storage tidak tersedia.
 */
export function saveAssistantDraftPrefill(
    action: DraftActionItem,
    now: number = Date.now(),
): boolean {
    const valid = parseAssistantDraftAction(action);
    const storage = getSessionStorage();

    if (valid === null || storage === null) {
        return false;
    }

    const payload: StoredDraftPrefill = { savedAt: now, action: valid };

    try {
        storage.setItem(storageKey(valid.type), JSON.stringify(payload));
    } catch {
        return false;
    }

    if (typeof window !== 'undefined') {
        window.dispatchEvent(
            new CustomEvent(ASSISTANT_DRAFT_EVENT, {
                detail: { type: valid.type },
            }),
        );
    }

    return true;
}

/**
 * Baca draf satu kali lalu langsung hapus dari sessionStorage. Refresh halaman
 * tidak akan membuka ulang draf yang sudah dikonsumsi. Payload kedaluwarsa (lebih
 * dari TTL) juga dibuang tanpa dipakai.
 */
export function consumeAssistantDraftPrefill(
    type: AssistantDraftType,
    now: number = Date.now(),
): DraftActionItem | null {
    const storage = getSessionStorage();

    if (storage === null) {
        return null;
    }

    const key = storageKey(type);
    let raw: string | null;

    try {
        raw = storage.getItem(key);
        if (raw !== null) {
            storage.removeItem(key);
        }
    } catch {
        return null;
    }

    if (raw === null) {
        return null;
    }

    let parsed: unknown;

    try {
        parsed = JSON.parse(raw);
    } catch {
        return null;
    }

    if (!isPlainObject(parsed) || typeof parsed.savedAt !== 'number') {
        return null;
    }

    if (now - parsed.savedAt > ASSISTANT_DRAFT_PREFILL_TTL_MS) {
        return null;
    }

    const action = parseAssistantDraftAction(parsed.action);

    if (action === null || action.type !== type) {
        return null;
    }

    return action;
}

/**
 * Hook untuk formulir tujuan. Membaca draf sekali per jenis. Ref menjaga agar
 * efek yang dijalankan ulang oleh React StrictMode tidak membaca storage kedua
 * kali (yang sudah kosong) dan menimpa hasil pembacaan pertama dengan `null`.
 */
export function useConsumeAssistantDraftPrefill(
    type: AssistantDraftType | null,
): DraftActionItem | null {
    const [action, setAction] = useState<DraftActionItem | null>(null);
    const consumedTypeRef = useRef<AssistantDraftType | null>(null);
    const [pendingTick, setPendingTick] = useState(0);

    useEffect(() => {
        if (type === null || typeof window === 'undefined') {
            return;
        }

        const onDraftSaved = (event: Event) => {
            const detail = (event as CustomEvent<{ type?: unknown }>).detail;

            if (detail?.type === type) {
                consumedTypeRef.current = null;
                setPendingTick((tick) => tick + 1);
            }
        };

        window.addEventListener(ASSISTANT_DRAFT_EVENT, onDraftSaved);

        return () => {
            window.removeEventListener(ASSISTANT_DRAFT_EVENT, onDraftSaved);
        };
    }, [type]);

    useEffect(() => {
        if (type === null || consumedTypeRef.current === type) {
            return;
        }

        consumedTypeRef.current = type;
        setAction(consumeAssistantDraftPrefill(type));
    }, [type, pendingTick]);

    return action;
}

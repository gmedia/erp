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

/** Rute internal SPA yang diizinkan sebagai tujuan draf. Selain ini ditolak. */
export const ASSISTANT_DRAFT_ROUTE_WHITELIST: readonly string[] = [
    '/vehicle-loans/request',
    '/purchase-requests',
    '/sales-quotations',
    '/sales-orders',
];

/** Kunci sessionStorage; satu slot per jenis draf. */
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

    if (!isAllowedDraftRoute(target_route)) {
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

/** True hanya untuk rute internal yang tercantum di whitelist (tanpa query/hash/URL eksternal). */
export function isAllowedDraftRoute(route: string): boolean {
    return ASSISTANT_DRAFT_ROUTE_WHITELIST.includes(route);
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
    const raw = storage.getItem(key);

    if (raw === null) {
        return null;
    }

    // Hapus dulu, sebelum validasi: payload rusak atau sudah dipakai tidak boleh tersisa.
    storage.removeItem(key);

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

    useEffect(() => {
        if (type === null || consumedTypeRef.current === type) {
            return;
        }

        consumedTypeRef.current = type;
        setAction(consumeAssistantDraftPrefill(type));
    }, [type]);

    return action;
}

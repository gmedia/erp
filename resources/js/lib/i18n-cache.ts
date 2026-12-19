import { type Translations } from '@/types/i18n';

export const I18N_CACHE_PREFIX = 'erp.i18n.v1.';
export const MAX_CACHED_LOCALES = 2;

export interface StorageLike {
    readonly length: number;
    key(index: number): string | null;
    getItem(key: string): string | null;
    setItem(key: string, value: string): void;
    removeItem(key: string): void;
}

interface CacheEntry {
    version: string;
    translations: Translations;
    lastUsed: number;
}

interface StoredEntry {
    version: string;
    translations: Translations;
    lastUsed: number;
}

interface StoredLocaleRecord {
    key: string;
    lastUsed: number;
}

const memoryCache = new Map<string, CacheEntry>();
let lastSequence = 0;

function nextSequence(min = 0): number {
    lastSequence = Math.max(lastSequence + 1, Date.now(), min);

    return lastSequence;
}

function resolveStorage(storage?: StorageLike | null): StorageLike | null {
    if (storage !== undefined) {
        return storage;
    }

    if (typeof window === 'undefined') {
        return null;
    }

    try {
        return globalThis.localStorage ?? null;
    } catch {
        return null;
    }
}

function isPlainObject(value: unknown): value is Record<string, unknown> {
    if (typeof value !== 'object' || value === null || Array.isArray(value)) {
        return false;
    }

    const prototype = Object.getPrototypeOf(value);

    return prototype === Object.prototype || prototype === null;
}

function storageKey(locale: string, version: string): string {
    return `${I18N_CACHE_PREFIX}${encodeURIComponent(locale)}:${encodeURIComponent(version)}`;
}

function parseStorageKey(
    key: string,
): { locale: string; version: string } | null {
    if (!key.startsWith(I18N_CACHE_PREFIX)) {
        return null;
    }

    const rest = key.slice(I18N_CACHE_PREFIX.length);
    const separator = rest.indexOf(':');

    if (separator <= 0 || separator === rest.length - 1) {
        return null;
    }

    try {
        const locale = decodeURIComponent(rest.slice(0, separator));
        const version = decodeURIComponent(rest.slice(separator + 1));

        if (!locale || !version) {
            return null;
        }

        return { locale, version };
    } catch {
        return null;
    }
}

function safeGetItem(storage: StorageLike | null, key: string): string | null {
    if (!storage) {
        return null;
    }

    try {
        const raw = storage.getItem(key);

        return typeof raw === 'string' ? raw : null;
    } catch {
        return null;
    }
}

function safeSetItem(
    storage: StorageLike | null,
    key: string,
    value: string,
): void {
    if (!storage) {
        return;
    }

    try {
        storage.setItem(key, value);
    } catch {
        // QuotaExceededError, private-browsing SecurityError, etc. The
        // in-memory cache remains the source of truth.
    }
}

function safeRemoveItem(storage: StorageLike | null, key: string): void {
    if (!storage) {
        return;
    }

    try {
        storage.removeItem(key);
    } catch {
        // Ignore storage errors; the in-memory cache is still usable.
    }
}

function safeStorageKeys(storage: StorageLike | null): string[] {
    if (!storage) {
        return [];
    }

    const keys: string[] = [];

    try {
        const length = storage.length;

        for (let index = 0; index < length; index += 1) {
            const key = storage.key(index);

            if (typeof key === 'string' && key.startsWith(I18N_CACHE_PREFIX)) {
                keys.push(key);
            }
        }
    } catch {
        return [];
    }

    return keys;
}

function parseStoredEntry(raw: string): StoredEntry | null {
    let parsed: unknown;

    try {
        parsed = JSON.parse(raw);
    } catch {
        return null;
    }

    if (!isPlainObject(parsed)) {
        return null;
    }

    const { version, translations, lastUsed } = parsed;

    if (typeof version !== 'string' || version === '') {
        return null;
    }

    if (!isPlainObject(translations)) {
        return null;
    }

    return {
        version,
        translations: translations as unknown as Translations,
        lastUsed:
            typeof lastUsed === 'number' &&
            Number.isFinite(lastUsed) &&
            lastUsed >= 0
                ? lastUsed
                : 0,
    };
}

function enforceCacheLimit(storage: StorageLike | null): void {
    const lastUsedByLocale = new Map<string, number>();
    const storedByLocale = new Map<string, StoredLocaleRecord>();

    for (const [locale, entry] of memoryCache.entries()) {
        lastUsedByLocale.set(locale, entry.lastUsed);
    }

    for (const key of safeStorageKeys(storage)) {
        const parsedKey = parseStorageKey(key);

        if (!parsedKey) {
            safeRemoveItem(storage, key);
            continue;
        }

        const raw = safeGetItem(storage, key);
        const parsed = raw === null ? null : parseStoredEntry(raw);

        if (!parsed || parsed.version !== parsedKey.version) {
            safeRemoveItem(storage, key);
            continue;
        }

        const existing = storedByLocale.get(parsedKey.locale);

        if (existing) {
            if (existing.lastUsed >= parsed.lastUsed) {
                safeRemoveItem(storage, key);
                continue;
            }
            safeRemoveItem(storage, existing.key);
        }

        storedByLocale.set(parsedKey.locale, {
            key,
            lastUsed: parsed.lastUsed,
        });

        const current = lastUsedByLocale.get(parsedKey.locale) ?? 0;
        lastUsedByLocale.set(
            parsedKey.locale,
            Math.max(current, parsed.lastUsed),
        );
    }

    if (lastUsedByLocale.size <= MAX_CACHED_LOCALES) {
        return;
    }

    const ordered = [...lastUsedByLocale.entries()].sort(
        (first, second) => first[1] - second[1],
    );
    const excess = ordered.slice(0, lastUsedByLocale.size - MAX_CACHED_LOCALES);

    for (const [locale] of excess) {
        memoryCache.delete(locale);
        const stored = storedByLocale.get(locale);

        if (stored) {
            safeRemoveItem(storage, stored.key);
        }
    }
}

export function getCachedTranslations(
    locale: string,
    version: string,
    storage?: StorageLike | null,
): Translations | null {
    if (!locale || !version) {
        return null;
    }

    const resolvedStorage = resolveStorage(storage);
    const memoryEntry = memoryCache.get(locale);

    if (memoryEntry && memoryEntry.version === version) {
        const touched: CacheEntry = {
            ...memoryEntry,
            lastUsed: nextSequence(memoryEntry.lastUsed + 1),
        };
        memoryCache.delete(locale);
        memoryCache.set(locale, touched);

        return touched.translations;
    }

    const key = storageKey(locale, version);
    const raw = safeGetItem(resolvedStorage, key);

    if (raw === null) {
        return null;
    }

    const parsed = parseStoredEntry(raw);

    if (!parsed || parsed.version !== version) {
        safeRemoveItem(resolvedStorage, key);

        return null;
    }

    const entry: CacheEntry = {
        version: parsed.version,
        translations: parsed.translations,
        lastUsed: nextSequence(parsed.lastUsed + 1),
    };

    memoryCache.delete(locale);
    memoryCache.set(locale, entry);
    enforceCacheLimit(resolvedStorage);

    return entry.translations;
}

export function setCachedTranslations(
    locale: string,
    version: string,
    translations: Translations,
    storage?: StorageLike | null,
): void {
    if (!locale || !version || !isPlainObject(translations)) {
        return;
    }

    const resolvedStorage = resolveStorage(storage);
    let maxLastUsed = 0;

    for (const [cachedLocale, entry] of memoryCache.entries()) {
        if (cachedLocale !== locale && entry.lastUsed > maxLastUsed) {
            maxLastUsed = entry.lastUsed;
        }
    }

    for (const key of safeStorageKeys(resolvedStorage)) {
        const parsedKey = parseStorageKey(key);

        if (!parsedKey || parsedKey.locale === locale) {
            safeRemoveItem(resolvedStorage, key);
            continue;
        }

        const raw = safeGetItem(resolvedStorage, key);
        const parsed = raw === null ? null : parseStoredEntry(raw);

        if (!parsed || parsed.version !== parsedKey.version) {
            safeRemoveItem(resolvedStorage, key);
            continue;
        }

        if (parsed.lastUsed > maxLastUsed) {
            maxLastUsed = parsed.lastUsed;
        }
    }

    const entry: CacheEntry = {
        version,
        translations,
        lastUsed: nextSequence(maxLastUsed + 1),
    };

    memoryCache.delete(locale);
    memoryCache.set(locale, entry);

    safeSetItem(
        resolvedStorage,
        storageKey(locale, version),
        JSON.stringify({
            version: entry.version,
            translations: entry.translations,
            lastUsed: entry.lastUsed,
        }),
    );

    enforceCacheLimit(resolvedStorage);
}

export function clearCachedTranslations(storage?: StorageLike | null): void {
    const resolvedStorage = resolveStorage(storage);

    memoryCache.clear();

    for (const key of safeStorageKeys(resolvedStorage)) {
        safeRemoveItem(resolvedStorage, key);
    }
}

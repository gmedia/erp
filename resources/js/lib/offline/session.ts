import { clearQueueKeyCache } from './crypto';
import {
    deleteOfflineNamespace,
    getOfflineNamespace,
    setOfflineNamespace,
    type OfflineNamespace,
} from './db';

export const OFFLINE_NAMESPACE_CHANGED_EVENT = 'erp:offline-namespace-changed';

export function isSameOfflineNamespace(
    a: OfflineNamespace | null,
    b: OfflineNamespace | null,
): boolean {
    if (a === null || b === null) {
        return a === b;
    }

    return a.company === b.company && a.userId === b.userId;
}

export function isOfflineNamespaceMissingError(error: unknown): boolean {
    return (
        error instanceof Error && error.message === 'offline_namespace_missing'
    );
}

export function notifyOfflineNamespaceChanged(): void {
    if (typeof window !== 'undefined') {
        window.dispatchEvent(new Event(OFFLINE_NAMESPACE_CHANGED_EVENT));
    }
}

export function subscribeOfflineNamespaceChanged(
    listener: () => void,
): () => void {
    if (typeof window === 'undefined') {
        return () => undefined;
    }

    window.addEventListener(OFFLINE_NAMESPACE_CHANGED_EVENT, listener);

    return () => {
        window.removeEventListener(OFFLINE_NAMESPACE_CHANGED_EVENT, listener);
    };
}

/**
 * Pasang namespace antrean offline untuk user yang sedang login. Antrean dan kunci enkripsi
 * selalu terikat ke (perusahaan, user); akun lain di perangkat yang sama tidak melihatnya.
 */
export function bindOfflineNamespace(namespace: OfflineNamespace): void {
    const prev = getOfflineNamespace();
    setOfflineNamespace(namespace);

    if (!isSameOfflineNamespace(prev, namespace)) {
        notifyOfflineNamespaceChanged();
    }
}

/**
 * Bersihkan antrean offline akun yang keluar: hapus DB namespace-nya, lupakan kunci di memori,
 * dan lepas namespace aktif. Dipanggil saat logout agar data tidak tertinggal di perangkat.
 */
export async function unbindOfflineNamespace(): Promise<void> {
    const current = getOfflineNamespace();
    setOfflineNamespace(null);
    clearQueueKeyCache();
    notifyOfflineNamespaceChanged();

    if (current) {
        await deleteOfflineNamespace(current);
    }
}

import { clearQueueKeyCache } from './crypto';
import {
    deleteOfflineNamespace,
    getOfflineNamespace,
    setOfflineNamespace,
    type OfflineNamespace,
} from './db';

/**
 * Pasang namespace antrean offline untuk user yang sedang login. Antrean dan kunci enkripsi
 * selalu terikat ke (perusahaan, user); akun lain di perangkat yang sama tidak melihatnya.
 */
export function bindOfflineNamespace(namespace: OfflineNamespace): void {
    setOfflineNamespace(namespace);
}

/**
 * Bersihkan antrean offline akun yang keluar: hapus DB namespace-nya, lupakan kunci di memori,
 * dan lepas namespace aktif. Dipanggil saat logout agar data tidak tertinggal di perangkat.
 */
export async function unbindOfflineNamespace(): Promise<void> {
    const current = getOfflineNamespace();
    setOfflineNamespace(null);
    clearQueueKeyCache();

    if (current) {
        await deleteOfflineNamespace(current);
    }
}

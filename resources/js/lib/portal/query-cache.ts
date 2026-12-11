/**
 * Isolasi cache TanStack Query untuk portal eksternal (#1294, #1296).
 *
 * Aplikasi internal dan portal berbagi satu QueryClient. Tanpa pembersihan,
 * data party A (customer/supplier) masih tersimpan saat party B login di SPA
 * yang sama, sehingga data party sebelumnya bisa berkedip tampil. Semua query
 * portal memakai prefix `portal` (`portal` untuk customer, `portal-vendor`
 * untuk supplier) sehingga satu predicate cukup untuk mengevakuasi keduanya.
 */

export interface PortalQueryCache {
    removeQueries: (filters: {
        predicate: (query: { queryKey: readonly unknown[] }) => boolean;
    }) => void;
}

export function isPortalQueryKey(queryKey: readonly unknown[]): boolean {
    return String(queryKey[0] ?? '').startsWith('portal');
}

export function clearPortalQueryCache(cache: PortalQueryCache): void {
    cache.removeQueries({
        predicate: (query) => isPortalQueryKey(query.queryKey),
    });
}

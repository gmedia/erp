import type { PortalAccount } from '@/types/portal';

/**
 * Rute rumah tiap tipe akun portal eksternal (#1294, #1296).
 *
 * Akun `customer` dan `supplier` sama-sama first-class dan memakai halaman
 * login bersama; tipe akun hanya menentukan ruang kerja tujuan.
 */
export type PortalType = PortalAccount['portal_type'];

export function portalHomePath(portalType: PortalType): string {
    return portalType === 'supplier' ? '/portal/vendor' : '/portal/customer';
}

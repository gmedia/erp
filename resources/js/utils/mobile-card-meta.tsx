import type {
    MobileColumnLabel,
    MobileColumnMeta,
    MobileColumnRole,
} from '@/types/table';
import type { ColumnDef } from '@tanstack/react-table';

/**
 * Meta kolom untuk daftar kartu ponsel. Dipusatkan agar berkas kolom tidak
 * mengulang blok `{ mobile, mobileLabel }` identik (SonarCloud duplikasi).
 */
export function mobileCardMeta(
    mobile: MobileColumnRole,
    mobileLabel?: MobileColumnLabel,
): MobileColumnMeta {
    return {
        mobile,
        ...(mobileLabel === undefined ? {} : { mobileLabel }),
    };
}

/** Salin definisi kolom lalu tambahkan peran kartu ponsel. */
export function withMobileCardMeta<T>(
    column: ColumnDef<T>,
    mobile: MobileColumnRole,
    mobileLabel?: MobileColumnLabel,
): ColumnDef<T> {
    return {
        ...column,
        meta: { ...column.meta, ...mobileCardMeta(mobile, mobileLabel) },
    };
}

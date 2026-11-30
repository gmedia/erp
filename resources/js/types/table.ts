/**
 * Peran kolom saat tabel dirender sebagai daftar kartu di ponsel.
 *
 * Kolom tanpa `mobile` tidak ditampilkan di kartu. Halaman yang tidak punya
 * kolom `title` tetap memakai tabel seperti sebelumnya.
 */
export type MobileColumnRole =
    | 'title'
    | 'subtitle'
    | 'badge'
    | 'amount'
    | 'detail'
    | 'hidden';

export type MobileColumnLabel =
    | string
    | {
          key: string;
          fallback: string;
      };

export interface MobileColumnMeta {
    mobile?: MobileColumnRole;
    /** Label pasangan detail; default memakai label header kolom. */
    mobileLabel?: MobileColumnLabel;
    /**
     * Tampilkan kolom di kartu ponsel walau disembunyikan pada tabel desktop.
     * Dipakai untuk nominal utama yang kolomnya default tersembunyi (Jurnal).
     */
    mobileCardVisible?: boolean;
}

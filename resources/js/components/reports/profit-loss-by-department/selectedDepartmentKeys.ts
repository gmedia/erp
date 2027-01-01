import type { ProfitLossByDepartmentColumn } from './types';

/**
 * Mengembalikan daftar kunci kolom departemen yang terlihat saat sebagian kolom
 * disembunyikan; undefined saat seluruh kolom tampil agar payload tetap ringkas.
 */
export function getSelectedDepartmentKeys(
    departments: readonly ProfitLossByDepartmentColumn[],
    hiddenKeys: readonly string[],
): string[] | undefined {
    if (hiddenKeys.length === 0 || departments.length === 0) {
        return undefined;
    }

    const visibleKeys = departments
        .filter((department) => !hiddenKeys.includes(department.key))
        .map((department) => department.key);

    if (visibleKeys.length === 0 || visibleKeys.length === departments.length) {
        return undefined;
    }

    return visibleKeys;
}

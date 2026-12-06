'use client';

import {
    createBranchFilterField,
    createSelectFilterFields,
    createStatusFilterConfig,
    translatedOptions,
    type FieldDescriptor,
} from '@/components/common/filters';

/**
 * Filter retur penjualan. Backend `index` hanya membaca `branch_id` dan `status`
 * (tidak ada `search`/`customer_id`), sehingga hanya dua filter itu yang ditampilkan
 * agar tidak ada filter yang tampak aktif tetapi tidak berfungsi.
 */
export function createSalesReturnFilterFields(): FieldDescriptor[] {
    const statusOptions = translatedOptions('status.', [
        ['draft', 'Draft'],
        ['confirmed', 'Confirmed'],
        ['cancelled', 'Cancelled'],
    ]);

    return [
        createBranchFilterField(),
        ...createSelectFilterFields([createStatusFilterConfig(statusOptions)]),
    ];
}

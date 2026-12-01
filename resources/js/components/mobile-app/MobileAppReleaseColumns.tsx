'use client';

import type { TranslatableLabel } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import type { MobileAppRelease } from '@/types/mobile-app';
import { createTextColumn } from '@/utils/columns';
import { formatFileSize } from '@/utils/format-file-size';
import { mobileCardMeta } from '@/utils/mobile-card-meta';
import type { ColumnDef } from '@tanstack/react-table';

type Translate = (key: string, params?: Record<string, string>) => string;

const VERSION_LABEL: TranslatableLabel = {
    key: 'mobileApp.columns.version',
    fallback: 'Version',
};
const CODE_LABEL: TranslatableLabel = {
    key: 'mobileApp.columns.code',
    fallback: 'Code',
};
const MIN_VERSION_LABEL: TranslatableLabel = {
    key: 'mobileApp.columns.min_version',
    fallback: 'Min. code',
};
const SIZE_LABEL: TranslatableLabel = {
    key: 'mobileApp.columns.size',
    fallback: 'Size',
};
const STATUS_LABEL: TranslatableLabel = {
    key: 'mobileApp.columns.status',
    fallback: 'Status',
};

/**
 * Kolom kartu ponsel untuk daftar rilis aplikasi. Versi menjadi judul, status
 * menjadi badge, sedangkan kode versi, kode minimum, dan ukuran menjadi detail.
 * SHA-256 dirender terpisah selebar kartu oleh `MobileAppReleaseCardList`.
 */
export function createMobileAppReleaseColumns(
    t: Translate,
): ColumnDef<MobileAppRelease>[] {
    return [
        createTextColumn<MobileAppRelease>({
            accessorKey: 'version_name',
            label: VERSION_LABEL,
            primary: true,
            mobile: 'title',
        }),
        createTextColumn<MobileAppRelease>({
            accessorKey: 'version_code',
            label: CODE_LABEL,
            mobile: 'detail',
        }),
        createTextColumn<MobileAppRelease>({
            accessorKey: 'min_supported_version_code',
            label: MIN_VERSION_LABEL,
            mobile: 'detail',
        }),
        {
            accessorKey: 'file_size',
            meta: mobileCardMeta('detail', SIZE_LABEL),
            cell: ({ row }) => (
                <span className="tabular-nums">
                    {formatFileSize(row.original.file_size)}
                </span>
            ),
        },
        {
            id: 'status',
            meta: mobileCardMeta('badge', STATUS_LABEL),
            cell: ({ row }) => (
                <Badge variant={row.original.is_active ? 'success' : 'outline'}>
                    {row.original.is_active
                        ? t('mobileApp.status_active')
                        : t('mobileApp.status_inactive')}
                </Badge>
            ),
        },
    ];
}

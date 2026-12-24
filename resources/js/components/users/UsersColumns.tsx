'use client';

import type { TranslatableLabel } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import { createEmailColumn, createTextColumn } from '@/utils/columns';
import { mobileCardMeta, withMobileCardMeta } from '@/utils/mobile-card-meta';
import type { ColumnDef } from '@tanstack/react-table';

export interface UserRow {
    id: number;
    ulid: string;
    name: string;
    email: string;
    two_factor_enabled: boolean;
    employee: { id: number; ulid: string; name: string } | null;
}

type Translate = (key: string, params?: Record<string, string>) => string;

const NAME_LABEL: TranslatableLabel = {
    key: 'users.columns.name',
    fallback: 'Name',
};
const EMAIL_LABEL: TranslatableLabel = {
    key: 'users.columns.email',
    fallback: 'Email',
};
const EMPLOYEE_LABEL: TranslatableLabel = {
    key: 'users.columns.employee',
    fallback: 'Employee',
};
const STATUS_LABEL: TranslatableLabel = {
    key: 'users.columns.status',
    fallback: 'Status',
};

/**
 * Kolom daftar Pengguna untuk kartu ponsel. Nama menjadi judul kartu, email
 * menjadi subjudul (teks panjang dipotong agar tidak melebarkan halaman),
 * status menjadi badge, dan karyawan terhubung menjadi detail.
 */
export function createUsersColumns(t: Translate): ColumnDef<UserRow>[] {
    return [
        createTextColumn<UserRow>({
            accessorKey: 'name',
            label: NAME_LABEL,
            primary: true,
            mobile: 'title',
        }),
        withMobileCardMeta(
            createEmailColumn<UserRow>({
                accessorKey: 'email',
                label: EMAIL_LABEL,
            }),
            'subtitle',
        ),
        {
            id: 'status',
            meta: mobileCardMeta('badge', STATUS_LABEL),
            cell: ({ row }) => (
                <Badge variant={row.original.employee ? 'success' : 'outline'}>
                    {row.original.employee
                        ? t('users.status_linked')
                        : t('users.status_unlinked')}
                </Badge>
            ),
        },
        {
            accessorKey: 'employee',
            meta: mobileCardMeta('detail', EMPLOYEE_LABEL),
            cell: ({ row }) =>
                row.original.employee ? (
                    row.original.employee.name
                ) : (
                    <span className="text-muted-foreground">
                        {t('users.no_employee')}
                    </span>
                ),
        },
    ];
}

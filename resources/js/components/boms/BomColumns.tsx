'use client';

import { GenericActions } from '@/components/common/ActionsDropdown';
import { LabelText } from '@/components/common/TranslatedText';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import type { BomItem } from '@/types/manufacturing-bom';
import { createTextColumn } from '@/utils/columns';
import { mobileCardMeta, withMobileCardMeta } from '@/utils/mobile-card-meta';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import type { ColumnDef } from '@tanstack/react-table';
import { BomVersionStatusBadge } from './BomVersionBadge';
import {
    findActiveVersion,
    findDisplayVersion,
    findLatestDraft,
} from './bom-helpers';
import type { BomConfirmAction } from './useBomVersionActions';

export interface BomPermissions {
    canCreate: boolean;
    canEdit: boolean;
    canDelete: boolean;
}

export type BomColumnActions = BomPermissions & {
    onView: (bom: BomItem) => void;
    onEdit: (bom: BomItem) => void;
    onDelete: (bom: BomItem) => void;
    onClone: (bom: BomItem) => void;
    onConfirm: (action: BomConfirmAction, bom: BomItem) => void;
};

const label = (key: string, fallback: string) => ({ key, fallback });

export function createBomColumns(
    actions: BomColumnActions,
): ColumnDef<BomItem>[] {
    return [
        createTextColumn<BomItem>({
            accessorKey: 'code',
            label: label('page.boms.column.code', 'BOM Code'),
            mobile: 'title',
            primary: true,
            // Nama BOM hanya tampil bila berbeda dari produk jadi; kalau tidak, kartu ponsel
            // menampilkan nama produk dua kali (judul + subjudul).
            description: (row) =>
                row.name === row.finished_product?.name ? null : row.name,
        }),
        withMobileCardMeta(
            {
                id: 'finished_product',
                accessorFn: (row) => row.finished_product?.name ?? '',
                header: () => (
                    <LabelText
                        label={label(
                            'page.boms.column.finished_product',
                            'Finished Product',
                        )}
                    />
                ),
                cell: ({ row }) => (
                    <div className="max-w-56 min-w-0">
                        <div className="truncate font-medium">
                            {row.original.finished_product.name}
                        </div>
                        <div className="truncate text-xs text-muted-foreground">
                            {row.original.finished_product.code}
                        </div>
                    </div>
                ),
            },
            'subtitle',
            label('page.boms.column.finished_product', 'Finished Product'),
        ),
        withMobileCardMeta(
            {
                id: 'active_version',
                accessorFn: (row) => row.active_version_number ?? 0,
                meta: { numeric: true, align: 'right' },
                header: () => (
                    <div className="text-right">
                        <LabelText
                            label={label(
                                'page.boms.column.active_version',
                                'Active Version',
                            )}
                        />
                    </div>
                ),
                cell: ({ row }) => (
                    <div className="text-right tabular-nums">
                        {row.original.active_version_number === null
                            ? '-'
                            : `v${row.original.active_version_number}`}
                    </div>
                ),
            },
            'detail',
            label('page.boms.column.active_version', 'Active Version'),
        ),
        withMobileCardMeta(
            {
                id: 'components',
                accessorFn: (row) => findDisplayVersion(row)?.lines.length ?? 0,
                meta: { numeric: true, align: 'right' },
                header: () => (
                    <div className="text-right">
                        <LabelText
                            label={label(
                                'page.boms.column.components',
                                'Components',
                            )}
                        />
                    </div>
                ),
                cell: ({ row }) => (
                    <div className="text-right tabular-nums">
                        {formatNumberByRegionalSettings(
                            findDisplayVersion(row.original)?.lines.length ?? 0,
                        )}
                    </div>
                ),
            },
            'detail',
            label('page.boms.column.components', 'Components'),
        ),
        withMobileCardMeta(
            {
                id: 'branch',
                accessorFn: (row) => row.branch?.name ?? '',
                header: () => (
                    <LabelText
                        label={label('page.boms.column.branch', 'Branch')}
                    />
                ),
                cell: ({ row }) =>
                    row.original.branch?.name ?? (
                        <LabelText
                            label={label(
                                'page.boms.shared_branch',
                                'All branches',
                            )}
                        />
                    ),
            },
            'detail',
            label('page.boms.column.branch', 'Branch'),
        ),
        {
            id: 'status',
            accessorFn: (row) => findDisplayVersion(row)?.status ?? '',
            header: () => (
                <LabelText label={label('page.boms.column.status', 'Status')} />
            ),
            meta: mobileCardMeta(
                'badge',
                label('page.boms.column.status', 'Status'),
            ),
            cell: ({ row }) => {
                const version = findDisplayVersion(row.original);

                return version ? (
                    <BomVersionStatusBadge status={version.status} />
                ) : (
                    '-'
                );
            },
        },
        {
            id: 'actions',
            enableHiding: false,
            size: 56,
            // Daftar kartu ponsel memakai meta ini (View/Edit/Delete); klon, aktifkan, dan arsipkan
            // tersedia di dialog penguraian komponen yang dibuka lewat View.
            meta: {
                onView: actions.onView,
                onEdit: actions.canEdit ? actions.onEdit : undefined,
                onDelete: actions.canDelete ? actions.onDelete : undefined,
            },
            cell: ({ row }) => (
                // Sel sticky Actions memakai hover `bg-muted` solid, sedangkan baris
                // memakai `bg-muted/50`; lapisan tonal dalam menyamakan warna hover.
                <div className="-mx-2 -my-1.5 bg-background">
                    <div className="flex items-center px-2 py-1.5 group-hover:bg-muted/50 group-data-[state=selected]:bg-muted">
                        <BomRowActions bom={row.original} actions={actions} />
                    </div>
                </div>
            ),
        },
    ];
}

function BomRowActions({
    bom,
    actions,
}: Readonly<{ bom: BomItem; actions: BomColumnActions }>) {
    const { t } = useTranslation();
    const hasVersion = findDisplayVersion(bom) !== null;
    const canActivate = actions.canEdit && findLatestDraft(bom) !== null;
    const canArchive = actions.canEdit && findActiveVersion(bom) !== null;

    const items = [
        actions.canCreate && hasVersion ? (
            <DropdownMenuItem key="clone" onSelect={() => actions.onClone(bom)}>
                {t('page.boms.action.clone')}
            </DropdownMenuItem>
        ) : null,
        canActivate ? (
            <DropdownMenuItem
                key="activate"
                onSelect={() => actions.onConfirm('activate', bom)}
            >
                {t('page.boms.action.activate')}
            </DropdownMenuItem>
        ) : null,
        canArchive ? (
            <DropdownMenuItem
                key="archive"
                onSelect={() => actions.onConfirm('archive', bom)}
            >
                {t('page.boms.action.archive')}
            </DropdownMenuItem>
        ) : null,
    ].filter((node) => node !== null);

    return (
        <GenericActions
            item={bom}
            onView={actions.onView}
            onEdit={actions.canEdit ? actions.onEdit : undefined}
            onDelete={actions.canDelete ? actions.onDelete : undefined}
            extraItems={items}
        />
    );
}

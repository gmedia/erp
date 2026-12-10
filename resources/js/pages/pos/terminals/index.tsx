'use client';

import { useMutation } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

import {
    createSelectFilterField,
    createTextFilterField,
} from '@/components/common/filters';
import type { TranslatableLabel } from '@/components/common/TranslatedText';
import type { PosTerminal, TerminalPayload } from '@/components/pos/pos-types';
import {
    POS_BRANCH_FILTER_FIELD,
    PosBackofficeTableSection,
    usePosBackofficeList,
} from '@/components/pos/PosBackofficeTableSection';
import { TerminalFormDialog } from '@/components/pos/TerminalFormDialog';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Badge } from '@/components/ui/badge';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import type { BreadcrumbItem } from '@/types';
import {
    createActionsColumn,
    createSortingHeader,
    createTextColumn,
} from '@/utils/columns';
import { parseApiError } from '@/utils/errorHandling';

const ENDPOINT = '/api/pos/terminals';
const QUERY_KEY = ['pos-terminals'];

const BRANCH_LABEL: TranslatableLabel = {
    key: 'page.pos_terminals.branch',
    fallback: 'Branch',
};
const WAREHOUSE_LABEL: TranslatableLabel = {
    key: 'page.pos_terminals.warehouse',
    fallback: 'Warehouse',
};
const DEVICE_LABEL: TranslatableLabel = {
    key: 'page.pos_terminals.device_bound',
    fallback: 'Device bound',
};
const STATUS_LABEL: TranslatableLabel = {
    key: 'page.pos_terminals.is_active',
    fallback: 'Active',
};

export default function PosTerminalsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();

    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<PosTerminal | null>(null);
    const [deleting, setDeleting] = useState<PosTerminal | null>(null);
    const [unbinding, setUnbinding] = useState<PosTerminal | null>(null);

    const canManage = can('pos.terminal.manage');
    const canView = can('pos.terminal.view');

    const list = usePosBackofficeList<PosTerminal>({
        endpoint: ENDPOINT,
        queryKey: QUERY_KEY,
        initialFilters: { search: '', branch_id: '', is_active: '' },
        enabled: canView,
    });

    const save = useMutation({
        mutationFn: async ({
            payload,
            ulid,
        }: {
            payload: TerminalPayload;
            ulid: string | null;
        }) =>
            ulid === null
                ? axios.post(ENDPOINT, payload)
                : axios.put(`${ENDPOINT}/${ulid}`, payload),
        onSuccess: (_response, variables) => {
            list.invalidate();
            toast.success(
                t(
                    variables.ulid === null
                        ? 'page.pos_terminals.created_success'
                        : 'page.pos_terminals.updated_success',
                ),
            );
            setFormOpen(false);
            setEditing(null);
        },
        onError: (error) => {
            toast.error(parseApiError(error).message);
        },
    });

    const remove = useMutation({
        mutationFn: async (terminal: PosTerminal) =>
            axios.delete(`${ENDPOINT}/${terminal.ulid}`),
        onSuccess: () => {
            list.invalidate();
            toast.success(t('page.pos_terminals.deleted_success'));
            setDeleting(null);
        },
        onError: (error) => {
            toast.error(parseApiError(error).message);
        },
    });

    const unbind = useMutation({
        mutationFn: async (terminal: PosTerminal) =>
            axios.post(`${ENDPOINT}/${terminal.ulid}/unbind-device`),
        onSuccess: () => {
            list.invalidate();
            toast.success(t('page.pos_terminals.unbind_success'));
            setUnbinding(null);
        },
        onError: (error) => {
            toast.error(parseApiError(error).message);
        },
    });

    const columns = useMemo<ColumnDef<PosTerminal>[]>(
        () => [
            createTextColumn<PosTerminal>({
                accessorKey: 'code',
                label: {
                    key: 'page.pos_terminals.code',
                    fallback: 'Code',
                },
                primary: true,
                mobile: 'title',
            }),
            createTextColumn<PosTerminal>({
                accessorKey: 'name',
                label: {
                    key: 'page.pos_terminals.name',
                    fallback: 'Name',
                },
                mobile: 'subtitle',
            }),
            {
                accessorKey: 'branch_name',
                meta: { mobile: 'detail', mobileLabel: BRANCH_LABEL },
                ...createSortingHeader(BRANCH_LABEL),
                cell: ({ row }) => <div>{row.original.branch_name ?? '-'}</div>,
            },
            {
                accessorKey: 'warehouse_name',
                meta: { mobile: 'detail', mobileLabel: WAREHOUSE_LABEL },
                ...createSortingHeader(WAREHOUSE_LABEL),
                cell: ({ row }) => (
                    <div>{row.original.warehouse_name ?? '-'}</div>
                ),
            },
            {
                accessorKey: 'device_bound',
                meta: { mobile: 'detail', mobileLabel: DEVICE_LABEL },
                ...createSortingHeader(DEVICE_LABEL),
                cell: ({ row }) => (
                    <Badge
                        variant={row.original.device_bound ? 'info' : 'outline'}
                    >
                        {t(
                            row.original.device_bound
                                ? 'page.pos_terminals.device_bound'
                                : 'page.pos_terminals.device_unbound',
                        )}
                    </Badge>
                ),
            },
            {
                accessorKey: 'is_active',
                meta: { mobile: 'badge', mobileLabel: STATUS_LABEL },
                ...createSortingHeader(STATUS_LABEL),
                cell: ({ row }) => (
                    <Badge
                        variant={row.original.is_active ? 'success' : 'neutral'}
                    >
                        {t(
                            row.original.is_active
                                ? 'page.pos_terminals.active'
                                : 'page.pos_terminals.inactive',
                        )}
                    </Badge>
                ),
            },
            createActionsColumn<PosTerminal>(),
        ],
        [t],
    );

    const filterFields = useMemo(
        () => [
            createTextFilterField(
                'search',
                { key: 'filter_field.search', fallback: 'Search' },
                {
                    key: 'page.pos_terminals.search_placeholder',
                    fallback: 'Search terminal code or name...',
                },
            ),
            createSelectFilterField(
                'is_active',
                { key: 'page.pos_terminals.is_active', fallback: 'Active' },
                [
                    {
                        value: '1',
                        label: {
                            key: 'page.pos_terminals.active',
                            fallback: 'Active',
                        },
                    },
                    {
                        value: '0',
                        label: {
                            key: 'page.pos_terminals.inactive',
                            fallback: 'Inactive',
                        },
                    },
                ],
                {
                    key: 'filter_field.all_statuses',
                    fallback: 'All statuses',
                },
            ),
            POS_BRANCH_FILTER_FIELD,
        ],
        [],
    );

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('menu.dashboard'), href: '/dashboard' },
        { title: t('menu.pos_retail'), href: '#' },
        {
            title: t('menu.pos_terminals'),
            href: '/pos/terminals',
        },
    ];

    if (!canView) {
        return null;
    }

    return (
        <>
            <Helmet>
                <title>{t('page.pos_terminals.title')}</title>
            </Helmet>
            <AppLayout breadcrumbs={breadcrumbs}>
                <PosBackofficeTableSection<PosTerminal>
                    title={t('page.pos_terminals.title')}
                    description={t('page.pos_terminals.description')}
                    columns={columns}
                    list={list}
                    filterFields={filterFields}
                    entityName={t('page.pos_terminals.title')}
                    searchPlaceholder={t(
                        'page.pos_terminals.search_placeholder',
                    )}
                    onAdd={
                        canManage
                            ? () => {
                                  setEditing(null);
                                  setFormOpen(true);
                              }
                            : undefined
                    }
                    onEdit={
                        canManage
                            ? (terminal) => {
                                  setEditing(terminal);
                                  setFormOpen(true);
                              }
                            : undefined
                    }
                    onDelete={
                        canManage
                            ? (terminal) => setDeleting(terminal)
                            : undefined
                    }
                    getExtraActionItems={(terminal) =>
                        canManage
                            ? [
                                  <DropdownMenuItem
                                      key="unbind-device"
                                      disabled={!terminal.device_bound}
                                      onClick={() => setUnbinding(terminal)}
                                  >
                                      {t('page.pos_terminals.unbind_device')}
                                  </DropdownMenuItem>,
                              ]
                            : []
                    }
                />
            </AppLayout>

            {formOpen && (
                <TerminalFormDialog
                    key={editing?.ulid ?? 'create'}
                    terminal={editing}
                    isSaving={save.isPending}
                    onClose={() => {
                        setFormOpen(false);
                        setEditing(null);
                    }}
                    onSubmit={(payload) =>
                        save.mutate({
                            payload,
                            ulid: editing?.ulid ?? null,
                        })
                    }
                />
            )}

            <AlertDialog
                open={deleting !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDeleting(null);
                    }
                }}
            >
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('page.pos_terminals.title')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t('page.pos_terminals.delete_message', {
                                name: deleting?.name ?? '',
                            })}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>
                            {t('item_dialog.cancel')}
                        </AlertDialogCancel>
                        <AlertDialogAction
                            disabled={remove.isPending}
                            onClick={(event) => {
                                event.preventDefault();
                                if (deleting !== null) {
                                    remove.mutate(deleting);
                                }
                            }}
                        >
                            {t('common.delete')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>

            <AlertDialog
                open={unbinding !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setUnbinding(null);
                    }
                }}
            >
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('page.pos_terminals.unbind_title')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t('page.pos_terminals.unbind_message')}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>
                            {t('item_dialog.cancel')}
                        </AlertDialogCancel>
                        <AlertDialogAction
                            disabled={unbind.isPending}
                            onClick={(event) => {
                                event.preventDefault();
                                if (unbinding !== null) {
                                    unbind.mutate(unbinding);
                                }
                            }}
                        >
                            {t('page.pos_terminals.unbind_confirm')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </>
    );
}

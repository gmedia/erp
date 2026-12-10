'use client';

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { DataTable } from '@/components/common/DataTableCore';
import {
    createSelectFilterField,
    createTextFilterField,
} from '@/components/common/filters';
import { PageHeader } from '@/components/common/PageHeader';
import type { TranslatableLabel } from '@/components/common/TranslatedText';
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
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudFilters } from '@/hooks/useCrudFilters';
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

type PosTerminal = {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number;
    branch_name: string | null;
    warehouse_id: number;
    warehouse_name: string | null;
    code: string;
    name: string;
    device_bound: boolean;
    cash_drawer_account_id: number;
    cash_drawer_account_label: string | null;
    default_walkin_customer_id: number | null;
    default_walkin_customer_name: string | null;
    payment_gateway_config_id: number | null;
    payment_gateway_config_label: string | null;
    require_payment_proof: boolean;
    rounding_step: number;
    receipt_header: string | null;
    receipt_footer: string | null;
    is_active: boolean;
    created_at: string | null;
};

type TerminalPayload = {
    code: string;
    name: string;
    branch_id: number;
    warehouse_id: number;
    cash_drawer_account_id: number;
    default_walkin_customer_id: number | null;
    payment_gateway_config_id: number | null;
    require_payment_proof: boolean;
    rounding_step: number;
    receipt_header: string | null;
    receipt_footer: string | null;
    is_active: boolean;
};

type ListResponse = {
    data: PosTerminal[];
    meta: {
        current_page: number;
        per_page: number;
        total: number;
        last_page: number;
        from?: number;
        to?: number;
    };
};

type NamedOption = { id: number; name: string };
type AccountOption = { id: number; code: string; name: string };
type GatewayOption = { id: number; display_label: string };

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
type TerminalFormState = {
    code: string;
    name: string;
    branch_id: string;
    warehouse_id: string;
    cash_drawer_account_id: string;
    default_walkin_customer_id: string;
    payment_gateway_config_id: string;
    require_payment_proof: boolean;
    rounding_step: string;
    receipt_header: string;
    receipt_footer: string;
    is_active: boolean;
};

function initialFormState(terminal: PosTerminal | null): TerminalFormState {
    return {
        code: terminal?.code ?? '',
        name: terminal?.name ?? '',
        branch_id: terminal ? String(terminal.branch_id) : '',
        warehouse_id: terminal ? String(terminal.warehouse_id) : '',
        cash_drawer_account_id: terminal
            ? String(terminal.cash_drawer_account_id)
            : '',
        default_walkin_customer_id:
            terminal?.default_walkin_customer_id !== null &&
            terminal?.default_walkin_customer_id !== undefined
                ? String(terminal.default_walkin_customer_id)
                : '',
        payment_gateway_config_id:
            terminal?.payment_gateway_config_id !== null &&
            terminal?.payment_gateway_config_id !== undefined
                ? String(terminal.payment_gateway_config_id)
                : '',
        require_payment_proof: terminal?.require_payment_proof ?? false,
        rounding_step: terminal ? String(terminal.rounding_step) : '0',
        receipt_header: terminal?.receipt_header ?? '',
        receipt_footer: terminal?.receipt_footer ?? '',
        is_active: terminal?.is_active ?? true,
    };
}

function optionalNumber(value: string): number | null {
    return value === '' ? null : Number(value);
}

function TerminalFormDialog({
    terminal,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    terminal: PosTerminal | null;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: TerminalPayload) => void;
}>) {
    const { t } = useTranslation();
    const [form, setForm] = useState<TerminalFormState>(() =>
        initialFormState(terminal),
    );

    const canSubmit =
        form.code.trim() !== '' &&
        form.name.trim() !== '' &&
        form.branch_id !== '' &&
        form.warehouse_id !== '' &&
        form.cash_drawer_account_id !== '';

    const set = <K extends keyof TerminalFormState>(
        key: K,
        value: TerminalFormState[K],
    ) => setForm((previous) => ({ ...previous, [key]: value }));

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
        >
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>
                        {t(
                            terminal === null
                                ? 'page.pos_terminals.add_title'
                                : 'page.pos_terminals.edit_title',
                        )}
                    </DialogTitle>
                    <DialogDescription>
                        {t('page.pos_terminals.description')}
                    </DialogDescription>
                </DialogHeader>

                <form
                    className="space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (!canSubmit) {
                            return;
                        }
                        onSubmit({
                            code: form.code.trim(),
                            name: form.name.trim(),
                            branch_id: Number(form.branch_id),
                            warehouse_id: Number(form.warehouse_id),
                            cash_drawer_account_id: Number(
                                form.cash_drawer_account_id,
                            ),
                            default_walkin_customer_id: optionalNumber(
                                form.default_walkin_customer_id,
                            ),
                            payment_gateway_config_id: optionalNumber(
                                form.payment_gateway_config_id,
                            ),
                            require_payment_proof: form.require_payment_proof,
                            rounding_step: Number(form.rounding_step || 0),
                            receipt_header: form.receipt_header.trim() || null,
                            receipt_footer: form.receipt_footer.trim() || null,
                            is_active: form.is_active,
                        });
                    }}
                >
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="space-y-1.5">
                            <Label htmlFor="pos-terminal-code">
                                {t('page.pos_terminals.code')}
                            </Label>
                            <Input
                                id="pos-terminal-code"
                                value={form.code}
                                maxLength={50}
                                required
                                onChange={(event) =>
                                    set('code', event.target.value)
                                }
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="pos-terminal-name">
                                {t('page.pos_terminals.name')}
                            </Label>
                            <Input
                                id="pos-terminal-name"
                                value={form.name}
                                maxLength={150}
                                required
                                onChange={(event) =>
                                    set('name', event.target.value)
                                }
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label>{t('page.pos_terminals.branch')}</Label>
                            <AsyncSelect<NamedOption>
                                url="/api/branches"
                                value={form.branch_id || undefined}
                                initialLabel={
                                    terminal?.branch_name ?? undefined
                                }
                                placeholder={t(
                                    'page.pos_terminals.select_branch',
                                )}
                                onValueChange={(value) =>
                                    set('branch_id', value)
                                }
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label>{t('page.pos_terminals.warehouse')}</Label>
                            <AsyncSelect<NamedOption>
                                url="/api/warehouses"
                                value={form.warehouse_id || undefined}
                                initialLabel={
                                    terminal?.warehouse_name ?? undefined
                                }
                                placeholder={t(
                                    'page.pos_terminals.select_warehouse',
                                )}
                                onValueChange={(value) =>
                                    set('warehouse_id', value)
                                }
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label>
                                {t('page.pos_terminals.cash_drawer_account')}
                            </Label>
                            <AsyncSelect<AccountOption>
                                url="/api/accounts?postable=1"
                                value={form.cash_drawer_account_id || undefined}
                                initialLabel={
                                    terminal?.cash_drawer_account_label ??
                                    undefined
                                }
                                placeholder={t(
                                    'page.pos_terminals.select_account',
                                )}
                                labelFn={(item) =>
                                    `${item.code} — ${item.name}`
                                }
                                onValueChange={(value) =>
                                    set('cash_drawer_account_id', value)
                                }
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label>
                                {t(
                                    'page.pos_terminals.default_walkin_customer',
                                )}
                            </Label>
                            <AsyncSelect<NamedOption>
                                url="/api/customers"
                                value={
                                    form.default_walkin_customer_id || undefined
                                }
                                initialLabel={
                                    terminal?.default_walkin_customer_name ??
                                    undefined
                                }
                                placeholder={t(
                                    'page.pos_terminals.select_customer',
                                )}
                                onValueChange={(value) =>
                                    set('default_walkin_customer_id', value)
                                }
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label>
                                {t('page.pos_terminals.payment_gateway_config')}
                            </Label>
                            <AsyncSelect<GatewayOption>
                                url="/api/payment-gateway-configs"
                                value={
                                    form.payment_gateway_config_id || undefined
                                }
                                initialLabel={
                                    terminal?.payment_gateway_config_label ??
                                    undefined
                                }
                                placeholder={t(
                                    'page.pos_terminals.select_gateway',
                                )}
                                labelFn={(item) => item.display_label}
                                onValueChange={(value) =>
                                    set('payment_gateway_config_id', value)
                                }
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="pos-terminal-rounding">
                                {t('page.pos_terminals.rounding_step')}
                            </Label>
                            <Input
                                id="pos-terminal-rounding"
                                type="number"
                                min={0}
                                max={1000000}
                                step={1}
                                value={form.rounding_step}
                                onChange={(event) =>
                                    set('rounding_step', event.target.value)
                                }
                            />
                        </div>
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="space-y-1.5">
                            <Label htmlFor="pos-terminal-header">
                                {t('page.pos_terminals.receipt_header')}
                            </Label>
                            <Textarea
                                id="pos-terminal-header"
                                rows={2}
                                maxLength={1000}
                                value={form.receipt_header}
                                onChange={(event) =>
                                    set('receipt_header', event.target.value)
                                }
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="pos-terminal-footer">
                                {t('page.pos_terminals.receipt_footer')}
                            </Label>
                            <Textarea
                                id="pos-terminal-footer"
                                rows={2}
                                maxLength={1000}
                                value={form.receipt_footer}
                                onChange={(event) =>
                                    set('receipt_footer', event.target.value)
                                }
                            />
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center gap-6">
                        <div className="flex items-center gap-2">
                            <Switch
                                id="pos-terminal-proof"
                                checked={form.require_payment_proof}
                                onCheckedChange={(checked) =>
                                    set('require_payment_proof', checked)
                                }
                            />
                            <Label htmlFor="pos-terminal-proof">
                                {t('page.pos_terminals.require_payment_proof')}
                            </Label>
                        </div>
                        <div className="flex items-center gap-2">
                            <Switch
                                id="pos-terminal-active"
                                checked={form.is_active}
                                onCheckedChange={(checked) =>
                                    set('is_active', checked)
                                }
                            />
                            <Label htmlFor="pos-terminal-active">
                                {t('page.pos_terminals.is_active')}
                            </Label>
                        </div>
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                        >
                            {t('item_dialog.cancel')}
                        </Button>
                        <Button type="submit" disabled={isSaving || !canSubmit}>
                            {t(
                                terminal === null
                                    ? 'page.pos_terminals.submit_create'
                                    : 'page.pos_terminals.submit_edit',
                            )}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export default function PosTerminalsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();

    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<PosTerminal | null>(null);
    const [deleting, setDeleting] = useState<PosTerminal | null>(null);
    const [unbinding, setUnbinding] = useState<PosTerminal | null>(null);

    const {
        filters,
        pagination,
        handleFilterChange,
        handleSearchChange,
        handlePageChange,
        handlePageSizeChange,
        resetFilters,
    } = useCrudFilters({
        initialFilters: { search: '', branch_id: '', is_active: '' },
    });

    const { data: response, isLoading } = useQuery<ListResponse>({
        queryKey: [QUERY_KEY, pagination, filters],
        queryFn: async () => {
            const { data } = await axios.get<ListResponse>(ENDPOINT, {
                params: {
                    page: pagination.page,
                    per_page: pagination.per_page,
                    ...filters,
                },
            });

            return data;
        },
    });

    const invalidate = () => {
        void queryClient.invalidateQueries({ queryKey: QUERY_KEY });
    };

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
            invalidate();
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
            invalidate();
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
            invalidate();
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
            {
                name: 'branch_id',
                label: BRANCH_LABEL,
                component: (
                    <AsyncSelect
                        url="/api/branches"
                        placeholder={t('page.pos_terminals.select_branch')}
                    />
                ),
            },
        ],
        [t],
    );

    const canManage = can('pos.terminal.manage');
    const canView = can('pos.terminal.view');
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
                <div className="flex w-full flex-col gap-3 overflow-x-auto p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={t('page.pos_terminals.title')}
                        description={t('page.pos_terminals.description')}
                    />

                    <DataTable<PosTerminal>
                        columns={columns}
                        data={response?.data ?? []}
                        pagination={{
                            page: response?.meta.current_page ?? 1,
                            per_page: response?.meta.per_page ?? 15,
                            total: response?.meta.total ?? 0,
                            last_page: response?.meta.last_page ?? 1,
                            from: response?.meta.from ?? 0,
                            to: response?.meta.to ?? 0,
                        }}
                        onPageChange={handlePageChange}
                        onPageSizeChange={handlePageSizeChange}
                        onSearchChange={handleSearchChange}
                        filterValue={String(filters.search ?? '')}
                        filters={filters}
                        onFilterChange={handleFilterChange}
                        onResetFilters={resetFilters}
                        filterFields={filterFields}
                        isLoading={isLoading}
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
                                          {t(
                                              'page.pos_terminals.unbind_device',
                                          )}
                                      </DropdownMenuItem>,
                                  ]
                                : []
                        }
                    />
                </div>
            </AppLayout>

            {formOpen && (
                <TerminalFormDialog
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

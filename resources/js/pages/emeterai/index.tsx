'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { DataTable } from '@/components/common/DataTableCore';
import {
    createSelectFilterField,
    translatedOptions,
    type FieldDescriptor,
} from '@/components/common/filters';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import {
    NewStampDialog,
    VoidStampDialog,
    documentTypeKey,
    type DocumentStamp,
    type EligibleDocument,
    type EmeteraiConfig,
    type StampStatus,
} from '@/components/emeterai/StampDialogs';
import { useFinanceList } from '@/components/finance/useFinanceList';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { createCurrencyColumn, createTextColumn } from '@/utils/columns';
import { downloadBlob } from '@/utils/downloadBlob';
import { handleApiError } from '@/utils/errorHandling';
import { formatCurrency, formatDate } from '@/utils/formatters';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { useEffect, useState, type ReactNode } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

const API = '/api/emeterai';
const STAMPS_KEY = ['emeterai-stamps'];
const ELIGIBLE_KEY = ['emeterai-eligible'];
const CONFIG_KEY = ['emeterai-config'];
const NONE = 'none';
const CARD = 'min-w-0 rounded-xl bg-card p-4';
const MUTED = 'text-xs text-muted-foreground';
const STACK = 'min-w-0 space-y-1.5';
const GRID = 'grid gap-4 md:grid-cols-2';
const noop = () => undefined;

const STATUS_VARIANTS: Record<StampStatus, BadgeVariant> = {
    draft: 'neutral',
    stamped: 'success',
    failed: 'destructive-soft',
    voided: 'outline',
};

const LIST_PARAMS = { status: 'status' } as const;
const FILTER_FIELDS: FieldDescriptor[] = [
    createSelectFilterField(
        'status',
        { key: 'emeterai.ui.column.status', fallback: 'Status' },
        translatedOptions(
            'emeterai.ui.status.',
            Object.keys(STATUS_VARIANTS).map(
                (value) => [value, value] as const,
            ),
        ),
        { key: 'filter.select_status', fallback: 'Select status' },
    ),
];

const TEXT_FIELDS = [
    ['endpoint_url', 'endpoint_url', 'endpoint_placeholder'],
    ['client_id', 'client_id', null],
    ['threshold_amount_idr', 'threshold', null],
    ['stamp_duty_amount_idr', 'stamp_duty', null],
] as const;
const SWITCH_FIELDS = ['is_active', 'auto_post_journal'] as const;
const ACCOUNT_FIELDS = [
    ['prepaid_account_id', 'prepaid_account'],
    ['expense_account_id', 'expense_account'],
] as const;

type T = (key: string, params?: Record<string, string>) => string;
const ui = (t: T, key: string, params?: Record<string, string>) =>
    t(`emeterai.ui.${key}`, params);

function serialDisplay(
    serial: string | null | undefined,
    prefix: string,
): string {
    if (!serial) return '—';
    const trimmed = serial.trim();
    const normalizedPrefix = prefix.trim().toLowerCase();
    const normalizedSerial = trimmed.toLowerCase();
    if (
        normalizedPrefix !== '' &&
        (normalizedSerial.startsWith(`${normalizedPrefix}-`) ||
            normalizedSerial.startsWith(`${normalizedPrefix} `))
    ) {
        return trimmed;
    }
    return prefix.trim() ? `${prefix.trim()} ${trimmed}` : trimmed;
}

function Field({
    label,
    htmlFor,
    children,
}: Readonly<{ label: string; htmlFor?: string; children: ReactNode }>) {
    return (
        <div className={STACK}>
            <Label htmlFor={htmlFor}>{label}</Label>
            {children}
        </div>
    );
}

// prettier-ignore
function ConfigTab() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canManage = can('emeterai.manage');
    const queryClient = useQueryClient();
    const [form, setForm] = useState<EmeteraiConfig | null>(null);
    const [apiKey, setApiKey] = useState('');
    const config = useQuery<EmeteraiConfig>({
        queryKey: CONFIG_KEY,
        queryFn: async () => (await axios.get(`${API}/config`)).data.data,
    });
    useEffect(() => { if (config.data) setForm(config.data); }, [config.data]);
    const save = useMutation({
        mutationFn: async (payload: Record<string, unknown>) => (await axios.put(`${API}/config`, payload)).data.data as EmeteraiConfig,
        onSuccess: (data) => { queryClient.setQueryData(CONFIG_KEY, data); setForm(data); setApiKey(''); void queryClient.invalidateQueries(); toast.success(ui(t, 'toast.config_saved')); },
        onError: (error) => handleApiError(error, ui(t, 'toast.config_failed')),
    });

    if (!form) return <p className={CARD}>{ui(t, config.isLoading ? 'config.loading' : 'config.load_error')}</p>;

    const set = (key: keyof EmeteraiConfig, value: unknown) => setForm((prev) => (prev ? ({ ...prev, [key]: value } as EmeteraiConfig) : prev));
    const submit = () => {
        const payload: Record<string, unknown> = { ...form };
        delete payload.has_api_key; delete payload.updated_at;
        save.mutate({
            ...payload,
            endpoint_url: form.endpoint_url?.trim() || null,
            client_id: form.client_id?.trim() || null,
            ...(apiKey.trim() ? { api_key: apiKey.trim() } : {}),
        });
    };

    return (
        <section className={`${CARD} space-y-4`}>
            <p className="text-sm text-muted-foreground">{ui(t, 'config.description')}</p>
            {!canManage ? <p className="text-sm text-warning">{ui(t, 'config.read_only')}</p> : null}
            <div className={GRID}>
                <Field label={ui(t, 'config.driver')} htmlFor="emeterai-driver">
                    <Select value={form.driver} onValueChange={(value) => set('driver', value)} disabled={!canManage}>
                        <SelectTrigger id="emeterai-driver"><SelectValue /></SelectTrigger>
                        <SelectContent>
                            <SelectItem value="disabled">{ui(t, 'config.driver_disabled')}</SelectItem>
                            <SelectItem value="generic_https">{ui(t, 'config.driver_generic_https')}</SelectItem>
                        </SelectContent>
                    </Select>
                </Field>
                {SWITCH_FIELDS.map((key) => (
                    <div key={key} className="flex items-center justify-between gap-3 rounded-md bg-secondary px-3 py-2">
                        <Label htmlFor={`emeterai-${key}`}>{ui(t, `config.${key}`)}</Label>
                        <Switch id={`emeterai-${key}`} checked={Boolean(form[key])} onCheckedChange={(checked) => set(key, checked)} disabled={!canManage} />
                    </div>
                ))}
                {TEXT_FIELDS.map(([key, label, placeholder]) => (
                    <Field key={key} label={ui(t, `config.${label}`)} htmlFor={`emeterai-${key}`}>
                        <Input id={`emeterai-${key}`} value={String(form[key] ?? '')} inputMode={key.endsWith('_idr') ? 'decimal' : undefined} placeholder={placeholder ? ui(t, `config.${placeholder}`) : undefined} onChange={(event) => set(key, event.target.value)} disabled={!canManage} />
                    </Field>
                ))}
                <Field label={ui(t, 'config.api_key')} htmlFor="emeterai-api-key">
                    <Input id="emeterai-api-key" type="password" autoComplete="new-password" value={apiKey} onChange={(event) => setApiKey(event.target.value)} placeholder={ui(t, 'config.api_key_placeholder')} disabled={!canManage} />
                    <p className={MUTED}>{ui(t, config.data?.has_api_key ? 'config.api_key_saved' : 'config.api_key_missing')}</p>
                </Field>
                {ACCOUNT_FIELDS.map(([key, label]) => (
                    <Field key={key} label={ui(t, `config.${label}`)}>
                        <AsyncSelect<{ id: number; code: string; name: string }> label={ui(t, `config.${label}`)} value={form[key] ? String(form[key]) : NONE} onValueChange={(value) => set(key, value === NONE ? null : Number(value))} url="/api/accounts?is_active=1&has_children=0" placeholder={ui(t, 'config.account_placeholder')} labelFn={(item) => `${item.code} ${item.name}`} leadingOption={{ value: NONE, label: ui(t, 'config.account_none') }} disabled={!canManage} />
                    </Field>
                ))}
            </div>
            <div className="flex justify-end">
                <Button onClick={submit} disabled={!canManage || save.isPending}>{ui(t, save.isPending ? 'action.saving' : 'action.save')}</Button>
            </div>
        </section>
    );
}

function column(
    id: string,
    header: ReactNode,
    cell: ColumnDef<DocumentStamp>['cell'],
    meta: Record<string, unknown> = {},
): ColumnDef<DocumentStamp> {
    return { id, header: () => header, cell, meta };
}

// prettier-ignore
function EmeteraiPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const [newOpen, setNewOpen] = useState(false);
    const [prefill, setPrefill] = useState<EligibleDocument | null>(null);
    const [voidTarget, setVoidTarget] = useState<DocumentStamp | null>(null);
    const [downloading, setDownloading] = useState<string | null>(null);
    const stamps = useFinanceList<DocumentStamp>({ endpoint: `${API}/stamps`, queryKey: STAMPS_KEY, params: LIST_PARAMS });
    const eligibleQuery = useQuery<EligibleDocument[]>({
        queryKey: ELIGIBLE_KEY,
        queryFn: async () => (await axios.get(`${API}/eligible-documents`)).data.data as EligibleDocument[],
    });
    const invalidate = () => void queryClient.invalidateQueries();
    const stampMutation = useMutation({
        mutationFn: async (payload: { stampable_type: string; stampable_id: number; upload_id: string }) => (await axios.post(`${API}/stamps`, payload)).data,
        onSuccess: () => { invalidate(); toast.success(ui(t, 'toast.stamp_success')); setNewOpen(false); setPrefill(null); },
        onError: (error) => handleApiError(error, ui(t, 'toast.stamp_failed')),
    });
    const voidMutation = useMutation({
        mutationFn: async ({ ulid, reason }: { ulid: string; reason: string }) => (await axios.post(`${API}/stamps/${ulid}/void`, { void_reason: reason })).data,
        onSuccess: () => { invalidate(); toast.success(ui(t, 'toast.void_success')); setVoidTarget(null); },
        onError: (error) => handleApiError(error, ui(t, 'toast.void_failed')),
    });
    const downloadPdf = async (stamp: DocumentStamp) => {
        setDownloading(stamp.ulid);
        try {
            const response = await axios.get(`${API}/stamps/${stamp.ulid}/pdf`, { responseType: 'blob' });
            downloadBlob(response.data as Blob, `${stamp.document_number}-stamped.pdf`);
        } catch (error) {
            handleApiError(error, ui(t, 'toast.download_failed'));
        } finally {
            setDownloading(null);
        }
    };
    const eligible = eligibleQuery.data ?? [];
    const openNew = (document: EligibleDocument | null) => { setPrefill(document); setNewOpen(true); };

    const columns: ColumnDef<DocumentStamp>[] = [
        createTextColumn<DocumentStamp>({ accessorKey: 'document_number', label: { key: 'emeterai.ui.column.document', fallback: 'Document' }, primary: true, mobile: 'title', enableSorting: false, description: (s) => `${ui(t, `type.${documentTypeKey(s.stampable_type)}`)} · ${formatDate(s.document_date, { fallback: '—' })}` }),
        column('nominal_amount_idr', <div className="text-right">{ui(t, 'column.nominal')}</div>, ({ row }) => (
            <div className="text-right font-medium whitespace-nowrap tabular-nums max-md:min-w-[7.5rem]" data-testid="mobile-card-amount">
                {formatCurrency(row.original.nominal_amount_idr)}
            </div>
        ), { headerLabel: { key: 'emeterai.ui.column.nominal', fallback: 'Nominal' }, align: 'right', mobile: 'detail', mobileLabel: { key: 'emeterai.ui.column.nominal', fallback: 'Nominal' }, mobileTruncate: false, numeric: true }),
        createCurrencyColumn<DocumentStamp>({ accessorKey: 'stamp_duty_amount_idr', label: { key: 'emeterai.ui.column.duty', fallback: 'Stamp duty' }, mobile: 'detail', enableSorting: false, numeric: true }),
        createTextColumn<DocumentStamp>({ accessorKey: 'serial_number', label: { key: 'emeterai.ui.column.serial', fallback: 'Serial' }, mobile: 'detail', enableSorting: false, getValue: (s) => serialDisplay(s.serial_number, ui(t, 'badge.serial_prefix')) }),
        column('status', ui(t, 'column.status'), ({ row }) => {
            const stamp = row.original;
            return (
                <div className="space-y-1">
                    <div className="flex flex-wrap gap-1">
                        <Badge variant={STATUS_VARIANTS[stamp.status] ?? 'outline'}>{ui(t, `status.${stamp.status}`)}</Badge>
                        <Badge variant={stamp.is_mandatory_by_threshold ? 'warning' : 'outline'}>{ui(t, stamp.is_mandatory_by_threshold ? 'badge.mandatory' : 'badge.voluntary')}</Badge>
                    </div>
                    {stamp.void_reason ? <p className={`${MUTED} line-clamp-2 max-w-[260px] break-words whitespace-normal`} title={stamp.void_reason}>{stamp.void_reason}</p> : null}
                    {stamp.error_message ? <p className="line-clamp-2 max-w-[260px] text-xs break-words whitespace-normal text-destructive-foreground" title={stamp.error_message}>{stamp.error_message}</p> : null}
                </div>
            );
        }, { mobile: 'badge' }),
        { id: 'actions', enableHiding: false, size: 56, header: () => ui(t, 'column.actions') },
    ];
    const extraActions = (stamp: DocumentStamp): ReactNode[] => {
        if (stamp.status !== 'stamped') return [];
        const items: ReactNode[] = [
            <DropdownMenuItem key="download" disabled={downloading === stamp.ulid} onClick={() => void downloadPdf(stamp)}>{ui(t, 'action.download')}</DropdownMenuItem>,
        ];
        if (can('emeterai.void')) items.push(<DropdownMenuItem key="void" onClick={() => setVoidTarget(stamp)}>{ui(t, 'action.void')}</DropdownMenuItem>);
        return items;
    };

    return (
        <>
            <Helmet><title>{ui(t, 'title')}</title></Helmet>
            <AppLayout breadcrumbs={[{ title: t('menu.dashboard'), href: '/dashboard' }, { title: ui(t, 'title'), href: '/emeterai' }]}>
                <div className="flex w-full min-w-0 flex-col gap-4 p-4 max-md:gap-3 max-md:px-2 max-md:py-2">
                    <PageHeader title={ui(t, 'title')} description={ui(t, 'description')} />
                    <PageBanner tone="info" title={ui(t, 'banner.title')}>{ui(t, 'banner.body')}</PageBanner>
                    <Tabs defaultValue="ledger" className="min-w-0">
                        <TabsList scrollHint className="flex h-auto w-full max-w-full flex-nowrap justify-start gap-1 overflow-x-auto rounded-2xl p-1 group-data-[orientation=horizontal]/tabs:h-auto [&>[data-slot=tabs-trigger]]:h-auto [&>[data-slot=tabs-trigger]]:flex-none [&>[data-slot=tabs-trigger]]:shrink-0 [&>[data-slot=tabs-trigger]]:whitespace-nowrap sm:inline-flex sm:w-fit sm:gap-0 sm:rounded-full sm:p-[3px] sm:[&>[data-slot=tabs-trigger]]:h-[calc(100%-1px)] sm:group-data-[orientation=horizontal]/tabs:h-8">
                            <TabsTrigger value="ledger">{ui(t, 'tab.ledger')}</TabsTrigger>
                            <TabsTrigger value="eligible">{ui(t, 'tab.eligible')}</TabsTrigger>
                            <TabsTrigger value="config">{ui(t, 'tab.config')}</TabsTrigger>
                        </TabsList>
                        <TabsContent value="ledger" className="min-w-0">
                            <DataTable<DocumentStamp> columns={columns} data={stamps.rows} pagination={stamps.pagination} onPageChange={stamps.table.setPage} onPageSizeChange={stamps.table.onPageSizeChange} onSearchChange={noop} hideSearch filters={stamps.filters} filterFields={FILTER_FIELDS} onFilterChange={stamps.applyFilters} onResetFilters={stamps.reset} onAdd={can('emeterai.stamp') ? () => openNew(null) : undefined} isLoading={stamps.query.isLoading} emptyState={ui(t, stamps.query.isLoading ? 'loading' : 'empty')} getExtraActionItems={extraActions} />
                        </TabsContent>
                        <TabsContent value="eligible" className="space-y-3">
                            <p className="text-sm text-muted-foreground">{ui(t, 'eligible.description')}</p>
                            {eligible.length === 0 ? (
                                <p className={CARD}>{ui(t, eligibleQuery.isLoading ? 'eligible.loading' : 'eligible.empty')}</p>
                            ) : (
                                <div className="grid gap-2 md:grid-cols-2">
                                    {eligible.map((document) => (
                                        <article key={`${document.stampable_type}:${document.stampable_id}`} className={`${CARD} flex flex-wrap items-center justify-between gap-3`}>
                                            <div className="min-w-0 space-y-0.5">
                                                <p className="font-medium">{document.document_number}</p>
                                                <p className={MUTED}>{ui(t, `type.${documentTypeKey(document.stampable_type)}`)} · {formatDate(document.document_date, { fallback: '—' })}</p>
                                                <p className="text-sm font-medium tabular-nums">{formatCurrency(document.nominal_amount_idr)}</p>
                                                <Badge variant={document.is_mandatory_by_threshold ? 'warning' : 'outline'}>{ui(t, document.is_mandatory_by_threshold ? 'badge.mandatory' : 'badge.voluntary')}</Badge>
                                            </div>
                                            <Button size="sm" variant="secondary" disabled={!can('emeterai.stamp')} onClick={() => openNew(document)}>{ui(t, 'action.use')}</Button>
                                        </article>
                                    ))}
                                </div>
                            )}
                        </TabsContent>
                        <TabsContent value="config"><ConfigTab /></TabsContent>
                    </Tabs>
                </div>
            </AppLayout>
            {newOpen ? (
                <NewStampDialog eligible={eligible} initialDocument={prefill} isSaving={stampMutation.isPending} onClose={() => { setNewOpen(false); setPrefill(null); }} onSubmit={(type, id, uploadId) => stampMutation.mutate({ stampable_type: type, stampable_id: id, upload_id: uploadId })} />
            ) : null}
            {voidTarget ? (
                <VoidStampDialog stamp={voidTarget} isSaving={voidMutation.isPending} onClose={() => setVoidTarget(null)} onSubmit={(reason) => voidMutation.mutate({ ulid: voidTarget.ulid, reason })} />
            ) : null}
        </>
    );
}

export default EmeteraiPage;

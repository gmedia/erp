'use client';

import {
    BpaRuleDialog,
    bpaText,
    type BpaActionConfig,
    type BpaCatalog,
    type BpaExecution,
    type BpaRule,
    type BpaRulePayload,
} from '@/components/bpa-rules/BpaRuleDialog';
import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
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
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { formatDateTime } from '@/utils/formatters';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import { Plus, RefreshCw } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

const API = '/api/bpa-rules';
const PER_PAGE = 15;

function humanizeEventName(eventName: string): string {
    const text = eventName.replace(/[._]+/g, ' ').trim();

    return text.charAt(0).toUpperCase() + text.slice(1);
}

function eventLabelKey(eventName: string): string {
    return `event.${eventName.replace(/\./g, '_')}`;
}

function bpaEventLabel(ui: (key: string) => string, eventName: string): string {
    const key = eventLabelKey(eventName);
    const translated = ui(key);

    return translated === `bpa_rules.ui.${key}`
        ? humanizeEventName(eventName)
        : translated;
}

// prettier-ignore
function payloadTemplate(catalog: BpaCatalog, eventName: string): string {
    const fields = catalog.events.find((event) => event.event_name === eventName)?.fields ?? [];
    return JSON.stringify(Object.fromEntries(fields.map((field) => [field, ''])), null, 2);
}

// prettier-ignore
function DryRunDialog({ entity, catalog, onClose }: Readonly<{ entity: BpaRule; catalog: BpaCatalog; onClose: () => void }>) {
    const { t } = useTranslation();
    const ui = (key: string, params?: Record<string, string>) => bpaText(t, key, params);
    const [payloadText, setPayloadText] = useState(() => payloadTemplate(catalog, entity.event_name));
    const [result, setResult] = useState<{ matched: boolean; actions: BpaActionConfig[] } | null>(null);
    const run = useMutation({
        mutationFn: async (payload: Record<string, unknown>) => (await axios.post(`${API}/${entity.ulid}/dry-run`, { payload })).data.data as { matched: boolean; actions: BpaActionConfig[] },
        onSuccess: (data) => setResult(data),
        onError: (error) => handleApiError(error, ui('dry_run.failed')),
    });
    const submit = () => {
        try {
            const parsed: unknown = JSON.parse(payloadText);
            if (parsed === null || typeof parsed !== 'object' || Array.isArray(parsed)) {
                toast.error(ui('dry_run.invalid_json'));
                return;
            }
            run.mutate(parsed as Record<string, unknown>);
        } catch {
            toast.error(ui('dry_run.invalid_json'));
        }
    };
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent mobileFullscreen className="max-h-[90vh] overflow-y-auto sm:max-w-lg" data-testid="bpa-dry-run-dialog">
                <DialogHeader>
                    <DialogTitle>{ui('dry_run.title')}</DialogTitle>
                    <DialogDescription>{ui('dry_run.description')}</DialogDescription>
                </DialogHeader>
                <div className="space-y-3">
                    <div className="space-y-1.5">
                        <Label htmlFor="bpa-dry-run-payload">{ui('dry_run.payload')}</Label>
                        <Textarea id="bpa-dry-run-payload" rows={8} value={payloadText} className="font-mono text-xs" onChange={(event) => setPayloadText(event.target.value)} />
                        <p className="text-xs text-muted-foreground">{ui('dry_run.payload_hint', { event: entity.event_name })}</p>
                    </div>
                    {result ? (
                        <div className="space-y-2 rounded-lg bg-card p-3" data-testid="bpa-dry-run-result">
                            <Badge variant={result.matched ? 'success' : 'outline'}>{ui(result.matched ? 'dry_run.matched' : 'dry_run.not_matched')}</Badge>
                            {result.matched ? (
                                <div className="space-y-1">
                                    <p className="text-xs font-medium text-muted-foreground">{ui('dry_run.actions')}</p>
                                    {result.actions.length === 0 ? <p className="text-sm">{ui('dry_run.no_actions')}</p> : (
                                        <ul className="space-y-1">{result.actions.map((action, index) => <li key={`${action.type}-${index}`} className="rounded-md bg-secondary px-2 py-1 text-xs">{ui(`action_type.${action.type}`)} · <code>{JSON.stringify(action)}</code></li>)}</ul>
                                    )}
                                </div>
                            ) : null}
                        </div>
                    ) : null}
                </div>
                <DialogFooter>
                    <Button type="button" variant="secondary" onClick={onClose} disabled={run.isPending}>{ui('dry_run.close')}</Button>
                    <Button type="button" onClick={submit} disabled={run.isPending} data-testid="bpa-dry-run-submit">{ui(run.isPending ? 'dry_run.running' : 'dry_run.run')}</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

// prettier-ignore
function executionVariant(status: string): BadgeVariant {
    if (status === 'executed') return 'success';
    if (status === 'skipped_conditions') return 'warning';
    if (status === 'failed') return 'destructive-soft';
    if (status === 'queued') return 'info';
    return 'neutral';
}

// prettier-ignore
function ExecutionsSheet({ entity, onClose }: Readonly<{ entity: BpaRule; onClose: () => void }>) {
    const { t } = useTranslation();
    const ui = (key: string, params?: Record<string, string>) => bpaText(t, key, params);
    const executions = useQuery({
        queryKey: ['bpa-rule-executions', entity.ulid],
        queryFn: async () => ((await axios.get(`${API}/${entity.ulid}/executions`, { params: { per_page: 50 } })).data.data ?? []) as BpaExecution[],
    });
    const items = executions.data ?? [];
    const state = executions.isLoading ? ui('executions.loading') : executions.isError ? ui('executions.load_failed') : items.length === 0 ? ui('executions.empty') : null;
    return (
        <Sheet open onOpenChange={(open) => !open && onClose()}>
            <SheetContent className="w-full sm:max-w-md" data-testid="bpa-executions-sheet">
                <SheetHeader>
                    <SheetTitle>{ui('executions.title')}</SheetTitle>
                    <SheetDescription>{ui('executions.description', { name: entity.name })}</SheetDescription>
                </SheetHeader>
                <div className="min-h-0 flex-1 space-y-2 overflow-y-auto px-4 pb-4">
                    {state !== null ? <p className="py-6 text-center text-sm text-muted-foreground">{state}</p> : items.map((execution) => (
                        <article key={execution.ulid} className="min-w-0 space-y-1.5 rounded-lg bg-card p-3" data-testid="bpa-execution-row" data-status={execution.status}>
                            <div className="flex items-start justify-between gap-2">
                                <p className="min-w-0 truncate text-sm font-medium" title={execution.event_name}>{bpaEventLabel(ui, execution.event_name)}</p>
                                <Badge variant={executionVariant(execution.status)}>{ui(`executions.status.${execution.status}`)}</Badge>
                            </div>
                            <p className="truncate text-xs text-muted-foreground tabular-nums">{ui('executions.idempotency_key')}: {execution.event_idempotency_key}</p>
                            {execution.subject_ulid ? <p className="truncate text-xs text-muted-foreground">{ui('executions.subject')}: {execution.subject_type?.split('\\').pop() ?? ''} · {execution.subject_ulid}</p> : null}
                            {execution.actions_summary_json ? <p className="truncate text-xs text-muted-foreground">{ui('executions.actions_summary')}: <code>{JSON.stringify(execution.actions_summary_json)}</code></p> : null}
                            {execution.error_message ? <p className="text-xs break-words text-destructive-foreground">{ui('executions.error')}: {execution.error_message}</p> : null}
                            <p className="text-xs text-muted-foreground tabular-nums">{execution.executed_at ? formatDateTime(execution.executed_at) : '—'}</p>
                        </article>
                    ))}
                </div>
            </SheetContent>
        </Sheet>
    );
}

// prettier-ignore
export default function BpaRulesPage() {
    const { t } = useTranslation();
    const ui = (key: string, params?: Record<string, string>) => bpaText(t, key, params);
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const canView = can('bpa_rule');
    const canCreate = can('bpa_rule.create');
    const canEdit = can('bpa_rule.edit');
    const canDelete = can('bpa_rule.delete');
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(PER_PAGE);
    const [search, setSearch] = useState('');
    const [dialogOpen, setDialogOpen] = useState(false);
    const [editing, setEditing] = useState<BpaRule | null>(null);
    const [dryRunTarget, setDryRunTarget] = useState<BpaRule | null>(null);
    const [executionsFor, setExecutionsFor] = useState<BpaRule | null>(null);
    const [deleteTarget, setDeleteTarget] = useState<BpaRule | null>(null);
    const rulesQuery = useQuery({
        queryKey: ['bpa-rules', page, perPage, search],
        enabled: canView,
        queryFn: async () => (await axios.get(API, { params: { page, per_page: perPage, search: search || undefined } })).data as { data: BpaRule[]; meta: { current_page: number; per_page: number; total: number; last_page: number } },
    });
    const catalogQuery = useQuery({
        queryKey: ['bpa-rules-catalog'],
        enabled: canView,
        staleTime: Infinity,
        queryFn: async () => (await axios.get(`${API}/catalog`)).data.data as BpaCatalog,
    });
    const save = useMutation({
        mutationFn: async ({ ulid, payload }: { ulid?: string; payload: BpaRulePayload }) => ulid ? (await axios.put(`${API}/${ulid}`, payload)).data : (await axios.post(API, payload)).data,
        onSuccess: (_data, variables) => {
            void queryClient.invalidateQueries({ queryKey: ['bpa-rules'] });
            toast.success(ui(variables.ulid ? 'toast.updated' : 'toast.created'));
            setDialogOpen(false);
            setEditing(null);
        },
        onError: (error) => handleApiError(error, ui('toast.save_failed')),
    });
    const remove = useMutation({
        mutationFn: async (ulid: string) => { await axios.delete(`${API}/${ulid}`); },
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['bpa-rules'] });
            toast.success(ui('toast.deleted'));
            setDeleteTarget(null);
        },
        onError: (error) => handleApiError(error, ui('toast.delete_failed')),
    });
    const rows = rulesQuery.data?.data ?? [];
    const meta = rulesQuery.data?.meta;
    const currentPage = meta?.current_page ?? page;
    const pageSize = meta?.per_page ?? perPage;
    const total = meta?.total ?? 0;
    const pagination = { page: currentPage, per_page: pageSize, total, last_page: meta?.last_page ?? 1, from: total === 0 ? 0 : (currentPage - 1) * pageSize + 1, to: Math.min(total, currentPage * pageSize) };
    const columns: ColumnDef<BpaRule>[] = [
        {
            accessorKey: 'name',
            enableSorting: false,
            header: () => <span>{ui('column.name')}</span>,
            cell: ({ row }) => (
                <div className="min-w-0 max-w-[32rem]">
                    <div className="font-medium break-words whitespace-normal text-foreground">
                        {row.original.name}
                    </div>
                    {row.original.branch ? (
                        <div className="truncate text-xs text-muted-foreground">
                            {row.original.branch.name}
                        </div>
                    ) : null}
                </div>
            ),
            meta: {
                headerLabel: { key: 'bpa_rules.ui.column.name', fallback: 'Rule' },
                mobile: 'title',
                mobileLabel: { key: 'bpa_rules.ui.column.name', fallback: 'Rule' },
            },
        },
        { id: 'event_name', header: () => <span>{ui('column.event')}</span>, cell: ({ row }) => <div className="flex flex-col items-start gap-0.5"><Badge variant="info">{bpaEventLabel(ui, row.original.event_name)}</Badge><span className="font-mono text-[11px] text-muted-foreground">{row.original.event_name}</span></div>, meta: { mobile: 'badge', mobileLabel: { key: 'bpa_rules.ui.column.event', fallback: 'Event' } } },
        { id: 'is_active', header: () => <span>{ui('column.status')}</span>, cell: ({ row }) => <Badge variant={row.original.is_active ? 'success' : 'neutral'}>{ui(row.original.is_active ? 'status.active' : 'status.inactive')}</Badge>, meta: { mobile: 'badge', mobileLabel: { key: 'bpa_rules.ui.column.status', fallback: 'Status' } } },
        { id: 'priority', header: () => <div className="text-right">{ui('column.priority')}</div>, cell: ({ row }) => <div className="text-right tabular-nums">{row.original.priority}</div>, meta: { numeric: true, align: 'right', mobile: 'detail', mobileLabel: { key: 'bpa_rules.ui.column.priority', fallback: 'Priority' } } },
        { id: 'actions', header: () => <span>{t('common.actions')}</span>, enableHiding: false, size: 56 },
    ];
    const extraActions = (rule: BpaRule): ReactNode[] => {
        const items: ReactNode[] = [];
        if (canEdit) items.push(<DropdownMenuItem key="edit" data-rule-ulid={rule.ulid} onClick={() => { setEditing(rule); setDialogOpen(true); }}>{ui('action.edit')}</DropdownMenuItem>);
        items.push(<DropdownMenuItem key="dry-run" onClick={() => setDryRunTarget(rule)}>{ui('action.dry_run')}</DropdownMenuItem>);
        items.push(<DropdownMenuItem key="executions" onClick={() => setExecutionsFor(rule)}>{ui('action.executions')}</DropdownMenuItem>);
        if (canDelete) items.push(<DropdownMenuItem key="delete" variant="destructive" onClick={() => setDeleteTarget(rule)}>{ui('action.delete')}</DropdownMenuItem>);
        return items;
    };
    return (
        <>
            <Helmet><title>{ui('title')}</title></Helmet>
            <AppLayout breadcrumbs={[{ title: t('menu.dashboard'), href: '/dashboard' }, { title: t('menu.bpa_rules'), href: '/bpa-rules' }]}>
                <div className="flex w-full min-w-0 flex-col gap-4 p-4 max-md:gap-3 max-md:px-2 max-md:py-2">
                    <PageHeader title={ui('title')} description={ui('description')} actions={
                        <div className="flex flex-wrap items-center gap-2">
                            <Button variant="secondary" onClick={() => { void rulesQuery.refetch(); }} disabled={!canView || rulesQuery.isFetching}><RefreshCw className="size-3.5" />{ui('refresh')}</Button>
                            {canCreate ? <Button onClick={() => { setEditing(null); setDialogOpen(true); }} disabled={!catalogQuery.data}><Plus className="size-3.5" />{ui('add')}</Button> : null}
                        </div>
                    } />
                    <PageBanner tone="info" title={ui('banner.title')}>{ui('banner.body')}</PageBanner>
                    {!canView ? <PageBanner tone="warning" title={ui('no_permission')} /> : (
                        <>
                            <Input value={search} onChange={(event) => { setSearch(event.target.value); setPage(1); }} placeholder={ui('search_placeholder')} aria-label={ui('search_placeholder')} className="max-w-sm rounded-lg" />
                            <div className="rounded-xl bg-card p-2">
                                <DataTable<BpaRule> columns={columns} data={rows} pagination={pagination} onPageChange={setPage} onPageSizeChange={(size) => { setPerPage(size); setPage(1); }} onSearchChange={() => undefined} onFilterChange={() => undefined} onResetFilters={() => undefined} isLoading={rulesQuery.isLoading} hideToolbar emptyState={ui(rulesQuery.isLoading ? 'loading' : rulesQuery.isError ? 'load_error' : 'empty')} getExtraActionItems={extraActions} />
                            </div>
                        </>
                    )}
                </div>
            </AppLayout>
            {dialogOpen && catalogQuery.data ? <BpaRuleDialog entity={editing} catalog={catalogQuery.data} isSaving={save.isPending} onClose={() => { setDialogOpen(false); setEditing(null); }} onSubmit={(payload) => save.mutate({ ulid: editing?.ulid, payload })} /> : null}
            {dryRunTarget && catalogQuery.data ? <DryRunDialog entity={dryRunTarget} catalog={catalogQuery.data} onClose={() => setDryRunTarget(null)} /> : null}
            {executionsFor ? <ExecutionsSheet entity={executionsFor} onClose={() => setExecutionsFor(null)} /> : null}
            <DeleteConfirmationDialog<BpaRule> open={deleteTarget !== null} onOpenChange={(open) => !open && setDeleteTarget(null)} item={deleteTarget} onConfirm={() => { if (deleteTarget) remove.mutate(deleteTarget.ulid); }} isLoading={remove.isPending} title={ui('delete.title')} getDeleteMessage={(rule) => ui('delete.message', { name: rule.name })} />
        </>
    );
};

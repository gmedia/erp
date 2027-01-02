'use client';

import { DataTablePagination } from '@/components/common/DataTablePagination';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { useIsMobile } from '@/hooks/use-mobile';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { toDateInputValue } from '@/utils/date-format';
import { handleApiError } from '@/utils/errorHandling';
import { formatDate, formatNumber } from '@/utils/formatters';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { MoreHorizontal, Plus, RefreshCw } from 'lucide-react';
import { useMemo, useState, type FormEvent, type ReactNode } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';
import * as z from 'zod';

const API = '/api/plm-eco';
const BOM_API = '/api/boms';
const ALL = 'all';
const NONE = 'none';
const PER_PAGE = 15;
const DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/;

const STATUSES = [
    'draft',
    'submitted',
    'approved',
    'applied',
    'rejected',
] as const;
const CHANGE_REASONS = [
    'cost_reduction',
    'quality_fix',
    'material_substitution',
    'regulatory',
    'process_yield',
] as const;
const IN_FLIGHT_POLICIES = ['keep_snapshot', 'hold_for_review'] as const;

const STATUS_VARIANTS: Record<string, BadgeVariant> = {
    draft: 'neutral',
    submitted: 'warning',
    approved: 'info',
    applied: 'success',
    rejected: 'destructive-soft',
};

const POLICY_VARIANTS: Record<string, BadgeVariant> = {
    keep_snapshot: 'outline',
    hold_for_review: 'warning',
};

const ecoFormSchema = z.object({
    eco_number: z
        .string()
        .trim()
        .min(1, { message: 'plm_eco.ui.validation.required' })
        .max(60),
    bom_header_id: z
        .string()
        .min(1, { message: 'plm_eco.ui.validation.bom_required' }),
    source_bom_version_id: z.string(),
    target_bom_version_id: z
        .string()
        .min(1, { message: 'plm_eco.ui.validation.bom_required' }),
    title: z
        .string()
        .trim()
        .min(1, { message: 'plm_eco.ui.validation.required' })
        .max(180),
    change_reason: z
        .string()
        .min(1, { message: 'plm_eco.ui.validation.required' }),
    effective_date: z.string().regex(DATE_PATTERN, {
        message: 'plm_eco.ui.validation.effective_date',
    }),
    in_flight_wo_policy: z
        .string()
        .min(1, { message: 'plm_eco.ui.validation.required' }),
    impact_summary: z.string(),
});

interface BomVersionRef {
    id: number;
    ulid: string;
    bom_header_id: number;
    version_number: number;
    status: string;
    effective_from: string | null;
    effective_to: string | null;
}

interface BomHeaderRef {
    id: number;
    ulid: string;
    company_id: number | null;
    branch_id: number | null;
    finished_product_id: number;
    code: string;
    name: string;
}

interface EcoImpact {
    id: number;
    ulid: string;
    production_order_id: number;
    disposition: string;
    notes: string | null;
    production_order: {
        id: number;
        ulid: string;
        order_number: string;
        status: string;
        product_id: number;
    } | null;
}

interface DiffLine {
    id: number;
    raw_material_id: number;
    quantity: string;
    waste_percentage: string;
    unit_id: number;
    sequence: number;
    notes: string | null;
}

interface EcoDiff {
    source_bom_version_id: number | null;
    target_bom_version_id: number | null;
    added: DiffLine[];
    removed: DiffLine[];
    changed: Array<{
        raw_material_id: number;
        from: DiffLine;
        to: DiffLine;
    }>;
    unchanged: DiffLine[];
}

interface EngineeringChangeOrder {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number | null;
    eco_number: string;
    bom_header_id: number;
    bom_header: BomHeaderRef | null;
    source_bom_version_id: number | null;
    target_bom_version_id: number;
    source_version: BomVersionRef | null;
    target_version: BomVersionRef | null;
    title: string;
    change_reason: string;
    impact_summary: string | null;
    effective_date: string;
    in_flight_wo_policy: string;
    status: string;
    requested_by: number | null;
    approved_by: number | null;
    applied_by: number | null;
    approved_at: string | null;
    applied_at: string | null;
    rejection_reason: string | null;
    created_at: string | null;
    updated_at: string | null;
    impacts: EcoImpact[];
    diff?: EcoDiff;
    bom_diff?: EcoDiff;
}

interface EcoListResponse {
    data: EngineeringChangeOrder[];
    meta: {
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
    };
}

interface BomLineItem {
    id: number;
    raw_material_id: number;
    raw_material: { id: number; code: string; name: string };
    quantity: string;
    waste_percentage: string;
    unit_id: number | null;
    unit: { id: number; name: string } | null;
    sequence: number;
    notes: string | null;
}

interface BomVersionItem {
    id: number;
    ulid: string;
    version_number: number;
    status: string;
    effective_from: string | null;
    effective_to: string | null;
    lines: BomLineItem[];
}

interface BomListItem {
    id: number;
    ulid: string;
    code: string;
    name: string;
    finished_product: { id: number; code: string; name: string } | null;
    active_version_number: number | null;
    versions: BomVersionItem[];
}

interface EcoFormState {
    eco_number: string;
    bom_header_id: string;
    source_bom_version_id: string;
    target_bom_version_id: string;
    title: string;
    change_reason: string;
    effective_date: string;
    in_flight_wo_policy: string;
    impact_summary: string;
}

interface EcoPayload {
    eco_number: string;
    bom_header_id: number;
    source_bom_version_id: number | null;
    target_bom_version_id: number;
    title: string;
    change_reason: string;
    impact_summary: string | null;
    effective_date: string;
    in_flight_wo_policy: string;
}

type T = (key: string, params?: Record<string, string>) => string;

const ui = (t: T, key: string, params?: Record<string, string>) =>
    t(`plm_eco.ui.${key}`, params);

function suggestEcoNumber(): string {
    const year = new Date().getFullYear();
    const suffix = String(Date.now() % 100000).padStart(5, '0');

    return `ECO-${year}-${suffix}`;
}

function emptyForm(): EcoFormState {
    return {
        eco_number: suggestEcoNumber(),
        bom_header_id: '',
        source_bom_version_id: NONE,
        target_bom_version_id: '',
        title: '',
        change_reason: 'cost_reduction',
        effective_date: toDateInputValue(new Date()),
        in_flight_wo_policy: 'keep_snapshot',
        impact_summary: '',
    };
}

function formFromEco(eco: EngineeringChangeOrder): EcoFormState {
    return {
        eco_number: eco.eco_number,
        bom_header_id: String(eco.bom_header_id),
        source_bom_version_id:
            eco.source_bom_version_id === null
                ? NONE
                : String(eco.source_bom_version_id),
        target_bom_version_id: String(eco.target_bom_version_id),
        title: eco.title,
        change_reason: eco.change_reason,
        effective_date: eco.effective_date,
        in_flight_wo_policy: eco.in_flight_wo_policy,
        impact_summary: eco.impact_summary ?? '',
    };
}

function countText(value: number | undefined): string {
    return value === undefined ? '—' : String(value);
}

function statusLabel(t: T, status: string): string {
    return STATUSES.some((item) => item === status)
        ? ui(t, `status.${status}`)
        : status;
}

function policyLabel(t: T, policy: string): string {
    return policy === 'keep_snapshot' || policy === 'hold_for_review'
        ? ui(t, `policy.${policy}`)
        : policy;
}

function versionStatusLabel(t: T, status: string): string {
    return status === 'draft' || status === 'active' || status === 'archived'
        ? ui(t, `version_status.${status}`)
        : status;
}

function materialLabel(
    id: number,
    materialNames: Record<number, string>,
): string {
    const name = materialNames[id];

    return name ? `${name} (#${id})` : `#${id}`;
}

function formatLineQuantity(value: string): string {
    return formatNumber(value, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 4,
    });
}

function formatLineWaste(value: string): string {
    return `${formatNumber(value, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    })}%`;
}

function orderStatusLabel(t: T, status: string | null | undefined): string {
    if (!status) {
        return '—';
    }

    const key = `plm_eco.ui.order_status.${status}`;
    const translated = t(key);

    return translated === key ? status : translated;
}

function lineSummary(line: DiffLine, t: T): string {
    const parts = [
        `${ui(t, 'detail.quantity')} ${formatLineQuantity(line.quantity)}`,
        `${ui(t, 'detail.waste')} ${formatLineWaste(line.waste_percentage)}`,
        `${ui(t, 'detail.unit')} #${line.unit_id}`,
        `${ui(t, 'detail.sequence')} ${line.sequence}`,
    ];

    if (line.notes) {
        parts.push(`${ui(t, 'detail.notes')}: ${line.notes}`);
    }

    return parts.join(' · ');
}

async function fetchEcoTotal(
    params: Record<string, string | number>,
): Promise<number> {
    const response = await axios.get(API, {
        params: { ...params, per_page: 1 },
    });

    return (response.data as { meta?: { total?: number } }).meta?.total ?? 0;
}

function FieldError({ message }: Readonly<{ message?: string }>) {
    if (!message) {
        return null;
    }

    return <p className="text-xs text-destructive-foreground">{message}</p>;
}

function KpiCard({
    label,
    value,
    testId,
}: Readonly<{ label: string; value: string; testId: string }>) {
    return (
        <Card
            className="min-w-0 gap-2 overflow-hidden py-4"
            data-testid={testId}
        >
            <CardHeader className="px-4">
                <CardTitle className="text-sm font-medium text-muted-foreground">
                    {label}
                </CardTitle>
            </CardHeader>
            <CardContent className="min-w-0 px-4">
                <p
                    className="text-3xl font-semibold tabular-nums"
                    data-testid={`${testId}-value`}
                >
                    {value}
                </p>
            </CardContent>
        </Card>
    );
}

function DetailField({
    label,
    children,
}: Readonly<{ label: string; children: ReactNode }>) {
    return (
        <div className="min-w-0 space-y-1 rounded-lg bg-secondary p-3">
            <p className="text-xs text-muted-foreground">{label}</p>
            <div className="text-sm break-words">{children}</div>
        </div>
    );
}

function DiffLinesTable({
    lines,
    materialNames,
    t,
}: Readonly<{
    lines: DiffLine[];
    materialNames: Record<number, string>;
    t: T;
}>) {
    return (
        <Table>
            <TableHeader>
                <TableRow>
                    <TableHead>{ui(t, 'detail.material')}</TableHead>
                    <TableHead className="text-right">
                        {ui(t, 'detail.quantity')}
                    </TableHead>
                    <TableHead className="text-right">
                        {ui(t, 'detail.waste')}
                    </TableHead>
                    <TableHead className="text-right">
                        {ui(t, 'detail.unit')}
                    </TableHead>
                    <TableHead className="text-right">
                        {ui(t, 'detail.sequence')}
                    </TableHead>
                    <TableHead>{ui(t, 'detail.notes')}</TableHead>
                </TableRow>
            </TableHeader>
            <TableBody>
                {lines.map((line) => (
                    <TableRow key={line.id}>
                        <TableCell>
                            {materialLabel(line.raw_material_id, materialNames)}
                        </TableCell>
                        <TableCell className="text-right tabular-nums">
                            {formatLineQuantity(line.quantity)}
                        </TableCell>
                        <TableCell className="text-right tabular-nums">
                            {formatLineWaste(line.waste_percentage)}
                        </TableCell>
                        <TableCell className="text-right tabular-nums">
                            #{line.unit_id}
                        </TableCell>
                        <TableCell className="text-right tabular-nums">
                            {line.sequence}
                        </TableCell>
                        <TableCell>{line.notes ?? '—'}</TableCell>
                    </TableRow>
                ))}
            </TableBody>
        </Table>
    );
}

function EcoDetailDialog({
    ulid,
    onClose,
    materialNames,
    bomById,
    t,
}: Readonly<{
    ulid: string | null;
    onClose: () => void;
    materialNames: Record<number, string>;
    bomById: Record<number, BomListItem>;
    t: T;
}>) {
    const detailQuery = useQuery<EngineeringChangeOrder>({
        queryKey: ['plm-eco-detail', ulid],
        enabled: ulid !== null,
        queryFn: async () => {
            const response = await axios.get(`${API}/${ulid}`);

            return response.data.data as EngineeringChangeOrder;
        },
    });
    const detail = detailQuery.data;
    const bom = detail ? bomById[detail.bom_header_id] : undefined;
    const diff = detail?.bom_diff ?? detail?.diff;
    const today = toDateInputValue(new Date());

    return (
        <Dialog
            open={ulid !== null}
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
        >
            <DialogContent
                mobileFullscreen
                className="max-h-[90vh] overflow-y-auto sm:max-w-3xl"
                data-testid="plm-eco-detail-dialog"
            >
                <DialogHeader>
                    <DialogTitle>
                        {detail
                            ? `${detail.eco_number} · ${detail.title}`
                            : ui(t, 'detail.title')}
                    </DialogTitle>
                    <DialogDescription>
                        {ui(t, 'detail.description')}
                    </DialogDescription>
                </DialogHeader>

                {detailQuery.isLoading ? (
                    <p className="py-6 text-center text-sm text-muted-foreground">
                        {ui(t, 'detail.loading')}
                    </p>
                ) : detailQuery.isError || !detail ? (
                    <p className="py-6 text-center text-sm text-destructive-foreground">
                        {ui(t, 'detail.load_error')}
                    </p>
                ) : (
                    <Tabs defaultValue="overview" className="min-w-0">
                        <TabsList
                            scrollHint
                            className="max-w-full justify-start overflow-x-auto [&>[data-slot=tabs-trigger]]:shrink-0"
                        >
                            <TabsTrigger value="overview">
                                {ui(t, 'detail.overview')}
                            </TabsTrigger>
                            <TabsTrigger value="diff">
                                {ui(t, 'detail.diff_tab')}
                            </TabsTrigger>
                            <TabsTrigger value="impacts">
                                {ui(t, 'detail.impacts_tab')}
                            </TabsTrigger>
                        </TabsList>

                        <TabsContent
                            value="overview"
                            className="min-w-0 space-y-3"
                        >
                            <div className="flex flex-wrap items-center gap-2">
                                <Badge
                                    variant={
                                        STATUS_VARIANTS[detail.status] ??
                                        'neutral'
                                    }
                                >
                                    {statusLabel(t, detail.status)}
                                </Badge>
                                <span className="text-sm text-muted-foreground">
                                    {detail.eco_number}
                                </span>
                            </div>
                            {detail.status === 'approved' &&
                            detail.effective_date > today ? (
                                <PageBanner
                                    tone="info"
                                    title={ui(t, 'detail.future_apply_note')}
                                />
                            ) : null}
                            <div className="grid gap-3 sm:grid-cols-2">
                                <DetailField label={ui(t, 'detail.bom')}>
                                    {detail.bom_header
                                        ? `${detail.bom_header.code} · ${detail.bom_header.name}`
                                        : '—'}
                                </DetailField>
                                <DetailField label={ui(t, 'detail.product')}>
                                    {bom?.finished_product
                                        ? `${bom.finished_product.code} · ${bom.finished_product.name}`
                                        : '—'}
                                </DetailField>
                                <DetailField
                                    label={ui(t, 'detail.source_version')}
                                >
                                    {detail.source_version
                                        ? `v${detail.source_version.version_number}`
                                        : '—'}
                                </DetailField>
                                <DetailField
                                    label={ui(t, 'detail.target_version')}
                                >
                                    {detail.target_version
                                        ? `v${detail.target_version.version_number}`
                                        : '—'}
                                </DetailField>
                                <DetailField
                                    label={ui(t, 'detail.effective_date')}
                                >
                                    <span className="tabular-nums">
                                        {formatDate(detail.effective_date, {
                                            fallback: '—',
                                        })}
                                    </span>
                                </DetailField>
                                <DetailField label={ui(t, 'detail.reason')}>
                                    {ui(t, `reason.${detail.change_reason}`)}
                                </DetailField>
                                <DetailField label={ui(t, 'detail.policy')}>
                                    {policyLabel(t, detail.in_flight_wo_policy)}
                                </DetailField>
                                {detail.rejection_reason ? (
                                    <DetailField
                                        label={ui(t, 'detail.rejection_reason')}
                                    >
                                        {detail.rejection_reason}
                                    </DetailField>
                                ) : null}
                            </div>
                            <DetailField label={ui(t, 'detail.impact_summary')}>
                                {detail.impact_summary ?? '—'}
                            </DetailField>
                        </TabsContent>

                        <TabsContent value="diff" className="min-w-0 space-y-4">
                            {diff ? (
                                <>
                                    <div className="flex flex-wrap gap-2">
                                        <Badge variant="success">
                                            {`${ui(t, 'detail.added')}: ${diff.added.length}`}
                                        </Badge>
                                        <Badge variant="destructive-soft">
                                            {`${ui(t, 'detail.removed')}: ${diff.removed.length}`}
                                        </Badge>
                                        <Badge variant="warning">
                                            {`${ui(t, 'detail.changed')}: ${diff.changed.length}`}
                                        </Badge>
                                        <Badge variant="outline">
                                            {`${ui(t, 'detail.unchanged')}: ${diff.unchanged.length}`}
                                        </Badge>
                                    </div>
                                    {diff.added.length === 0 &&
                                    diff.removed.length === 0 &&
                                    diff.changed.length === 0 ? (
                                        <p className="text-sm text-muted-foreground">
                                            {ui(t, 'detail.no_changes')}
                                        </p>
                                    ) : (
                                        <div className="min-w-0 space-y-4">
                                            {diff.added.length > 0 ? (
                                                <div className="min-w-0 space-y-2">
                                                    <p className="text-sm font-semibold">
                                                        {ui(t, 'detail.added')}
                                                    </p>
                                                    <DiffLinesTable
                                                        lines={diff.added}
                                                        materialNames={
                                                            materialNames
                                                        }
                                                        t={t}
                                                    />
                                                </div>
                                            ) : null}
                                            {diff.removed.length > 0 ? (
                                                <div className="min-w-0 space-y-2">
                                                    <p className="text-sm font-semibold">
                                                        {ui(
                                                            t,
                                                            'detail.removed',
                                                        )}
                                                    </p>
                                                    <DiffLinesTable
                                                        lines={diff.removed}
                                                        materialNames={
                                                            materialNames
                                                        }
                                                        t={t}
                                                    />
                                                </div>
                                            ) : null}
                                            {diff.changed.length > 0 ? (
                                                <div className="min-w-0 space-y-2">
                                                    <p className="text-sm font-semibold">
                                                        {ui(
                                                            t,
                                                            'detail.changed',
                                                        )}
                                                    </p>
                                                    <Table>
                                                        <TableHeader>
                                                            <TableRow>
                                                                <TableHead>
                                                                    {ui(
                                                                        t,
                                                                        'detail.material',
                                                                    )}
                                                                </TableHead>
                                                                <TableHead className="text-right">
                                                                    {ui(
                                                                        t,
                                                                        'detail.from',
                                                                    )}
                                                                </TableHead>
                                                                <TableHead className="text-right">
                                                                    {ui(
                                                                        t,
                                                                        'detail.to',
                                                                    )}
                                                                </TableHead>
                                                            </TableRow>
                                                        </TableHeader>
                                                        <TableBody>
                                                            {diff.changed.map(
                                                                (change) => (
                                                                    <TableRow
                                                                        key={`${change.raw_material_id}-changed`}
                                                                    >
                                                                        <TableCell>
                                                                            {materialLabel(
                                                                                change.raw_material_id,
                                                                                materialNames,
                                                                            )}
                                                                        </TableCell>
                                                                        <TableCell className="text-right tabular-nums">
                                                                            {lineSummary(
                                                                                change.from,
                                                                                t,
                                                                            )}
                                                                        </TableCell>
                                                                        <TableCell className="text-right tabular-nums">
                                                                            {lineSummary(
                                                                                change.to,
                                                                                t,
                                                                            )}
                                                                        </TableCell>
                                                                    </TableRow>
                                                                ),
                                                            )}
                                                        </TableBody>
                                                    </Table>
                                                </div>
                                            ) : null}
                                        </div>
                                    )}
                                </>
                            ) : (
                                <p className="text-sm text-muted-foreground">
                                    {ui(t, 'detail.no_changes')}
                                </p>
                            )}
                        </TabsContent>

                        <TabsContent
                            value="impacts"
                            className="min-w-0 space-y-3"
                        >
                            {detail.impacts.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    {ui(t, 'detail.impacts_empty')}
                                </p>
                            ) : (
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>
                                                {ui(t, 'detail.order_number')}
                                            </TableHead>
                                            <TableHead>
                                                {ui(t, 'detail.order_status')}
                                            </TableHead>
                                            <TableHead>
                                                {ui(t, 'detail.disposition')}
                                            </TableHead>
                                            <TableHead>
                                                {ui(t, 'detail.notes')}
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {detail.impacts.map((impact) => (
                                            <TableRow key={impact.ulid}>
                                                <TableCell>
                                                    {impact.production_order
                                                        ?.order_number ??
                                                        `#${impact.production_order_id}`}
                                                </TableCell>
                                                <TableCell>
                                                    {orderStatusLabel(
                                                        t,
                                                        impact.production_order
                                                            ?.status,
                                                    )}
                                                </TableCell>
                                                <TableCell>
                                                    <Badge
                                                        variant={
                                                            POLICY_VARIANTS[
                                                                impact
                                                                    .disposition
                                                            ] ?? 'outline'
                                                        }
                                                    >
                                                        {policyLabel(
                                                            t,
                                                            impact.disposition,
                                                        )}
                                                    </Badge>
                                                </TableCell>
                                                <TableCell>
                                                    {impact.notes ?? '—'}
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            )}
                        </TabsContent>
                    </Tabs>
                )}

                <DialogFooter>
                    <Button type="button" variant="secondary" onClick={onClose}>
                        {ui(t, 'action.close')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export default function PlmEcoPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const isMobile = useIsMobile();
    const canView = can('plm_eco');
    const canCreate = can('plm_eco.create');
    const canEdit = can('plm_eco.edit');
    const canApprove = can('plm_eco.approve');
    const canApply = can('plm_eco.apply');
    const canDelete = can('plm_eco.delete');

    const [statusFilter, setStatusFilter] = useState<string>(ALL);
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(PER_PAGE);
    const [createOpen, setCreateOpen] = useState(false);
    const [editing, setEditing] = useState<EngineeringChangeOrder | null>(null);
    const [form, setForm] = useState<EcoFormState>(() => emptyForm());
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [detailUlid, setDetailUlid] = useState<string | null>(null);
    const [rejectTarget, setRejectTarget] =
        useState<EngineeringChangeOrder | null>(null);
    const [rejectReason, setRejectReason] = useState('');
    const [deleteTarget, setDeleteTarget] =
        useState<EngineeringChangeOrder | null>(null);

    const trimmedSearch = search.trim();
    const listParams: Record<string, string | number> = {
        page,
        per_page: perPage,
    };
    if (statusFilter !== ALL) {
        listParams.status = statusFilter;
    }
    if (trimmedSearch !== '') {
        listParams.search = trimmedSearch;
    }

    const countsQuery = useQuery({
        queryKey: ['plm-eco-counts'],
        enabled: canView,
        queryFn: async () => {
            const [total, draft, submitted, approved, applied] =
                await Promise.all([
                    fetchEcoTotal({}),
                    fetchEcoTotal({ status: 'draft' }),
                    fetchEcoTotal({ status: 'submitted' }),
                    fetchEcoTotal({ status: 'approved' }),
                    fetchEcoTotal({ status: 'applied' }),
                ]);

            return {
                total,
                pending: draft + submitted,
                approved,
                applied,
            };
        },
    });

    const listQuery = useQuery<EcoListResponse>({
        queryKey: ['plm-eco', page, perPage, statusFilter, trimmedSearch],
        enabled: canView,
        queryFn: async () => {
            const response = await axios.get(API, { params: listParams });

            return response.data as EcoListResponse;
        },
    });

    const bomsQuery = useQuery<BomListItem[]>({
        queryKey: ['plm-eco-bom-options'],
        enabled: canView && (createOpen || detailUlid !== null),
        queryFn: async () => {
            const response = await axios.get(BOM_API, {
                params: { per_page: 100 },
            });

            return (response.data as { data?: BomListItem[] }).data ?? [];
        },
    });

    const boms = useMemo(() => bomsQuery.data ?? [], [bomsQuery.data]);
    const bomById = useMemo(() => {
        const map: Record<number, BomListItem> = {};
        for (const bom of boms) {
            map[bom.id] = bom;
        }

        return map;
    }, [boms]);
    const materialNames = useMemo(() => {
        const names: Record<number, string> = {};
        for (const bom of boms) {
            for (const version of bom.versions) {
                for (const line of version.lines) {
                    names[line.raw_material_id] =
                        `${line.raw_material.code} ${line.raw_material.name}`;
                }
            }
        }

        return names;
    }, [boms]);

    const invalidateEco = () => {
        void queryClient.invalidateQueries({ queryKey: ['plm-eco'] });
        void queryClient.invalidateQueries({ queryKey: ['plm-eco-counts'] });
        void queryClient.invalidateQueries({ queryKey: ['plm-eco-detail'] });
    };

    const saveMutation = useMutation({
        mutationFn: async ({
            ulid,
            payload,
        }: {
            ulid?: string;
            payload: EcoPayload;
        }) => {
            const response = ulid
                ? await axios.put(`${API}/${ulid}`, payload)
                : await axios.post(API, payload);

            return (response.data as { data: EngineeringChangeOrder }).data;
        },
        onSuccess: (_data, variables) => {
            invalidateEco();
            toast.success(
                ui(t, variables.ulid ? 'toast.updated' : 'toast.created'),
            );
            setCreateOpen(false);
            setEditing(null);
            setErrors({});
        },
        onError: (error) => handleApiError(error, ui(t, 'toast.save_failed')),
    });

    const actionMutation = useMutation({
        mutationFn: async ({
            ulid,
            action,
            rejectionReason,
        }: {
            ulid: string;
            action: 'submit' | 'approve' | 'apply' | 'reject';
            rejectionReason?: string;
        }) => {
            const response =
                action === 'reject'
                    ? await axios.post(`${API}/${ulid}/reject`, {
                          rejection_reason: rejectionReason ?? null,
                      })
                    : await axios.post(`${API}/${ulid}/${action}`);

            return (response.data as { data: EngineeringChangeOrder }).data;
        },
        onSuccess: (_data, variables) => {
            invalidateEco();
            const toastKey = {
                submit: 'toast.submitted',
                approve: 'toast.approved',
                apply: 'toast.applied',
                reject: 'toast.rejected',
            }[variables.action];
            toast.success(ui(t, toastKey));
            if (variables.action === 'reject') {
                setRejectTarget(null);
                setRejectReason('');
            }
        },
        onError: (error) => handleApiError(error, ui(t, 'toast.action_failed')),
    });

    const deleteMutation = useMutation({
        mutationFn: async (ulid: string) => {
            await axios.delete(`${API}/${ulid}`);
        },
        onSuccess: (_data, ulid) => {
            void queryClient.invalidateQueries({ queryKey: ['plm-eco'] });
            void queryClient.invalidateQueries({
                queryKey: ['plm-eco-counts'],
            });
            queryClient.removeQueries({
                queryKey: ['plm-eco-detail', ulid],
            });
            toast.success(ui(t, 'toast.deleted'));
            setDeleteTarget(null);
        },
        onError: (error) => handleApiError(error, ui(t, 'toast.delete_failed')),
    });

    const updateStatusFilter = (value: string) => {
        setStatusFilter(value);
        setPage(1);
    };

    const handleSearchChange = (value: string) => {
        setSearch(value);
        setPage(1);
    };

    const openCreateDialog = () => {
        setEditing(null);
        setForm(emptyForm());
        setErrors({});
        setCreateOpen(true);
    };

    const openEditDialog = (eco: EngineeringChangeOrder) => {
        setEditing(eco);
        setForm(formFromEco(eco));
        setErrors({});
        setCreateOpen(true);
    };

    const closeCreateDialog = () => {
        setCreateOpen(false);
        setEditing(null);
        setErrors({});
    };

    const refreshAll = () => {
        void listQuery.refetch();
        void countsQuery.refetch();
    };

    const updateForm = (field: keyof EcoFormState, value: string) => {
        setForm((prev) => ({ ...prev, [field]: value }));
        setErrors((prev) => ({ ...prev, [field]: '' }));
    };

    const selectBomHeader = (bomId: string) => {
        const bom = boms.find((item) => String(item.id) === bomId);
        const versions = bom?.versions ?? [];
        const active = versions.find((version) => version.status === 'active');
        const draft = [...versions]
            .reverse()
            .find((version) => version.status === 'draft');
        const targetCandidate =
            draft ??
            versions.find((version) => version.id !== active?.id) ??
            versions[0];
        const sourceCandidate =
            targetCandidate && active && targetCandidate.id !== active.id
                ? active
                : undefined;

        setForm((prev) => ({
            ...prev,
            bom_header_id: bomId,
            source_bom_version_id: sourceCandidate
                ? String(sourceCandidate.id)
                : NONE,
            target_bom_version_id: targetCandidate
                ? String(targetCandidate.id)
                : '',
        }));
        setErrors((prev) => ({
            ...prev,
            bom_header_id: '',
            target_bom_version_id: '',
        }));
    };

    const handleFormSubmit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const result = ecoFormSchema.safeParse(form);

        if (!result.success) {
            const next: Record<string, string> = {};
            for (const issue of result.error.issues) {
                const field = issue.path[0];
                if (typeof field === 'string' && next[field] === undefined) {
                    next[field] = t(issue.message);
                }
            }
            setErrors(next);

            return;
        }

        if (
            result.data.source_bom_version_id !== NONE &&
            result.data.source_bom_version_id ===
                result.data.target_bom_version_id
        ) {
            setErrors({
                target_bom_version_id: ui(t, 'validation.source_target_diff'),
            });

            return;
        }

        setErrors({});
        const payload: EcoPayload = {
            eco_number: result.data.eco_number,
            bom_header_id: Number(result.data.bom_header_id),
            source_bom_version_id:
                result.data.source_bom_version_id === NONE
                    ? null
                    : Number(result.data.source_bom_version_id),
            target_bom_version_id: Number(result.data.target_bom_version_id),
            title: result.data.title,
            change_reason: result.data.change_reason,
            impact_summary:
                result.data.impact_summary.trim() === ''
                    ? null
                    : result.data.impact_summary.trim(),
            effective_date: result.data.effective_date,
            in_flight_wo_policy: result.data.in_flight_wo_policy,
        };

        saveMutation.mutate({ ulid: editing?.ulid, payload });
    };

    const runAction = (
        eco: EngineeringChangeOrder,
        action: 'submit' | 'approve' | 'apply',
    ) => {
        actionMutation.mutate({ ulid: eco.ulid, action });
    };

    const rows = listQuery.data?.data ?? [];
    const meta = listQuery.data?.meta;
    const pagination = {
        page: meta?.current_page ?? page,
        per_page: meta?.per_page ?? perPage,
        total: meta?.total ?? 0,
        last_page: meta?.last_page ?? 1,
        from:
            meta && meta.total > 0
                ? (meta.current_page - 1) * meta.per_page + 1
                : 0,
        to: meta ? Math.min(meta.current_page * meta.per_page, meta.total) : 0,
    };
    const selectedBom = form.bom_header_id
        ? boms.find((bom) => String(bom.id) === form.bom_header_id)
        : undefined;
    const selectedVersions = selectedBom?.versions ?? [];
    const selectedTargetVersion = selectedVersions.find(
        (version) => String(version.id) === form.target_bom_version_id,
    );

    const renderEcoActions = (eco: EngineeringChangeOrder) => (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    className="size-8 text-muted-foreground hover:text-foreground max-md:size-11"
                    aria-label={ui(t, 'column.actions')}
                    data-testid={`plm-eco-actions-${eco.ulid}`}
                >
                    <MoreHorizontal className="size-4" />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuItem onClick={() => setDetailUlid(eco.ulid)}>
                    {ui(t, 'action.view_diff')}
                </DropdownMenuItem>
                {eco.status === 'draft' && canEdit ? (
                    <DropdownMenuItem onClick={() => openEditDialog(eco)}>
                        {ui(t, 'action.edit')}
                    </DropdownMenuItem>
                ) : null}
                {eco.status === 'draft' && canEdit ? (
                    <DropdownMenuItem
                        disabled={actionMutation.isPending}
                        onClick={() => runAction(eco, 'submit')}
                    >
                        {ui(t, 'action.submit')}
                    </DropdownMenuItem>
                ) : null}
                {eco.status === 'submitted' && canApprove ? (
                    <>
                        <DropdownMenuItem
                            disabled={actionMutation.isPending}
                            onClick={() => runAction(eco, 'approve')}
                        >
                            {ui(t, 'action.approve')}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            disabled={actionMutation.isPending}
                            onClick={() => {
                                setRejectTarget(eco);
                                setRejectReason('');
                            }}
                        >
                            {ui(t, 'action.reject')}
                        </DropdownMenuItem>
                    </>
                ) : null}
                {eco.status === 'approved' && canApply ? (
                    <DropdownMenuItem
                        disabled={actionMutation.isPending}
                        onClick={() => runAction(eco, 'apply')}
                    >
                        {ui(t, 'action.apply')}
                    </DropdownMenuItem>
                ) : null}
                {eco.status === 'draft' && canDelete ? (
                    <>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            variant="destructive"
                            onClick={() => setDeleteTarget(eco)}
                        >
                            {ui(t, 'action.delete')}
                        </DropdownMenuItem>
                    </>
                ) : null}
            </DropdownMenuContent>
        </DropdownMenu>
    );

    return (
        <>
            <Helmet>
                <title>{ui(t, 'title')}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: t('menu.plm-eco'), href: '/plm-eco' },
                ]}
            >
                <div className="flex w-full min-w-0 flex-col gap-4 p-4 max-md:gap-3 max-md:px-2 max-md:py-2">
                    <PageHeader
                        title={ui(t, 'title')}
                        description={ui(t, 'description')}
                        actions={
                            <div className="flex w-full min-w-0 flex-wrap items-center gap-2 sm:w-auto sm:flex-nowrap">
                                <Button
                                    type="button"
                                    variant="secondary"
                                    onClick={refreshAll}
                                    disabled={!canView || listQuery.isFetching}
                                >
                                    <RefreshCw className="size-3.5" />
                                    {ui(t, 'refresh')}
                                </Button>
                                {canCreate ? (
                                    <Button
                                        type="button"
                                        onClick={openCreateDialog}
                                        data-testid="plm-eco-create-button"
                                    >
                                        <Plus className="size-3.5" />
                                        {ui(t, 'create_button')}
                                    </Button>
                                ) : null}
                            </div>
                        }
                    />

                    {!canView ? (
                        <PageBanner
                            tone="warning"
                            title={ui(t, 'no_permission')}
                        />
                    ) : (
                        <>
                            <div
                                className="grid grid-cols-2 gap-3 lg:grid-cols-4"
                                data-testid="plm-eco-kpi-grid"
                            >
                                <KpiCard
                                    label={ui(t, 'kpi.total')}
                                    value={countText(countsQuery.data?.total)}
                                    testId="plm-eco-kpi-total"
                                />
                                <KpiCard
                                    label={ui(t, 'kpi.pending')}
                                    value={countText(countsQuery.data?.pending)}
                                    testId="plm-eco-kpi-pending"
                                />
                                <KpiCard
                                    label={ui(t, 'kpi.approved')}
                                    value={countText(
                                        countsQuery.data?.approved,
                                    )}
                                    testId="plm-eco-kpi-approved"
                                />
                                <KpiCard
                                    label={ui(t, 'kpi.applied')}
                                    value={countText(countsQuery.data?.applied)}
                                    testId="plm-eco-kpi-applied"
                                />
                            </div>

                            <div
                                className="flex min-w-0 flex-col gap-2 sm:flex-row sm:items-center sm:justify-between"
                                data-testid="plm-eco-toolbar"
                            >
                                <div className="min-w-0 sm:w-64">
                                    <Input
                                        id="plm-eco-search"
                                        type="search"
                                        value={search}
                                        onChange={(event) =>
                                            handleSearchChange(
                                                event.target.value,
                                            )
                                        }
                                        placeholder={ui(
                                            t,
                                            'search_placeholder',
                                        )}
                                        aria-label={ui(t, 'search_placeholder')}
                                        className="w-full rounded-lg"
                                        data-testid="plm-eco-search"
                                    />
                                </div>
                                <div className="flex flex-wrap items-center gap-2">
                                    <Select
                                        value={statusFilter}
                                        onValueChange={updateStatusFilter}
                                    >
                                        <SelectTrigger
                                            id="plm-eco-filter-status"
                                            aria-label={ui(t, 'column.status')}
                                            className="h-8 w-40"
                                            data-testid="plm-eco-filter-status"
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value={ALL}>
                                                {ui(t, 'filter.all_statuses')}
                                            </SelectItem>
                                            {STATUSES.map((status) => (
                                                <SelectItem
                                                    key={status}
                                                    value={status}
                                                >
                                                    {ui(t, `status.${status}`)}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                            </div>

                            {isMobile ? (
                                <div
                                    className="min-w-0 space-y-2 md:hidden"
                                    data-testid="plm-eco-table"
                                >
                                    {listQuery.isLoading ? (
                                        <div className="rounded-xl bg-card p-6 text-center text-sm text-muted-foreground">
                                            {ui(t, 'loading')}
                                        </div>
                                    ) : null}
                                    {listQuery.isError ? (
                                        <div className="rounded-xl bg-card p-6 text-center text-sm text-destructive-foreground">
                                            {ui(t, 'load_error')}
                                        </div>
                                    ) : null}
                                    {!listQuery.isLoading &&
                                    !listQuery.isError &&
                                    rows.length === 0 ? (
                                        <div className="rounded-xl bg-card p-6 text-center text-sm text-muted-foreground">
                                            {ui(t, 'empty')}
                                        </div>
                                    ) : null}
                                    {rows.length > 0 ? (
                                        <table className="block w-full">
                                            <tbody className="block space-y-2">
                                                {rows.map((eco) => {
                                                    const bom =
                                                        bomById[
                                                            eco.bom_header_id
                                                        ];
                                                    const product =
                                                        bom?.finished_product;

                                                    return (
                                                        <tr
                                                            key={eco.ulid}
                                                            data-testid="plm-eco-row"
                                                            className="block min-w-0 rounded-xl bg-card p-3"
                                                        >
                                                            <td className="block p-0">
                                                                <div className="flex items-start justify-between gap-2">
                                                                    <div className="min-w-0 flex-1 space-y-0.5">
                                                                        <p className="font-medium tabular-nums">
                                                                            {
                                                                                eco.eco_number
                                                                            }
                                                                        </p>
                                                                        <p
                                                                            className="truncate text-sm text-muted-foreground"
                                                                            title={
                                                                                eco.title
                                                                            }
                                                                        >
                                                                            {
                                                                                eco.title
                                                                            }
                                                                        </p>
                                                                    </div>
                                                                    <div className="shrink-0">
                                                                        {renderEcoActions(
                                                                            eco,
                                                                        )}
                                                                    </div>
                                                                </div>
                                                                <div className="mt-2 flex flex-wrap items-center gap-1.5">
                                                                    <Badge
                                                                        variant={
                                                                            STATUS_VARIANTS[
                                                                                eco
                                                                                    .status
                                                                            ] ??
                                                                            'neutral'
                                                                        }
                                                                    >
                                                                        {statusLabel(
                                                                            t,
                                                                            eco.status,
                                                                        )}
                                                                    </Badge>
                                                                    <Badge
                                                                        variant={
                                                                            POLICY_VARIANTS[
                                                                                eco
                                                                                    .in_flight_wo_policy
                                                                            ] ??
                                                                            'outline'
                                                                        }
                                                                    >
                                                                        {policyLabel(
                                                                            t,
                                                                            eco.in_flight_wo_policy,
                                                                        )}
                                                                    </Badge>
                                                                </div>
                                                                <div className="mt-2 grid grid-cols-2 gap-2 text-xs">
                                                                    <div className="col-span-2 min-w-0 rounded-lg bg-secondary/60 p-2">
                                                                        <p className="text-muted-foreground">
                                                                            {ui(
                                                                                t,
                                                                                'column.bom',
                                                                            )}
                                                                        </p>
                                                                        <p
                                                                            className="truncate font-medium"
                                                                            title={
                                                                                product
                                                                                    ? `${product.code} · ${product.name}`
                                                                                    : (eco
                                                                                          .bom_header
                                                                                          ?.name ??
                                                                                      '—')
                                                                            }
                                                                        >
                                                                            {eco
                                                                                .bom_header
                                                                                ?.code ??
                                                                                '—'}
                                                                            {
                                                                                ' · '
                                                                            }
                                                                            {product
                                                                                ? `${product.code} · ${product.name}`
                                                                                : (eco
                                                                                      .bom_header
                                                                                      ?.name ??
                                                                                  '—')}
                                                                        </p>
                                                                    </div>
                                                                    <div className="min-w-0 rounded-lg bg-secondary/60 p-2">
                                                                        <p className="text-muted-foreground">
                                                                            {ui(
                                                                                t,
                                                                                'column.versions',
                                                                            )}
                                                                        </p>
                                                                        <p className="font-medium tabular-nums">
                                                                            {eco.source_version
                                                                                ? `v${eco.source_version.version_number}`
                                                                                : '—'}
                                                                            {
                                                                                ' → '
                                                                            }
                                                                            {eco.target_version
                                                                                ? `v${eco.target_version.version_number}`
                                                                                : '—'}
                                                                        </p>
                                                                    </div>
                                                                    <div className="min-w-0 rounded-lg bg-secondary/60 p-2">
                                                                        <p className="text-muted-foreground">
                                                                            {ui(
                                                                                t,
                                                                                'column.effective_date',
                                                                            )}
                                                                        </p>
                                                                        <p className="text-right font-medium tabular-nums">
                                                                            {formatDate(
                                                                                eco.effective_date,
                                                                                {
                                                                                    fallback:
                                                                                        '—',
                                                                                },
                                                                            )}
                                                                        </p>
                                                                    </div>
                                                                </div>
                                                            </td>
                                                        </tr>
                                                    );
                                                })}
                                            </tbody>
                                        </table>
                                    ) : null}
                                </div>
                            ) : (
                                <div
                                    className="hidden min-w-0 rounded-xl bg-card p-2 md:block"
                                    data-testid="plm-eco-table"
                                >
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>
                                                    {ui(t, 'column.eco')}
                                                </TableHead>
                                                <TableHead>
                                                    {ui(t, 'column.bom')}
                                                </TableHead>
                                                <TableHead>
                                                    {ui(t, 'column.versions')}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {ui(
                                                        t,
                                                        'column.effective_date',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {ui(
                                                        t,
                                                        'column.in_flight_policy',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {ui(t, 'column.status')}
                                                </TableHead>
                                                <TableHead className="sticky right-0 bg-card text-right">
                                                    {ui(t, 'column.actions')}
                                                </TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {listQuery.isLoading ? (
                                                <TableRow>
                                                    <TableCell
                                                        colSpan={7}
                                                        className="py-6 text-center text-muted-foreground"
                                                    >
                                                        {ui(t, 'loading')}
                                                    </TableCell>
                                                </TableRow>
                                            ) : listQuery.isError ? (
                                                <TableRow>
                                                    <TableCell
                                                        colSpan={7}
                                                        className="py-6 text-center text-destructive-foreground"
                                                    >
                                                        {ui(t, 'load_error')}
                                                    </TableCell>
                                                </TableRow>
                                            ) : rows.length === 0 ? (
                                                <TableRow>
                                                    <TableCell
                                                        colSpan={7}
                                                        className="py-6 text-center text-muted-foreground"
                                                    >
                                                        {ui(t, 'empty')}
                                                    </TableCell>
                                                </TableRow>
                                            ) : (
                                                rows.map((eco) => {
                                                    const bom =
                                                        bomById[
                                                            eco.bom_header_id
                                                        ];
                                                    const product =
                                                        bom?.finished_product;

                                                    return (
                                                        <TableRow
                                                            key={eco.ulid}
                                                        >
                                                            <TableCell>
                                                                <div className="min-w-0 space-y-0.5">
                                                                    <p className="font-medium">
                                                                        {
                                                                            eco.eco_number
                                                                        }
                                                                    </p>
                                                                    <p
                                                                        className="max-w-[16rem] truncate text-xs text-muted-foreground"
                                                                        title={
                                                                            eco.title
                                                                        }
                                                                    >
                                                                        {
                                                                            eco.title
                                                                        }
                                                                    </p>
                                                                </div>
                                                            </TableCell>
                                                            <TableCell>
                                                                <div className="min-w-0 space-y-0.5">
                                                                    <p className="font-medium">
                                                                        {eco
                                                                            .bom_header
                                                                            ?.code ??
                                                                            '—'}
                                                                    </p>
                                                                    <p
                                                                        className="max-w-[14rem] truncate text-xs text-muted-foreground"
                                                                        title={
                                                                            product
                                                                                ? `${product.code} · ${product.name}`
                                                                                : (eco
                                                                                      .bom_header
                                                                                      ?.name ??
                                                                                  '—')
                                                                        }
                                                                    >
                                                                        {product
                                                                            ? `${product.code} · ${product.name}`
                                                                            : (eco
                                                                                  .bom_header
                                                                                  ?.name ??
                                                                              '—')}
                                                                    </p>
                                                                </div>
                                                            </TableCell>
                                                            <TableCell>
                                                                <span className="text-sm tabular-nums">
                                                                    {eco.source_version
                                                                        ? `v${eco.source_version.version_number}`
                                                                        : '—'}
                                                                    {' → '}
                                                                    {eco.target_version
                                                                        ? `v${eco.target_version.version_number}`
                                                                        : '—'}
                                                                </span>
                                                            </TableCell>
                                                            <TableCell className="text-right">
                                                                <span className="text-sm tabular-nums">
                                                                    {formatDate(
                                                                        eco.effective_date,
                                                                        {
                                                                            fallback:
                                                                                '—',
                                                                        },
                                                                    )}
                                                                </span>
                                                            </TableCell>
                                                            <TableCell>
                                                                <Badge
                                                                    variant={
                                                                        POLICY_VARIANTS[
                                                                            eco
                                                                                .in_flight_wo_policy
                                                                        ] ??
                                                                        'outline'
                                                                    }
                                                                >
                                                                    {policyLabel(
                                                                        t,
                                                                        eco.in_flight_wo_policy,
                                                                    )}
                                                                </Badge>
                                                            </TableCell>
                                                            <TableCell>
                                                                <Badge
                                                                    variant={
                                                                        STATUS_VARIANTS[
                                                                            eco
                                                                                .status
                                                                        ] ??
                                                                        'neutral'
                                                                    }
                                                                >
                                                                    {statusLabel(
                                                                        t,
                                                                        eco.status,
                                                                    )}
                                                                </Badge>
                                                            </TableCell>
                                                            <TableCell className="sticky right-0 bg-card text-right">
                                                                {renderEcoActions(
                                                                    eco,
                                                                )}
                                                            </TableCell>
                                                        </TableRow>
                                                    );
                                                })
                                            )}
                                        </TableBody>
                                    </Table>
                                </div>
                            )}
                            {meta ? (
                                <DataTablePagination
                                    pagination={pagination}
                                    onPageChange={setPage}
                                    onPageSizeChange={(size) => {
                                        setPerPage(size);
                                        setPage(1);
                                    }}
                                    disabled={listQuery.isFetching}
                                />
                            ) : null}
                        </>
                    )}
                </div>
            </AppLayout>

            <EcoDetailDialog
                ulid={detailUlid}
                onClose={() => setDetailUlid(null)}
                materialNames={materialNames}
                bomById={bomById}
                t={t}
            />

            <Dialog
                open={createOpen}
                onOpenChange={(open) => {
                    if (open) {
                        setCreateOpen(true);
                    } else {
                        closeCreateDialog();
                    }
                }}
            >
                <DialogContent
                    mobileFullscreen
                    className="max-h-[90vh] overflow-y-auto sm:max-w-2xl"
                    data-testid="plm-eco-create-dialog"
                >
                    <DialogHeader>
                        <DialogTitle>
                            {ui(
                                t,
                                editing
                                    ? 'dialog.edit_title'
                                    : 'dialog.create_title',
                            )}
                        </DialogTitle>
                        <DialogDescription>
                            {ui(t, 'dialog.create_description')}
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={handleFormSubmit}
                        className="space-y-4"
                        noValidate
                    >
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="min-w-0 space-y-1.5">
                                <Label htmlFor="plm-eco-eco-number">
                                    {ui(t, 'dialog.eco_number')}
                                </Label>
                                <Input
                                    id="plm-eco-eco-number"
                                    value={form.eco_number}
                                    onChange={(event) =>
                                        updateForm(
                                            'eco_number',
                                            event.target.value,
                                        )
                                    }
                                    maxLength={60}
                                    aria-invalid={Boolean(errors.eco_number)}
                                    data-testid="plm-eco-eco-number"
                                />
                                <FieldError message={errors.eco_number} />
                            </div>
                            <div className="min-w-0 space-y-1.5">
                                <Label htmlFor="plm-eco-bom-header">
                                    {ui(t, 'dialog.bom_header')}
                                </Label>
                                <Select
                                    value={form.bom_header_id}
                                    onValueChange={selectBomHeader}
                                    disabled={bomsQuery.isLoading}
                                >
                                    <SelectTrigger
                                        id="plm-eco-bom-header"
                                        aria-label={ui(t, 'dialog.bom_header')}
                                        aria-invalid={Boolean(
                                            errors.bom_header_id,
                                        )}
                                        data-testid="plm-eco-bom-header"
                                    >
                                        <SelectValue
                                            placeholder={ui(
                                                t,
                                                'dialog.select_bom',
                                            )}
                                        />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {boms.map((bom) => (
                                            <SelectItem
                                                key={bom.ulid}
                                                value={String(bom.id)}
                                            >
                                                {`${bom.code} · ${bom.name}`}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                {bomsQuery.isLoading ? (
                                    <p className="text-xs text-muted-foreground">
                                        {ui(t, 'dialog.bom_loading')}
                                    </p>
                                ) : null}
                                {bomsQuery.isError ? (
                                    <p className="text-xs text-destructive-foreground">
                                        {ui(t, 'dialog.bom_load_error')}
                                    </p>
                                ) : null}
                                {!bomsQuery.isLoading &&
                                !bomsQuery.isError &&
                                boms.length === 0 ? (
                                    <p className="text-xs text-muted-foreground">
                                        {ui(t, 'dialog.bom_empty')}
                                    </p>
                                ) : null}
                                <FieldError message={errors.bom_header_id} />
                            </div>
                            <div className="min-w-0 space-y-1.5">
                                <Label htmlFor="plm-eco-source-version">
                                    {ui(t, 'dialog.source_version')}
                                </Label>
                                <Select
                                    value={form.source_bom_version_id}
                                    onValueChange={(value) =>
                                        updateForm(
                                            'source_bom_version_id',
                                            value,
                                        )
                                    }
                                    disabled={!selectedBom}
                                >
                                    <SelectTrigger
                                        id="plm-eco-source-version"
                                        aria-label={ui(
                                            t,
                                            'dialog.source_version',
                                        )}
                                        data-testid="plm-eco-source-version"
                                    >
                                        <SelectValue
                                            placeholder={ui(
                                                t,
                                                'dialog.select_source_version',
                                            )}
                                        />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={NONE}>
                                            {ui(t, 'dialog.no_source_version')}
                                        </SelectItem>
                                        {selectedVersions.map((version) => (
                                            <SelectItem
                                                key={version.ulid}
                                                value={String(version.id)}
                                            >
                                                {`v${version.version_number} · ${versionStatusLabel(t, version.status)}`}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="min-w-0 space-y-1.5">
                                <Label htmlFor="plm-eco-target-version">
                                    {ui(t, 'dialog.target_version')}
                                </Label>
                                <Select
                                    value={form.target_bom_version_id}
                                    onValueChange={(value) =>
                                        updateForm(
                                            'target_bom_version_id',
                                            value,
                                        )
                                    }
                                    disabled={!selectedBom}
                                >
                                    <SelectTrigger
                                        id="plm-eco-target-version"
                                        aria-label={ui(
                                            t,
                                            'dialog.target_version',
                                        )}
                                        aria-invalid={Boolean(
                                            errors.target_bom_version_id,
                                        )}
                                        data-testid="plm-eco-target-version"
                                    >
                                        <SelectValue
                                            placeholder={ui(
                                                t,
                                                'dialog.select_target_version',
                                            )}
                                        />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {selectedVersions.map((version) => (
                                            <SelectItem
                                                key={version.ulid}
                                                value={String(version.id)}
                                            >
                                                {`v${version.version_number} · ${versionStatusLabel(t, version.status)}`}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                {selectedBom &&
                                selectedVersions.length === 0 ? (
                                    <p className="text-xs text-muted-foreground">
                                        {ui(t, 'dialog.no_versions')}
                                    </p>
                                ) : null}
                                <FieldError
                                    message={errors.target_bom_version_id}
                                />
                            </div>
                            <div className="min-w-0 space-y-1.5 sm:col-span-2">
                                <Label htmlFor="plm-eco-title">
                                    {ui(t, 'dialog.title')}
                                </Label>
                                <Input
                                    id="plm-eco-title"
                                    value={form.title}
                                    onChange={(event) =>
                                        updateForm('title', event.target.value)
                                    }
                                    maxLength={180}
                                    aria-invalid={Boolean(errors.title)}
                                    data-testid="plm-eco-title"
                                />
                                <FieldError message={errors.title} />
                            </div>
                            <div className="min-w-0 space-y-1.5">
                                <Label htmlFor="plm-eco-change-reason">
                                    {ui(t, 'dialog.change_reason')}
                                </Label>
                                <Select
                                    value={form.change_reason}
                                    onValueChange={(value) =>
                                        updateForm('change_reason', value)
                                    }
                                >
                                    <SelectTrigger
                                        id="plm-eco-change-reason"
                                        aria-label={ui(
                                            t,
                                            'dialog.change_reason',
                                        )}
                                        data-testid="plm-eco-change-reason"
                                    >
                                        <SelectValue
                                            placeholder={ui(
                                                t,
                                                'dialog.select_reason',
                                            )}
                                        />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {CHANGE_REASONS.map((reason) => (
                                            <SelectItem
                                                key={reason}
                                                value={reason}
                                            >
                                                {ui(t, `reason.${reason}`)}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <FieldError message={errors.change_reason} />
                            </div>
                            <div className="min-w-0 space-y-1.5">
                                <Label htmlFor="plm-eco-effective-date">
                                    {ui(t, 'dialog.effective_date')}
                                </Label>
                                <Input
                                    id="plm-eco-effective-date"
                                    type="date"
                                    value={form.effective_date}
                                    onChange={(event) =>
                                        updateForm(
                                            'effective_date',
                                            event.target.value,
                                        )
                                    }
                                    aria-invalid={Boolean(
                                        errors.effective_date,
                                    )}
                                    data-testid="plm-eco-effective-date"
                                />
                                <FieldError message={errors.effective_date} />
                            </div>
                            <div className="min-w-0 space-y-1.5">
                                <Label htmlFor="plm-eco-in-flight-policy">
                                    {ui(t, 'dialog.in_flight_policy')}
                                </Label>
                                <Select
                                    value={form.in_flight_wo_policy}
                                    onValueChange={(value) =>
                                        updateForm('in_flight_wo_policy', value)
                                    }
                                >
                                    <SelectTrigger
                                        id="plm-eco-in-flight-policy"
                                        aria-label={ui(
                                            t,
                                            'dialog.in_flight_policy',
                                        )}
                                        data-testid="plm-eco-in-flight-policy"
                                    >
                                        <SelectValue
                                            placeholder={ui(
                                                t,
                                                'dialog.select_policy',
                                            )}
                                        />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {IN_FLIGHT_POLICIES.map((policy) => (
                                            <SelectItem
                                                key={policy}
                                                value={policy}
                                            >
                                                {ui(t, `policy.${policy}`)}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <FieldError
                                    message={errors.in_flight_wo_policy}
                                />
                            </div>
                            <div className="min-w-0 space-y-1.5 sm:col-span-2">
                                <Label htmlFor="plm-eco-impact-summary">
                                    {ui(t, 'dialog.impact_summary')}
                                </Label>
                                <Textarea
                                    id="plm-eco-impact-summary"
                                    rows={3}
                                    value={form.impact_summary}
                                    onChange={(event) =>
                                        updateForm(
                                            'impact_summary',
                                            event.target.value,
                                        )
                                    }
                                    placeholder={ui(
                                        t,
                                        'dialog.impact_summary_placeholder',
                                    )}
                                    data-testid="plm-eco-impact-summary"
                                />
                            </div>
                        </div>

                        {selectedTargetVersion ? (
                            <div className="min-w-0 space-y-1.5 rounded-lg bg-secondary p-3">
                                <p className="text-xs font-medium text-muted-foreground">
                                    {ui(t, 'dialog.target_components', {
                                        count: String(
                                            selectedTargetVersion.lines.length,
                                        ),
                                    })}
                                </p>
                                {selectedTargetVersion.lines.length > 0 ? (
                                    <ul className="max-h-32 space-y-1 overflow-y-auto text-xs">
                                        {selectedTargetVersion.lines.map(
                                            (line) => (
                                                <li
                                                    key={line.id}
                                                    className="flex min-w-0 items-center justify-between gap-2"
                                                >
                                                    <span className="truncate">
                                                        {`${line.raw_material.code} · ${line.raw_material.name}`}
                                                    </span>
                                                    <span className="shrink-0 text-muted-foreground tabular-nums">
                                                        {`${line.quantity} ${line.unit?.name ?? ''}`.trim()}
                                                    </span>
                                                </li>
                                            ),
                                        )}
                                    </ul>
                                ) : null}
                            </div>
                        ) : null}

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={closeCreateDialog}
                                disabled={saveMutation.isPending}
                            >
                                {ui(t, 'action.cancel')}
                            </Button>
                            <Button
                                type="submit"
                                disabled={saveMutation.isPending}
                                data-testid="plm-eco-submit-button"
                            >
                                {ui(
                                    t,
                                    saveMutation.isPending
                                        ? 'dialog.saving'
                                        : editing
                                          ? 'dialog.update'
                                          : 'dialog.submit',
                                )}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={rejectTarget !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setRejectTarget(null);
                        setRejectReason('');
                    }
                }}
            >
                <DialogContent
                    mobileFullscreen
                    className="sm:max-w-lg"
                    data-testid="plm-eco-reject-dialog"
                >
                    <DialogHeader>
                        <DialogTitle>{ui(t, 'reject.title')}</DialogTitle>
                        <DialogDescription>
                            {ui(t, 'reject.description')}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-1.5">
                        <Label htmlFor="plm-eco-rejection-reason">
                            {ui(t, 'reject.reason')}
                        </Label>
                        <Textarea
                            id="plm-eco-rejection-reason"
                            rows={3}
                            value={rejectReason}
                            onChange={(event) =>
                                setRejectReason(event.target.value)
                            }
                            placeholder={ui(t, 'reject.reason_placeholder')}
                            maxLength={2000}
                            data-testid="plm-eco-rejection-reason"
                        />
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="secondary"
                            onClick={() => {
                                setRejectTarget(null);
                                setRejectReason('');
                            }}
                            disabled={actionMutation.isPending}
                        >
                            {ui(t, 'action.cancel')}
                        </Button>
                        <Button
                            type="button"
                            variant="destructive-soft"
                            disabled={actionMutation.isPending}
                            onClick={() => {
                                if (rejectTarget) {
                                    actionMutation.mutate({
                                        ulid: rejectTarget.ulid,
                                        action: 'reject',
                                        rejectionReason:
                                            rejectReason.trim() || undefined,
                                    });
                                }
                            }}
                            data-testid="plm-eco-reject-confirm"
                        >
                            {ui(t, 'reject.confirm')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog
                open={deleteTarget !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDeleteTarget(null);
                    }
                }}
            >
                <DialogContent
                    mobileFullscreen
                    className="sm:max-w-lg"
                    data-testid="plm-eco-delete-dialog"
                >
                    <DialogHeader>
                        <DialogTitle>{ui(t, 'delete.title')}</DialogTitle>
                        <DialogDescription>
                            {ui(t, 'delete.description', {
                                number: deleteTarget?.eco_number ?? '',
                            })}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="secondary"
                            onClick={() => setDeleteTarget(null)}
                            disabled={deleteMutation.isPending}
                        >
                            {ui(t, 'action.cancel')}
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            disabled={deleteMutation.isPending}
                            onClick={() => {
                                if (deleteTarget) {
                                    deleteMutation.mutate(deleteTarget.ulid);
                                }
                            }}
                            data-testid="plm-eco-delete-confirm"
                        >
                            {ui(t, 'delete.confirm')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

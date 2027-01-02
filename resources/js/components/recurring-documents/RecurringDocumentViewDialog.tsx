'use client';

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
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import {
    formatCurrency,
    formatDate,
    formatDateTime,
    formatNumber,
} from '@/utils/formatters';
import { useQuery } from '@tanstack/react-query';
import type { ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { RecurringDocumentStatusBadge } from './RecurringDocumentColumns';
import {
    RECURRING_DOCUMENT_ENDPOINT,
    RECURRING_DOCUMENT_QUERY_KEY,
    documentTypeLabel,
    frequencyLabel,
    modeLabel,
    runStatusLabel,
    ui,
    type PaginatedResponse,
    type RecurringDocument,
    type RecurringDocumentRun,
} from './types';

interface RecurringDocumentViewDialogProps {
    ulid: string | null;
    onClose: () => void;
}

const RUN_STATUS_VARIANT: Record<string, BadgeVariant> = {
    generated: 'info',
    posted: 'success',
    failed: 'destructive-soft',
    skipped: 'warning',
};

function RunStatusBadge({ status }: Readonly<{ status: string }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={RUN_STATUS_VARIANT[status] ?? 'neutral'}>
            {runStatusLabel(t, status)}
        </Badge>
    );
}

function DetailField({
    label,
    children,
}: Readonly<{ label: string; children: ReactNode }>) {
    return (
        <div className="space-y-0.5">
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className="text-sm text-foreground">{children}</dd>
        </div>
    );
}

export function RecurringDocumentViewDialog({
    ulid,
    onClose,
}: Readonly<RecurringDocumentViewDialogProps>) {
    const { t } = useTranslation();
    const enabled = ulid !== null && ulid !== '';

    const detailQuery = useQuery({
        queryKey: [...RECURRING_DOCUMENT_QUERY_KEY, 'detail', ulid],
        enabled,
        queryFn: async () => {
            const response = await axios.get<{ data: RecurringDocument }>(
                `${RECURRING_DOCUMENT_ENDPOINT}/${ulid}`,
            );

            return response.data.data;
        },
    });

    const runsQuery = useQuery({
        queryKey: [...RECURRING_DOCUMENT_QUERY_KEY, 'runs', ulid],
        enabled,
        queryFn: async () => {
            const response = await axios.get<
                PaginatedResponse<RecurringDocumentRun>
            >(`${RECURRING_DOCUMENT_ENDPOINT}/${ulid}/runs`, {
                params: { per_page: 50 },
            });

            return response.data;
        },
    });

    const document = detailQuery.data;
    const runs = runsQuery.data?.data ?? [];

    return (
        <Dialog open={enabled} onOpenChange={(open) => !open && onClose()}>
            <DialogContent
                mobileFullscreen
                className="max-h-[90vh] overflow-y-auto sm:max-w-4xl"
                data-testid="recurring-document-view-dialog"
            >
                <DialogHeader>
                    <DialogTitle>
                        {document
                            ? `${document.code} - ${document.name}`
                            : ui(t, 'detail.title')}
                    </DialogTitle>
                    <DialogDescription>
                        {ui(t, 'detail.description')}
                    </DialogDescription>
                </DialogHeader>

                {detailQuery.isLoading ? (
                    <p className="py-6 text-sm text-muted-foreground">
                        {ui(t, 'detail.loading')}
                    </p>
                ) : null}

                {detailQuery.isError ? (
                    <p className="py-6 text-sm text-destructive-foreground">
                        {ui(t, 'detail.load_error')}
                    </p>
                ) : null}

                {document ? (
                    <div className="space-y-4">
                        <dl className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            <DetailField label={ui(t, 'detail.branch')}>
                                {document.branch?.name ?? '—'}
                            </DetailField>
                            <DetailField label={ui(t, 'detail.partner')}>
                                {document.customer?.name ??
                                    document.supplier?.name ??
                                    '—'}
                            </DetailField>
                            <DetailField label={ui(t, 'column.document_type')}>
                                {documentTypeLabel(t, document.document_type)}
                            </DetailField>
                            <DetailField label={ui(t, 'detail.status')}>
                                <RecurringDocumentStatusBadge
                                    status={document.status}
                                />
                            </DetailField>
                            <DetailField label={ui(t, 'detail.currency')}>
                                {document.currency}
                            </DetailField>
                            <DetailField
                                label={ui(t, 'detail.payment_term_days')}
                            >
                                {document.payment_term_days}
                            </DetailField>
                            <DetailField label={ui(t, 'detail.frequency')}>
                                {frequencyLabel(t, document.frequency)}
                            </DetailField>
                            <DetailField label={ui(t, 'detail.interval')}>
                                {document.interval_count}
                            </DetailField>
                            <DetailField
                                label={ui(t, 'detail.generation_mode')}
                            >
                                {modeLabel(t, document.generation_mode)}
                            </DetailField>
                            <DetailField label={ui(t, 'detail.start_date')}>
                                {formatDate(document.start_date, {
                                    fallback: '—',
                                })}
                            </DetailField>
                            <DetailField label={ui(t, 'detail.next_run_date')}>
                                {formatDate(document.next_run_date, {
                                    fallback: '—',
                                })}
                            </DetailField>
                            <DetailField label={ui(t, 'detail.end_date')}>
                                {formatDate(document.end_date, {
                                    fallback: '—',
                                })}
                            </DetailField>
                            <DetailField
                                label={ui(t, 'detail.max_occurrences')}
                            >
                                {document.max_occurrences ?? '—'}
                            </DetailField>
                            <DetailField label={ui(t, 'detail.run_count')}>
                                {document.run_count}
                            </DetailField>
                            <DetailField label={ui(t, 'detail.last_run_at')}>
                                {document.last_run_at
                                    ? formatDateTime(document.last_run_at)
                                    : '—'}
                            </DetailField>
                        </dl>

                        {document.notes ? (
                            <DetailField label={ui(t, 'detail.notes')}>
                                <span className="whitespace-pre-wrap">
                                    {document.notes}
                                </span>
                            </DetailField>
                        ) : null}

                        <Tabs defaultValue="lines" className="w-full">
                            <TabsList>
                                <TabsTrigger value="lines">
                                    {ui(t, 'detail.tab_lines')}
                                </TabsTrigger>
                                <TabsTrigger value="runs">
                                    {ui(t, 'detail.tab_runs')}
                                </TabsTrigger>
                            </TabsList>

                            <TabsContent value="lines" className="pt-3">
                                {document.lines.length === 0 ? (
                                    <p className="text-sm text-muted-foreground">
                                        {ui(t, 'detail.lines_empty')}
                                    </p>
                                ) : (
                                    <div className="overflow-x-auto rounded-lg border border-border">
                                        <Table>
                                            <TableHeader>
                                                <TableRow>
                                                    <TableHead>
                                                        {ui(
                                                            t,
                                                            'form.line_description',
                                                        )}
                                                    </TableHead>
                                                    <TableHead>
                                                        {ui(
                                                            t,
                                                            'form.line_account',
                                                        )}
                                                    </TableHead>
                                                    <TableHead className="text-right">
                                                        {ui(
                                                            t,
                                                            'form.line_quantity',
                                                        )}
                                                    </TableHead>
                                                    <TableHead className="text-right">
                                                        {ui(
                                                            t,
                                                            'form.line_unit_price',
                                                        )}
                                                    </TableHead>
                                                    <TableHead className="text-right">
                                                        {ui(
                                                            t,
                                                            'form.line_tax_rule',
                                                        )}
                                                    </TableHead>
                                                </TableRow>
                                            </TableHeader>
                                            <TableBody>
                                                {document.lines.map((line) => (
                                                    <TableRow key={line.id}>
                                                        <TableCell>
                                                            {line.description}
                                                        </TableCell>
                                                        <TableCell>
                                                            {line.account
                                                                ? `${line.account.code} ${line.account.name}`
                                                                : '—'}
                                                        </TableCell>
                                                        <TableCell className="text-right tabular-nums">
                                                            {formatNumber(
                                                                line.quantity,
                                                                {
                                                                    maximumFractionDigits: 2,
                                                                },
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="text-right tabular-nums">
                                                            {formatCurrency(
                                                                line.unit_price,
                                                                {
                                                                    currency:
                                                                        document.currency,
                                                                },
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="text-right">
                                                            {line.tax_rule
                                                                ? line.tax_rule
                                                                      .code
                                                                : `${line.tax_percent}%`}
                                                        </TableCell>
                                                    </TableRow>
                                                ))}
                                            </TableBody>
                                        </Table>
                                    </div>
                                )}
                            </TabsContent>

                            <TabsContent value="runs" className="pt-3">
                                {runsQuery.isError ? (
                                    <p className="text-sm text-destructive-foreground">
                                        {ui(t, 'detail.runs_load_error')}
                                    </p>
                                ) : null}

                                {!runsQuery.isLoading && runs.length === 0 ? (
                                    <p className="text-sm text-muted-foreground">
                                        {ui(t, 'detail.runs_empty')}
                                    </p>
                                ) : null}

                                {runs.length > 0 ? (
                                    <div className="overflow-x-auto rounded-lg border border-border">
                                        <Table>
                                            <TableHeader>
                                                <TableRow>
                                                    <TableHead>
                                                        {ui(
                                                            t,
                                                            'detail.run_scheduled_date',
                                                        )}
                                                    </TableHead>
                                                    <TableHead>
                                                        {ui(
                                                            t,
                                                            'detail.run_status',
                                                        )}
                                                    </TableHead>
                                                    <TableHead>
                                                        {ui(
                                                            t,
                                                            'detail.run_document',
                                                        )}
                                                    </TableHead>
                                                    <TableHead>
                                                        {ui(
                                                            t,
                                                            'detail.run_executed_at',
                                                        )}
                                                    </TableHead>
                                                    <TableHead>
                                                        {ui(
                                                            t,
                                                            'detail.run_error',
                                                        )}
                                                    </TableHead>
                                                </TableRow>
                                            </TableHeader>
                                            <TableBody>
                                                {runs.map((run) => (
                                                    <TableRow key={run.id}>
                                                        <TableCell className="whitespace-nowrap tabular-nums">
                                                            {formatDate(
                                                                run.scheduled_date,
                                                                {
                                                                    fallback:
                                                                        '—',
                                                                },
                                                            )}
                                                        </TableCell>
                                                        <TableCell>
                                                            <RunStatusBadge
                                                                status={
                                                                    run.status
                                                                }
                                                            />
                                                        </TableCell>
                                                        <TableCell>
                                                            {run.customer_invoice ? (
                                                                <Link
                                                                    to={`/customer-invoices?ulid=${run.customer_invoice.ulid}`}
                                                                    className="font-medium text-primary underline-offset-2 hover:underline"
                                                                >
                                                                    {run
                                                                        .customer_invoice
                                                                        .invoice_number ??
                                                                        ui(
                                                                            t,
                                                                            'misc.open_invoice',
                                                                        )}
                                                                </Link>
                                                            ) : run.supplier_bill ? (
                                                                <Link
                                                                    to={`/supplier-bills?ulid=${run.supplier_bill.ulid}`}
                                                                    className="font-medium text-primary underline-offset-2 hover:underline"
                                                                >
                                                                    {run
                                                                        .supplier_bill
                                                                        .bill_number ??
                                                                        ui(
                                                                            t,
                                                                            'misc.open_bill',
                                                                        )}
                                                                </Link>
                                                            ) : (
                                                                '—'
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="whitespace-nowrap">
                                                            {run.executed_at
                                                                ? formatDateTime(
                                                                      run.executed_at,
                                                                  )
                                                                : '—'}
                                                        </TableCell>
                                                        <TableCell className="max-w-64 text-xs text-destructive-foreground">
                                                            {run.error_message ??
                                                                '—'}
                                                        </TableCell>
                                                    </TableRow>
                                                ))}
                                            </TableBody>
                                        </Table>
                                    </div>
                                ) : null}
                            </TabsContent>
                        </Tabs>
                    </div>
                ) : null}

                <DialogFooter>
                    <Button type="button" onClick={onClose}>
                        {ui(t, 'detail.close')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

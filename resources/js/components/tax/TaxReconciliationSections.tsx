'use client';

import { StatusText } from '@/components/common/StatusBadgeLabel';
import { TranslatedText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { statusBadgeVariant } from '@/lib/status-badge';
import { formatCurrency, formatNumber } from '@/utils/formatters';
import { type ReactNode } from 'react';

export interface TaxReconciliationAmountRow {
    key: string;
    label: { key: string; fallback: string };
    value: string;
}

export interface TaxReconciliationBlockProps {
    title: { key: string; fallback: string };
    rows: TaxReconciliationAmountRow[];
    footer?: ReactNode;
}

/** Blok ringkasan nominal (DPP / PPN / PPnBM) dengan tabel dua kolom. */
export function TaxReconciliationAmountCard({
    title,
    rows,
    footer,
}: Readonly<TaxReconciliationBlockProps>) {
    return (
        <Card className="gap-3 overflow-hidden py-4">
            <CardHeader className="px-4 pb-0">
                <CardTitle className="text-base font-semibold">
                    <TranslatedText k={title.key} fallback={title.fallback} />
                </CardTitle>
            </CardHeader>
            <CardContent className="p-0">
                <Table>
                    <TableBody>
                        {rows.map((row) => (
                            <TableRow key={row.key}>
                                <TableCell className="px-4 py-2.5 text-muted-foreground">
                                    <TranslatedText
                                        k={row.label.key}
                                        fallback={row.label.fallback}
                                    />
                                </TableCell>
                                <TableCell className="px-4 py-2.5 text-right font-medium tabular-nums">
                                    {formatCurrency(row.value)}
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
                {footer ? <div className="px-4 pt-2 pb-1">{footer}</div> : null}
            </CardContent>
        </Card>
    );
}

export interface TaxReconciliationStatusCountsProps {
    counts: Record<string, number>;
}

/** Jumlah dokumen per status, ditampilkan sebagai Badge. */
export function TaxReconciliationStatusCounts({
    counts,
}: Readonly<TaxReconciliationStatusCountsProps>) {
    const entries = Object.entries(counts);

    if (entries.length === 0) {
        return (
            <span className="text-sm text-muted-foreground">
                <TranslatedText
                    k="tax_reconciliation.no_documents"
                    fallback="No documents"
                />
            </span>
        );
    }

    return (
        <div className="flex flex-wrap gap-2">
            {entries.map(([status, total]) => (
                <Badge
                    key={status}
                    variant={statusBadgeVariant(status)}
                    className="tabular-nums"
                >
                    <StatusText status={status} />: {formatNumber(total)}
                </Badge>
            ))}
        </div>
    );
}

export interface TaxReconciliationPositionBadgeProps {
    position: string;
}

const POSITION_VARIANT: Record<string, 'warning' | 'success' | 'secondary'> = {
    kurang_bayar: 'warning',
    lebih_bayar: 'success',
    nihil: 'secondary',
};

const POSITION_FALLBACK: Record<string, string> = {
    kurang_bayar: 'Underpaid',
    lebih_bayar: 'Overpaid',
    nihil: 'Nil',
};

/** Posisi PPN masa: kurang bayar / lebih bayar / nihil. */
export function TaxReconciliationPositionBadge({
    position,
}: Readonly<TaxReconciliationPositionBadgeProps>) {
    return (
        <Badge variant={POSITION_VARIANT[position] ?? 'secondary'}>
            <TranslatedText
                k={`tax_reconciliation.position.${position}`}
                fallback={POSITION_FALLBACK[position] ?? position}
            />
        </Badge>
    );
}

export interface WithholdingSummaryRow {
    direction: string;
    tax_type: string;
    slip_count: number;
    total_dpp_amount: string;
    total_withholding_idr: string;
}

/** Tabel rekap Bukti Potong per arah dan jenis pajak. */
export function TaxReconciliationWithholdingTable({
    rows,
}: Readonly<{ rows: WithholdingSummaryRow[] }>) {
    return (
        <Table>
            <TableHeader>
                <TableRow>
                    <TableHead className="h-9 px-4 text-xs font-medium text-muted-foreground">
                        <TranslatedText
                            k="tax_reconciliation.col.direction"
                            fallback="Direction"
                        />
                    </TableHead>
                    <TableHead className="h-9 px-4 text-xs font-medium text-muted-foreground">
                        <TranslatedText
                            k="tax_reconciliation.col.tax_type"
                            fallback="Tax type"
                        />
                    </TableHead>
                    <TableHead className="h-9 px-4 text-right text-xs font-medium text-muted-foreground tabular-nums">
                        <TranslatedText
                            k="tax_reconciliation.col.slip_count"
                            fallback="Slips"
                        />
                    </TableHead>
                    <TableHead className="h-9 px-4 text-right text-xs font-medium text-muted-foreground tabular-nums">
                        <TranslatedText
                            k="tax_reconciliation.col.dpp"
                            fallback="DPP"
                        />
                    </TableHead>
                    <TableHead className="h-9 px-4 text-right text-xs font-medium text-muted-foreground tabular-nums">
                        <TranslatedText
                            k="tax_reconciliation.col.withholding"
                            fallback="Withholding"
                        />
                    </TableHead>
                </TableRow>
            </TableHeader>
            <TableBody>
                {rows.length === 0 ? (
                    <TableRow>
                        <TableCell
                            colSpan={5}
                            className="px-4 py-8 text-center text-sm text-muted-foreground"
                        >
                            <TranslatedText
                                k="tax_reconciliation.no_documents"
                                fallback="No documents"
                            />
                        </TableCell>
                    </TableRow>
                ) : (
                    rows.map((row) => (
                        <TableRow key={`${row.direction}-${row.tax_type}`}>
                            <TableCell className="px-4 py-2.5">
                                <TranslatedText
                                    k={`tax_reconciliation.direction.${row.direction}`}
                                    fallback={row.direction}
                                />
                            </TableCell>
                            <TableCell className="px-4 py-2.5">
                                <TranslatedText
                                    k={`tax_reconciliation.tax_type.${row.tax_type}`}
                                    fallback={row.tax_type}
                                />
                            </TableCell>
                            <TableCell className="px-4 py-2.5 text-right tabular-nums">
                                {formatNumber(row.slip_count)}
                            </TableCell>
                            <TableCell className="px-4 py-2.5 text-right tabular-nums">
                                {formatCurrency(row.total_dpp_amount)}
                            </TableCell>
                            <TableCell className="px-4 py-2.5 text-right tabular-nums">
                                {formatCurrency(row.total_withholding_idr)}
                            </TableCell>
                        </TableRow>
                    ))
                )}
            </TableBody>
        </Table>
    );
}

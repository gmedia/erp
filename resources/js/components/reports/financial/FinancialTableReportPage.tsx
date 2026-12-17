import { LabelText, TranslatedText } from '@/components/common/TranslatedText';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { ScrollArea, ScrollBar } from '@/components/ui/scroll-area';
import {
    Table,
    TableBody,
    TableCell,
    TableFooter,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import axios from '@/lib/axios';
import { cn, formatCurrency } from '@/lib/utils';
import { useQuery } from '@tanstack/react-query';
import type { ReactNode } from 'react';
import { useSearchParams } from 'react-router-dom';

import type { ComputedSection } from './ComputedSectionsCard';
import {
    FinancialReportPageShell,
    type FinancialReportFiscalYear,
} from './FinancialReportPageShell';

export interface FinancialTableRow {
    id: number | string;
    code: string;
    name: string;
    type: string;
    level: number;
    parent_id: number | null;
}

type SingleYearFinancialReportResponse<TReport> = {
    fiscalYears: FinancialReportFiscalYear[];
    selectedYearId: number;
    report: TReport;
    computed_sections: ComputedSection[];
    // Hanya dikirim laporan arus kas (saldo kas awal/akhir dan aktivitas).
    activities?: {
        operating: number;
        investing: number;
        financing: number;
    };
    opening_cash_balance?: number;
    net_change?: number;
    closing_cash_balance?: number;
};

type SingleYearFinancialReportPageOptions<TReport> = {
    queryKey: string;
    endpoint: string;
    emptyReport: TReport;
};

type FinancialAmountColumn<TItem extends FinancialTableRow> = {
    header: string;
    total: number;
    value: (item: TItem) => number;
};

type SingleYearFinancialReportPageShellProps = {
    title: string;
    titleKey?: string;
    description?: string;
    descriptionKey?: string;
    path: string;
    fiscalYears: FinancialReportFiscalYear[];
    selectedYearId: number;
    onYearChange: (value: string) => void;
    branchId?: string | null;
    onBranchChange?: (value: string) => void;
    headerMeta?: ReactNode;
    headerActions?: ReactNode;
    preContent?: ReactNode;
    isLoading?: boolean;
    hasError?: boolean;
    children?: ReactNode;
};

type FinancialTableCardProps<TItem extends FinancialTableRow> = {
    title: string;
    items: TItem[];
    amountColumns: FinancialAmountColumn<TItem>[];
    emptyMessage: string;
    scrollAreaClassName: string;
    footerClassName?: string;
    footerLabel?: string;
    footerColSpan?: number;
    footerLeadingCell?: ReactNode;
    children?: ReactNode;
};

export function useSingleYearReportSearchParams() {
    const [searchParams, setSearchParams] = useSearchParams();
    const urlYearId = searchParams.get('fiscal_year_id');
    const urlBranchId = searchParams.get('branch_id');

    const handleYearChange = (value: string) => {
        const params: Record<string, string> = { fiscal_year_id: value };

        if (urlBranchId) {
            params.branch_id = urlBranchId;
        }

        setSearchParams(params);
    };

    const handleBranchChange = (value: string) => {
        const params: Record<string, string> = {};

        if (urlYearId) {
            params.fiscal_year_id = urlYearId;
        }

        if (value) {
            params.branch_id = value;
        }

        setSearchParams(params);
    };

    return {
        urlYearId,
        urlBranchId,
        handleYearChange,
        handleBranchChange,
    };
}

export function useSingleYearFinancialReportQuery<TReport>(
    queryKey: string,
    endpoint: string,
    urlYearId: string | null,
    urlBranchId: string | null,
) {
    return useQuery<SingleYearFinancialReportResponse<TReport>>({
        queryKey: [queryKey, urlYearId, urlBranchId],
        queryFn: async () => {
            const params = new URLSearchParams();

            if (urlYearId) {
                params.append('fiscal_year_id', urlYearId);
            }

            if (urlBranchId) {
                params.append('branch_id', urlBranchId);
            }

            const response = await axios.get(
                `/api/reports/${endpoint}?${params.toString()}`,
            );

            return response.data;
        },
    });
}

export function resolveSelectedFiscalYear(
    fiscalYears: FinancialReportFiscalYear[],
    selectedYearId: number,
) {
    return fiscalYears.find((fy) => fy.id === selectedYearId);
}

export function useSingleYearFinancialReportPage<TReport>({
    queryKey,
    endpoint,
    emptyReport,
}: SingleYearFinancialReportPageOptions<TReport>) {
    const { urlYearId, urlBranchId, handleYearChange, handleBranchChange } =
        useSingleYearReportSearchParams();
    const { data, isLoading, error } =
        useSingleYearFinancialReportQuery<TReport>(
            queryKey,
            endpoint,
            urlYearId,
            urlBranchId,
        );

    const fiscalYears = Array.isArray(data?.fiscalYears)
        ? data.fiscalYears
        : [];
    const selectedYearId = data?.selectedYearId || 0;
    const report = data?.report ?? emptyReport;
    const computedSections = data?.computed_sections || [];
    const selectedFiscalYear = resolveSelectedFiscalYear(
        fiscalYears,
        selectedYearId,
    );

    return {
        fiscalYears,
        selectedYearId,
        branchId: urlBranchId,
        report,
        computedSections,
        rawData: data,
        selectedFiscalYear,
        handleYearChange,
        handleBranchChange,
        isLoading,
        error,
    };
}

export function SingleYearFinancialReportPageShell({
    title,
    titleKey,
    description,
    descriptionKey,
    path,
    fiscalYears,
    selectedYearId,
    onYearChange,
    branchId,
    onBranchChange,
    headerMeta,
    headerActions,
    preContent,
    isLoading = false,
    hasError = false,
    children,
}: Readonly<SingleYearFinancialReportPageShellProps>) {
    return (
        <FinancialReportPageShell
            title={title}
            titleKey={titleKey}
            description={description}
            descriptionKey={descriptionKey}
            path={path}
            fiscalYears={fiscalYears}
            selectedYearId={selectedYearId}
            onYearChange={onYearChange}
            branchId={branchId}
            onBranchChange={onBranchChange}
            headerMeta={headerMeta}
            headerActions={headerActions}
            preContent={preContent}
            showFiscalYearStatus
            isLoading={isLoading}
            hasError={hasError}
        >
            {children}
        </FinancialReportPageShell>
    );
}

export function FinancialTableCard<TItem extends FinancialTableRow>({
    title,
    items,
    amountColumns,
    emptyMessage,
    scrollAreaClassName,
    footerClassName,
    footerLabel = 'Total',
    footerColSpan = 2,
    footerLeadingCell,
    children,
}: Readonly<FinancialTableCardProps<TItem>>) {
    const parentIds = new Set(
        items
            .map((item) => item.parent_id)
            .filter((id): id is number => id != null),
    );

    return (
        <Card className="flex-1">
            <CardHeader>
                <CardTitle className="text-base font-semibold">
                    {title}
                </CardTitle>
            </CardHeader>
            <CardContent>
                <div className="overflow-hidden rounded-lg bg-background">
                    <div className="overflow-x-auto">
                        <ScrollArea className={scrollAreaClassName}>
                            <Table className="min-w-[640px] md:min-w-[760px]">
                                <TableHeader className="sticky top-0 z-10 bg-background">
                                    <TableRow>
                                        <TableHead className="w-[120px]">
                                            <LabelText
                                                label={{
                                                    key: 'column.code',
                                                    fallback: 'Code',
                                                }}
                                            />
                                        </TableHead>
                                        <TableHead className="min-w-[140px] md:min-w-0">
                                            <LabelText
                                                label={{
                                                    key: 'column.account_name',
                                                    fallback: 'Account Name',
                                                }}
                                            />
                                        </TableHead>
                                        <TableHead className="hidden w-[120px] md:table-cell">
                                            <LabelText
                                                label={{
                                                    key: 'column.type',
                                                    fallback: 'Type',
                                                }}
                                            />
                                        </TableHead>
                                        {amountColumns.map((column) => (
                                            <TableHead
                                                key={column.header}
                                                className="text-right tabular-nums"
                                            >
                                                {column.header}
                                            </TableHead>
                                        ))}
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {items.length === 0 ? (
                                        <TableRow>
                                            <TableCell
                                                colSpan={
                                                    3 + amountColumns.length
                                                }
                                                className="h-24 text-center text-muted-foreground"
                                            >
                                                {emptyMessage}
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        items.map((item) => {
                                            const hasChildren =
                                                typeof item.id === 'number' &&
                                                parentIds.has(item.id);

                                            return (
                                                <TableRow
                                                    key={item.id}
                                                    className={cn(
                                                        hasChildren &&
                                                            'bg-muted/20 font-medium',
                                                    )}
                                                >
                                                    <TableCell className="font-mono text-xs text-muted-foreground">
                                                        {item.code}
                                                    </TableCell>
                                                    <TableCell>
                                                        <div
                                                            className="break-normal"
                                                            style={{
                                                                paddingLeft: `${Math.max(0, item.level - 1) * 1.25}rem`,
                                                            }}
                                                        >
                                                            {item.name}
                                                        </div>
                                                    </TableCell>
                                                    <TableCell className="hidden text-muted-foreground capitalize md:table-cell">
                                                        {item.type}
                                                    </TableCell>
                                                    {amountColumns.map(
                                                        (column) => {
                                                            const value =
                                                                column.value(
                                                                    item,
                                                                );

                                                            return (
                                                                <TableCell
                                                                    key={
                                                                        column.header
                                                                    }
                                                                    className={cn(
                                                                        'min-w-[96px] text-right',
                                                                        'whitespace-nowrap tabular-nums md:min-w-0',
                                                                    )}
                                                                >
                                                                    {value === 0
                                                                        ? '-'
                                                                        : formatCurrency(
                                                                              value,
                                                                          )}
                                                                </TableCell>
                                                            );
                                                        },
                                                    )}
                                                </TableRow>
                                            );
                                        })
                                    )}
                                </TableBody>
                                {items.length > 0 && (
                                    <TableFooter>
                                        <TableRow>
                                            <TableCell
                                                colSpan={footerColSpan}
                                                className="text-right font-semibold"
                                            >
                                                <TranslatedText
                                                    k="column.total"
                                                    fallback={footerLabel}
                                                />
                                            </TableCell>
                                            {footerLeadingCell ?? (
                                                <TableCell className="hidden md:table-cell" />
                                            )}
                                            {amountColumns.map((column) => (
                                                <TableCell
                                                    key={column.header}
                                                    className={cn(
                                                        'text-right font-semibold tabular-nums',
                                                        footerClassName,
                                                    )}
                                                >
                                                    {formatCurrency(
                                                        column.total,
                                                    )}
                                                </TableCell>
                                            ))}
                                        </TableRow>
                                    </TableFooter>
                                )}
                            </Table>
                            <ScrollBar orientation="horizontal" />
                        </ScrollArea>
                    </div>
                </div>
                {children}
            </CardContent>
        </Card>
    );
}

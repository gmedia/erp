import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { formatCurrency } from '@/lib/utils';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import type { LucideIcon } from 'lucide-react';
import { memo } from 'react';

export interface TopOverdueRow {
    readonly id: number;
    readonly name: string;
    readonly outstanding_amount: number;
    readonly overdue_amount: number;
    readonly document_count: number;
    readonly oldest_due_date: string | null;
    readonly max_days_overdue: number;
}

export interface TopOverdueTableProps {
    readonly rows: readonly TopOverdueRow[];
    readonly isLoading?: boolean;
    readonly titleKey: string;
    readonly entityHeaderKey: string;
    readonly countHeaderKey: string;
    readonly emptyMessageKey: string;
    readonly emptyIcon: LucideIcon;
}

const CARD_BASE_CLASS = 'flex w-full flex-col self-start';
const EMPTY_CARD_CLASS = `${CARD_BASE_CLASS} items-center justify-center p-6 text-center text-muted-foreground`;
// Kolom tambahan hanya tampil bila kartu cukup lebar (container query),
// supaya kolom kunci tidak pernah terpotong di desktop 1280-1920 px.
const WIDE_HEAD_CLASS =
    'hidden text-right whitespace-normal leading-tight @min-[44rem]:table-cell';
const WIDE_CELL_CLASS =
    'hidden text-right tabular-nums @min-[44rem]:table-cell';

export const TopOverdueTable = memo<TopOverdueTableProps>(
    function TopOverdueTable({
        rows,
        isLoading,
        titleKey,
        entityHeaderKey,
        countHeaderKey,
        emptyMessageKey,
        emptyIcon: EmptyIcon,
    }) {
        const { t } = useTranslation();

        if (isLoading) {
            return (
                <Card className={CARD_BASE_CLASS}>
                    <CardHeader className="pb-2">
                        <Skeleton className="h-6 w-48" />
                        <Skeleton className="mt-1 h-4 w-64" />
                    </CardHeader>
                    <CardContent className="flex-1 space-y-2">
                        {[1, 2, 3, 4, 5].map((i) => (
                            <Skeleton key={i} className="h-10 w-full" />
                        ))}
                    </CardContent>
                </Card>
            );
        }

        if (rows.length === 0) {
            return (
                <Card className={EMPTY_CARD_CLASS}>
                    <div className="mb-4 rounded-full bg-muted p-4">
                        <EmptyIcon className="h-8 w-8 opacity-50" />
                    </div>
                    {t(emptyMessageKey)}
                </Card>
            );
        }

        return (
            <Card className={CARD_BASE_CLASS}>
                <CardHeader className="pb-2">
                    <CardTitle>{t(titleKey)}</CardTitle>
                    <p className="text-sm text-muted-foreground">
                        {t('agingDashboard.by_overdue_amount')}
                    </p>
                </CardHeader>
                <CardContent className="flex-1 overflow-auto pb-4">
                    <Table className="table-fixed">
                        <TableHeader>
                            <TableRow>
                                <TableHead className="pr-3">
                                    {t(entityHeaderKey)}
                                </TableHead>
                                <TableHead className="h-auto w-[8rem] text-right leading-tight whitespace-normal sm:w-[9rem]">
                                    {t('agingDashboard.overdue_amount')}
                                </TableHead>
                                <TableHead
                                    className={`${WIDE_HEAD_CLASS} w-[8rem]`}
                                >
                                    {t('agingDashboard.outstanding')}
                                </TableHead>
                                <TableHead
                                    className={`${WIDE_HEAD_CLASS} w-[4.5rem]`}
                                >
                                    {t(countHeaderKey)}
                                </TableHead>
                                <TableHead
                                    className={`${WIDE_HEAD_CLASS} w-[7.5rem]`}
                                >
                                    {t('agingDashboard.oldest_due')}
                                </TableHead>
                                <TableHead className="h-auto w-[4.5rem] text-right leading-tight whitespace-normal sm:w-[7rem]">
                                    {t('agingDashboard.days_late')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.map((row) => (
                                <TableRow key={row.id}>
                                    <TableCell
                                        className="pr-3 font-medium break-words whitespace-normal"
                                        title={row.name}
                                    >
                                        {row.name}
                                    </TableCell>
                                    <TableCell className="text-right font-semibold tabular-nums">
                                        {formatCurrency(row.overdue_amount)}
                                    </TableCell>
                                    <TableCell className={WIDE_CELL_CLASS}>
                                        {formatCurrency(row.outstanding_amount)}
                                    </TableCell>
                                    <TableCell className={WIDE_CELL_CLASS}>
                                        {row.document_count}
                                    </TableCell>
                                    <TableCell className={WIDE_CELL_CLASS}>
                                        {formatDateByRegionalSettings(
                                            row.oldest_due_date,
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {row.max_days_overdue}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </CardContent>
            </Card>
        );
    },
);

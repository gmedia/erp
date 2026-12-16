'use client';

import { TranslatedText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { type ForecastBucket } from '@/types/cash-flow-forecast';
import { formatCurrency, formatDate } from '@/utils/formatters';
import { Search } from 'lucide-react';

const NUMERIC_HEAD = 'text-right whitespace-nowrap';
const NUMERIC_CELL = 'text-right whitespace-nowrap tabular-nums';

const HEADERS: ReadonlyArray<{
    k: string;
    fallback: string;
    numeric: boolean;
}> = [
    {
        k: 'cash_flow_forecast.table.period',
        fallback: 'Period',
        numeric: false,
    },
    {
        k: 'cash_flow_forecast.kpi.inflows',
        fallback: 'Projected cash in',
        numeric: true,
    },
    {
        k: 'cash_flow_forecast.kpi.outflows',
        fallback: 'Projected cash out',
        numeric: true,
    },
    {
        k: 'cash_flow_forecast.table.net',
        fallback: 'Net cash flow',
        numeric: true,
    },
    {
        k: 'cash_flow_forecast.table.closing',
        fallback: 'Closing balance',
        numeric: true,
    },
    {
        k: 'cash_flow_forecast.table.status',
        fallback: 'Status',
        numeric: false,
    },
    {
        k: 'cash_flow_forecast.table.detail',
        fallback: 'Detail',
        numeric: false,
    },
];

function netClass(value: string): string {
    return Number(value) < 0 ? 'text-destructive-foreground' : 'text-success';
}

/** Tabel bucket proyeksi. Halaman laporan tetap tabel (bukan kartu) di ponsel. */
export function CashFlowForecastBucketTable({
    buckets,
    onSelect,
}: Readonly<{
    buckets: ForecastBucket[];
    onSelect: (bucket: ForecastBucket) => void;
}>) {
    return (
        <Card className="gap-2 overflow-hidden">
            <CardHeader className="pt-4 pb-2">
                <CardTitle className="text-base font-semibold">
                    <TranslatedText
                        k="cash_flow_forecast.table.title"
                        fallback="Projection per period"
                    />
                </CardTitle>
            </CardHeader>
            <CardContent className="p-0">
                <Table>
                    <TableHeader>
                        <TableRow>
                            {HEADERS.map((header) => (
                                <TableHead
                                    key={header.k}
                                    className={
                                        header.numeric
                                            ? NUMERIC_HEAD
                                            : 'whitespace-nowrap'
                                    }
                                >
                                    <TranslatedText
                                        k={header.k}
                                        fallback={header.fallback}
                                    />
                                </TableHead>
                            ))}
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {buckets.map((bucket) => (
                            <TableRow
                                key={bucket.label}
                                data-testid="forecast-bucket-row"
                            >
                                <TableCell className="whitespace-nowrap">
                                    <div className="font-medium">
                                        {bucket.label}
                                    </div>
                                    <div className="text-xs text-muted-foreground">
                                        {formatDate(bucket.period_start)} -{' '}
                                        {formatDate(bucket.period_end)}
                                    </div>
                                </TableCell>
                                <TableCell className={NUMERIC_CELL}>
                                    {formatCurrency(bucket.inflows)}
                                </TableCell>
                                <TableCell className={NUMERIC_CELL}>
                                    {formatCurrency(bucket.outflows)}
                                </TableCell>
                                <TableCell
                                    className={`${NUMERIC_CELL} ${netClass(bucket.net_cash_flow)}`}
                                >
                                    {formatCurrency(bucket.net_cash_flow)}
                                </TableCell>
                                <TableCell
                                    className={`${NUMERIC_CELL} font-medium`}
                                >
                                    {formatCurrency(bucket.closing_balance)}
                                </TableCell>
                                <TableCell>
                                    <Badge
                                        variant={
                                            bucket.is_shortfall
                                                ? 'destructive-soft'
                                                : 'success'
                                        }
                                    >
                                        <TranslatedText
                                            k={
                                                bucket.is_shortfall
                                                    ? 'cash_flow_forecast.status.shortfall'
                                                    : 'cash_flow_forecast.status.safe'
                                            }
                                            fallback={
                                                bucket.is_shortfall
                                                    ? 'Shortfall'
                                                    : 'Safe'
                                            }
                                        />
                                    </Badge>
                                </TableCell>
                                <TableCell>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() => onSelect(bucket)}
                                    >
                                        <Search className="h-4 w-4" />
                                        <TranslatedText
                                            k="cash_flow_forecast.table.view_detail"
                                            fallback="Details"
                                        />
                                    </Button>
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </CardContent>
        </Card>
    );
}

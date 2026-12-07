'use client';

import { LabelText, TranslatedText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import {
    type ForecastBucket,
    type ForecastDrilldownItem,
} from '@/types/cash-flow-forecast';
import { formatCurrency, formatDate } from '@/utils/formatters';
import { forecastLabel } from './cashFlowForecastOptions';

/** Item sumber yang jatuh dalam periode bucket (tanggal efektif, sudah memperhitungkan skenario). */
export function itemsInBucket(
    bucket: ForecastBucket,
    items: ForecastDrilldownItem[],
): ForecastDrilldownItem[] {
    return items.filter(
        (item) =>
            item.date !== null &&
            item.date >= bucket.period_start &&
            item.date <= bucket.period_end,
    );
}

/** Drawer rincian item sumber per bucket. */
export function CashFlowForecastDrilldownDrawer({
    bucket,
    items,
    onClose,
}: Readonly<{
    bucket: ForecastBucket | null;
    items: ForecastDrilldownItem[];
    onClose: () => void;
}>) {
    const rows = bucket ? itemsInBucket(bucket, items) : [];

    return (
        <Sheet
            open={bucket !== null}
            onOpenChange={(open) => !open && onClose()}
        >
            <SheetContent
                side="right"
                className="w-full gap-0 sm:max-w-2xl"
                data-testid="forecast-drilldown"
            >
                <SheetHeader className="border-b pr-12">
                    <SheetTitle>
                        <TranslatedText
                            k="cash_flow_forecast.drilldown.title"
                            fallback="Period details"
                        />
                        {bucket ? ` ${bucket.label}` : ''}
                    </SheetTitle>
                    <SheetDescription>
                        {bucket
                            ? `${formatDate(bucket.period_start)} - ${formatDate(bucket.period_end)}`
                            : ''}
                    </SheetDescription>
                </SheetHeader>
                <div className="min-h-0 flex-1 overflow-y-auto">
                    {rows.length === 0 ? (
                        <p className="p-4 text-sm text-muted-foreground">
                            <TranslatedText
                                k="cash_flow_forecast.drilldown.empty"
                                fallback="No source items in this period."
                            />
                        </p>
                    ) : (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>
                                        <TranslatedText
                                            k="cash_flow_forecast.drilldown.source"
                                            fallback="Source"
                                        />
                                    </TableHead>
                                    <TableHead>
                                        <TranslatedText
                                            k="cash_flow_forecast.drilldown.date"
                                            fallback="Date"
                                        />
                                    </TableHead>
                                    <TableHead className="text-right">
                                        <TranslatedText
                                            k="cash_flow_forecast.drilldown.amount"
                                            fallback="Amount (IDR)"
                                        />
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {rows.map((item, index) => (
                                    <TableRow
                                        key={`${item.reference}-${item.direction}-${index}`}
                                        data-testid="drilldown-row"
                                    >
                                        <TableCell className="max-w-56">
                                            <div
                                                className="truncate font-medium"
                                                title={item.label}
                                            >
                                                {item.label}
                                            </div>
                                            <div className="truncate text-xs text-muted-foreground">
                                                <LabelText
                                                    label={forecastLabel(
                                                        'source',
                                                        item.source,
                                                    )}
                                                />
                                                {' · '}
                                                {item.reference}
                                            </div>
                                        </TableCell>
                                        <TableCell className="whitespace-nowrap">
                                            {formatDate(item.date)}
                                        </TableCell>
                                        <TableCell className="text-right whitespace-nowrap tabular-nums">
                                            <Badge
                                                variant={
                                                    item.direction === 'inflow'
                                                        ? 'success'
                                                        : 'warning'
                                                }
                                                className="mr-2"
                                            >
                                                <LabelText
                                                    label={forecastLabel(
                                                        'direction',
                                                        item.direction,
                                                    )}
                                                />
                                            </Badge>
                                            {formatCurrency(item.amount_idr)}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    )}
                </div>
            </SheetContent>
        </Sheet>
    );
}

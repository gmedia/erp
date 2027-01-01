'use client';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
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
import { cn } from '@/lib/utils';
import { formatCurrency, formatDate } from '@/utils/formatters';
import { Pencil } from 'lucide-react';
import type {
    PurchaseRfq,
    PurchaseRfqComparison,
    PurchaseRfqComparisonQuote,
    PurchaseRfqComparisonSupplier,
    PurchaseRfqSupplier,
} from './types';

function QuoteCell({
    quote,
    currency,
}: Readonly<{
    quote: PurchaseRfqComparisonQuote | undefined;
    currency: string;
}>) {
    const { t } = useTranslation();

    if (!quote) {
        return (
            <span className="text-xs text-muted-foreground">
                {t('purchase_rfq.ui.comparison.no_quote')}
            </span>
        );
    }

    return (
        <div
            className={cn(
                'space-y-1 rounded-lg p-1.5',
                quote.is_lowest_unit_price && 'bg-success-soft',
            )}
        >
            <div
                className={cn(
                    'text-sm font-medium tabular-nums',
                    quote.is_lowest_unit_price && 'text-success',
                )}
            >
                {formatCurrency(quote.unit_price, { currency })}
            </div>
            <div className="flex flex-wrap gap-1">
                {quote.lead_time_days !== null ? (
                    <span className="text-xs text-muted-foreground">
                        {quote.lead_time_days}{' '}
                        {t('purchase_rfq.ui.comparison.days')}
                    </span>
                ) : null}
                {quote.is_lowest_unit_price ? (
                    <Badge variant="success">
                        {t('purchase_rfq.ui.comparison.lowest_badge')}
                    </Badge>
                ) : null}
                {quote.is_fastest_lead_time ? (
                    <Badge variant="info">
                        {t('purchase_rfq.ui.comparison.fastest_badge')}
                    </Badge>
                ) : null}
                {quote.is_selected ? (
                    <Badge variant="success">
                        {t('purchase_rfq.ui.comparison.selected')}
                    </Badge>
                ) : null}
            </div>
            {quote.validity_date ? (
                <div className="text-xs text-muted-foreground">
                    {formatDate(quote.validity_date, { fallback: '—' })}
                </div>
            ) : null}
        </div>
    );
}

export function PurchaseRfqComparisonTable({
    rfq,
    comparison,
    isLoading,
    errorMessage,
    canEditQuotes,
    onEditQuotes,
}: Readonly<{
    rfq: PurchaseRfq;
    comparison: PurchaseRfqComparison | undefined;
    isLoading: boolean;
    errorMessage: string;
    canEditQuotes: boolean;
    onEditQuotes: (supplier: PurchaseRfqSupplier) => void;
}>) {
    const { t } = useTranslation();

    const supplierFor = (
        row: PurchaseRfqComparisonSupplier,
    ): PurchaseRfqSupplier | undefined =>
        (rfq.suppliers ?? []).find(
            (supplier) => supplier.id === row.purchase_rfq_supplier_id,
        );

    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-base">
                    {t('purchase_rfq.ui.comparison.title')}
                </CardTitle>
                <CardDescription>
                    {t('purchase_rfq.ui.comparison.description')}
                </CardDescription>
            </CardHeader>
            <CardContent className="space-y-3">
                {isLoading ? (
                    <div className="space-y-2">
                        <Skeleton className="h-4 w-full" />
                        <Skeleton className="h-4 w-2/3" />
                        <Skeleton className="h-4 w-1/2" />
                    </div>
                ) : errorMessage ? (
                    <p
                        role="alert"
                        className="text-sm text-destructive-foreground"
                    >
                        {errorMessage}
                    </p>
                ) : !comparison || comparison.suppliers.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('purchase_rfq.ui.comparison.no_suppliers')}
                    </p>
                ) : (
                    <div className="overflow-x-auto">
                        <Table className="min-w-[640px]">
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="min-w-48">
                                        {t('purchase_rfq.ui.comparison.item')}
                                    </TableHead>
                                    {comparison.suppliers.map((supplier) => (
                                        <TableHead
                                            key={
                                                supplier.purchase_rfq_supplier_id
                                            }
                                            className={cn(
                                                'min-w-44 align-top',
                                                supplier.is_recommended &&
                                                    'bg-success-soft',
                                            )}
                                        >
                                            <div className="space-y-1 py-1">
                                                <div className="font-semibold">
                                                    {supplier.supplier_name ??
                                                        `#${supplier.supplier_id}`}
                                                </div>
                                                <div className="flex flex-wrap gap-1">
                                                    {supplier.complete ? (
                                                        <Badge variant="success">
                                                            {t(
                                                                'purchase_rfq.ui.comparison.complete',
                                                            )}
                                                        </Badge>
                                                    ) : (
                                                        <Badge variant="warning">
                                                            {t(
                                                                'purchase_rfq.ui.comparison.incomplete',
                                                            )}
                                                        </Badge>
                                                    )}
                                                    {supplier.is_recommended ? (
                                                        <Badge variant="success">
                                                            {t(
                                                                'purchase_rfq.ui.comparison.recommended',
                                                            )}
                                                        </Badge>
                                                    ) : null}
                                                </div>
                                                <div className="text-xs font-normal text-muted-foreground tabular-nums">
                                                    {
                                                        supplier.quoted_items_count
                                                    }
                                                    /
                                                    {supplier.total_items_count}
                                                </div>
                                                {canEditQuotes ? (
                                                    <Button
                                                        type="button"
                                                        variant="secondary"
                                                        size="sm"
                                                        onClick={() => {
                                                            const pivot =
                                                                supplierFor(
                                                                    supplier,
                                                                );

                                                            if (pivot) {
                                                                onEditQuotes(
                                                                    pivot,
                                                                );
                                                            }
                                                        }}
                                                    >
                                                        <Pencil className="size-3.5" />
                                                        {t(
                                                            'purchase_rfq.ui.comparison.edit_quotes',
                                                        )}
                                                    </Button>
                                                ) : null}
                                            </div>
                                        </TableHead>
                                    ))}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {comparison.items.map((item) => (
                                    <TableRow key={item.id}>
                                        <TableCell className="align-top">
                                            <div className="font-medium">
                                                {item.description}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                {t(
                                                    'purchase_rfq.ui.comparison.qty',
                                                )}
                                                : {item.quantity}
                                                {item.lowest_unit_price !==
                                                null ? (
                                                    <>
                                                        {' · '}
                                                        {t(
                                                            'purchase_rfq.ui.comparison.lowest_price',
                                                        )}
                                                        :{' '}
                                                        {formatCurrency(
                                                            item.lowest_unit_price,
                                                            {
                                                                currency:
                                                                    comparison.currency_code,
                                                            },
                                                        )}
                                                    </>
                                                ) : null}
                                                {item.fastest_lead_time_days !==
                                                null ? (
                                                    <>
                                                        {' · '}
                                                        {t(
                                                            'purchase_rfq.ui.comparison.fastest_lead_time',
                                                        )}
                                                        :{' '}
                                                        {
                                                            item.fastest_lead_time_days
                                                        }{' '}
                                                        {t(
                                                            'purchase_rfq.ui.comparison.days',
                                                        )}
                                                    </>
                                                ) : null}
                                            </div>
                                        </TableCell>
                                        {comparison.suppliers.map(
                                            (supplier) => {
                                                const quote =
                                                    supplier.quotes.find(
                                                        (candidate) =>
                                                            candidate.purchase_rfq_item_id ===
                                                            item.id,
                                                    );

                                                return (
                                                    <TableCell
                                                        key={
                                                            supplier.purchase_rfq_supplier_id
                                                        }
                                                        className={cn(
                                                            'align-top',
                                                            supplier.is_recommended &&
                                                                'bg-success-soft/40',
                                                        )}
                                                    >
                                                        <QuoteCell
                                                            quote={quote}
                                                            currency={
                                                                comparison.currency_code
                                                            }
                                                        />
                                                    </TableCell>
                                                );
                                            },
                                        )}
                                    </TableRow>
                                ))}
                                <TableRow>
                                    <TableCell className="font-semibold">
                                        {t('purchase_rfq.ui.comparison.total')}
                                    </TableCell>
                                    {comparison.suppliers.map((supplier) => (
                                        <TableCell
                                            key={
                                                supplier.purchase_rfq_supplier_id
                                            }
                                            className={cn(
                                                'font-semibold tabular-nums',
                                                supplier.is_recommended &&
                                                    'bg-success-soft text-success',
                                            )}
                                        >
                                            {formatCurrency(
                                                supplier.total_amount,
                                                {
                                                    currency:
                                                        comparison.currency_code,
                                                },
                                            )}
                                        </TableCell>
                                    ))}
                                </TableRow>
                            </TableBody>
                        </Table>
                    </div>
                )}
            </CardContent>
        </Card>
    );
}

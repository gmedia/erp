'use client';

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatCurrency } from '@/utils/formatters';
import { type LucideIcon } from 'lucide-react';

export interface TaxSummaryItem {
    key: string;
    title: string;
    icon?: LucideIcon;
    value: string | number;
    hint?: string;
}

export function TaxSummaryCards({
    items,
    formatValue = formatCurrency,
}: Readonly<{
    items: TaxSummaryItem[];
    formatValue?: (value: string | number) => string;
}>) {
    const singleItem = items.length === 1;

    return (
        <div
            className={`grid gap-3 ${
                singleItem ? 'grid-cols-1' : 'grid-cols-1 sm:grid-cols-2'
            } xl:grid-cols-4`}
        >
            {items.map((item) => {
                const formattedValue = formatValue(item.value);

                return (
                    <Card key={item.key} className="gap-1.5 py-4">
                        <CardHeader className="px-4 pb-0">
                            <CardTitle className="text-sm font-medium text-muted-foreground">
                                {item.title}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="min-w-0 px-4">
                            <p
                                title={formattedValue}
                                className="text-3xl font-semibold break-words tabular-nums"
                            >
                                {formattedValue}
                            </p>
                            {item.hint ? (
                                <p className="mt-1 text-xs text-muted-foreground">
                                    {item.hint}
                                </p>
                            ) : null}
                        </CardContent>
                    </Card>
                );
            })}
        </div>
    );
}

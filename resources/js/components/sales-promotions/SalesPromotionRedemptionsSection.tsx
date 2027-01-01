'use client';

import { PageBanner } from '@/components/common/PageBanner';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { formatCurrency, formatDateTime } from '@/utils/formatters';
import { useState } from 'react';
import { useSalesPromotionRedemptions } from './useSalesPromotions';

function referenceText(
    referenceType: string,
    referenceCode: string | null,
    referenceId: number | null,
): string {
    const value =
        referenceCode ?? (referenceId !== null ? `#${referenceId}` : null);

    return value ? `${referenceType} ${value}` : referenceType;
}

export function SalesPromotionRedemptionsSection({
    ulid,
}: Readonly<{ ulid: string }>) {
    const { t } = useTranslation();
    const [page, setPage] = useState(1);
    const query = useSalesPromotionRedemptions(ulid, page);
    const rows = query.data?.data ?? [];
    const meta = query.data?.meta;
    const lastPage = meta?.last_page ?? 1;

    return (
        <Card className="gap-3 py-4">
            <CardHeader className="px-4">
                <CardTitle className="text-base">
                    {t('sales_promotions.redemptions.title')}
                </CardTitle>
                <CardDescription>
                    {t('sales_promotions.redemptions.description')}
                </CardDescription>
            </CardHeader>
            <CardContent className="space-y-3 px-4">
                {query.isError ? (
                    <PageBanner
                        tone="destructive"
                        title={t('sales_promotions.load_error')}
                    />
                ) : null}

                {query.isLoading ? (
                    <p className="py-4 text-center text-sm text-muted-foreground">
                        {t('sales_promotions.loading')}
                    </p>
                ) : rows.length === 0 ? (
                    <p className="py-4 text-center text-sm text-muted-foreground">
                        {t('sales_promotions.redemptions.empty')}
                    </p>
                ) : (
                    <>
                        <div className="hidden overflow-x-auto md:block">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>
                                            {t(
                                                'sales_promotions.redemptions.redeemed_at',
                                            )}
                                        </TableHead>
                                        <TableHead>
                                            {t(
                                                'sales_promotions.redemptions.coupon',
                                            )}
                                        </TableHead>
                                        <TableHead>
                                            {t(
                                                'sales_promotions.redemptions.customer',
                                            )}
                                        </TableHead>
                                        <TableHead>
                                            {t(
                                                'sales_promotions.redemptions.reference',
                                            )}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {t(
                                                'sales_promotions.redemptions.discount',
                                            )}
                                        </TableHead>
                                        <TableHead>
                                            {t(
                                                'sales_promotions.redemptions.redeemer',
                                            )}
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {rows.map((redemption) => (
                                        <TableRow key={redemption.id}>
                                            <TableCell className="text-xs whitespace-nowrap">
                                                {formatDateTime(
                                                    redemption.redeemed_at,
                                                    { fallback: '—' },
                                                )}
                                            </TableCell>
                                            <TableCell>
                                                {redemption.coupon?.code ?? '—'}
                                            </TableCell>
                                            <TableCell>
                                                {redemption.customer?.name ??
                                                    (redemption.customer_id !==
                                                    null
                                                        ? `#${redemption.customer_id}`
                                                        : '—')}
                                            </TableCell>
                                            <TableCell>
                                                {referenceText(
                                                    redemption.reference_type,
                                                    redemption.reference_code,
                                                    redemption.reference_id,
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right font-medium text-success tabular-nums">
                                                {formatCurrency(
                                                    redemption.discount_amount,
                                                )}
                                            </TableCell>
                                            <TableCell>
                                                {redemption.redeemer?.name ??
                                                    '—'}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>

                        <div className="space-y-2 md:hidden">
                            {rows.map((redemption) => (
                                <div
                                    key={redemption.id}
                                    className="space-y-1 rounded-xl bg-secondary p-3 text-sm"
                                >
                                    <div className="flex items-start justify-between gap-2">
                                        <span className="text-xs text-muted-foreground">
                                            {formatDateTime(
                                                redemption.redeemed_at,
                                                { fallback: '—' },
                                            )}
                                        </span>
                                        <span className="font-semibold text-success tabular-nums">
                                            {formatCurrency(
                                                redemption.discount_amount,
                                            )}
                                        </span>
                                    </div>
                                    <p>
                                        {t(
                                            'sales_promotions.redemptions.coupon',
                                        )}
                                        : {redemption.coupon?.code ?? '—'}
                                    </p>
                                    <p>
                                        {t(
                                            'sales_promotions.redemptions.customer',
                                        )}
                                        :{' '}
                                        {redemption.customer?.name ??
                                            (redemption.customer_id !== null
                                                ? `#${redemption.customer_id}`
                                                : '—')}
                                    </p>
                                    <p className="break-words">
                                        {t(
                                            'sales_promotions.redemptions.reference',
                                        )}
                                        :{' '}
                                        {referenceText(
                                            redemption.reference_type,
                                            redemption.reference_code,
                                            redemption.reference_id,
                                        )}
                                    </p>
                                    <p>
                                        {t(
                                            'sales_promotions.redemptions.redeemer',
                                        )}
                                        : {redemption.redeemer?.name ?? '—'}
                                    </p>
                                </div>
                            ))}
                        </div>
                    </>
                )}

                <div className="flex items-center justify-between gap-2">
                    <Button
                        type="button"
                        variant="secondary"
                        size="sm"
                        disabled={page <= 1 || query.isLoading}
                        onClick={() =>
                            setPage((current) => Math.max(1, current - 1))
                        }
                    >
                        {t('sales_promotions.redemptions.previous')}
                    </Button>
                    <span className="text-xs text-muted-foreground">
                        {t('sales_promotions.redemptions.page', {
                            page: String(page),
                            last: String(lastPage),
                        })}
                    </span>
                    <Button
                        type="button"
                        variant="secondary"
                        size="sm"
                        disabled={page >= lastPage || query.isLoading}
                        onClick={() => setPage((current) => current + 1)}
                    >
                        {t('sales_promotions.redemptions.next')}
                    </Button>
                </div>
            </CardContent>
        </Card>
    );
}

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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/contexts/i18n-context';
import { formatCurrency } from '@/utils/formatters';
import { useState, type FormEvent } from 'react';
import { useSalesPromotionMutations } from './useSalesPromotions';

const DECIMAL_PATTERN = /^\d+(?:\.\d+)?$/;

export function SalesPromotionEvaluator() {
    const { t } = useTranslation();
    const { evaluate } = useSalesPromotionMutations();
    const [subtotal, setSubtotal] = useState('');
    const [couponCode, setCouponCode] = useState('');
    const [customerId, setCustomerId] = useState('');
    const [error, setError] = useState<string | null>(null);

    const handleSubmit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (!DECIMAL_PATTERN.test(subtotal.trim())) {
            setError(t('sales_promotions.evaluator.subtotal_required'));

            return;
        }

        setError(null);

        const parsedCustomerId = Number.parseInt(customerId.trim(), 10);

        evaluate.mutate({
            subtotal: subtotal.trim(),
            coupon_code: couponCode.trim() === '' ? null : couponCode.trim(),
            customer_id:
                Number.isFinite(parsedCustomerId) && parsedCustomerId > 0
                    ? parsedCustomerId
                    : null,
        });
    };

    const result = evaluate.data;

    return (
        <Card className="gap-3 py-4" data-testid="sales-promotion-evaluator">
            <CardHeader className="px-4">
                <CardTitle className="text-base">
                    {t('sales_promotions.evaluator.title')}
                </CardTitle>
                <CardDescription>
                    {t('sales_promotions.evaluator.description')}
                </CardDescription>
            </CardHeader>
            <CardContent className="space-y-4 px-4">
                <form
                    onSubmit={handleSubmit}
                    className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4 lg:items-end"
                >
                    <div className="space-y-1">
                        <Label htmlFor="evaluator-subtotal">
                            {t('sales_promotions.evaluator.subtotal')}
                        </Label>
                        <Input
                            id="evaluator-subtotal"
                            inputMode="decimal"
                            placeholder={t(
                                'sales_promotions.evaluator.subtotal_placeholder',
                            )}
                            value={subtotal}
                            onChange={(event) =>
                                setSubtotal(event.target.value)
                            }
                        />
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="evaluator-coupon">
                            {t('sales_promotions.evaluator.coupon_code')}
                        </Label>
                        <Input
                            id="evaluator-coupon"
                            placeholder={t(
                                'sales_promotions.evaluator.coupon_placeholder',
                            )}
                            value={couponCode}
                            onChange={(event) =>
                                setCouponCode(event.target.value)
                            }
                        />
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="evaluator-customer">
                            {t('sales_promotions.evaluator.customer_id')}
                        </Label>
                        <Input
                            id="evaluator-customer"
                            inputMode="numeric"
                            placeholder={t(
                                'sales_promotions.evaluator.customer_placeholder',
                            )}
                            value={customerId}
                            onChange={(event) =>
                                setCustomerId(event.target.value)
                            }
                        />
                    </div>
                    <Button type="submit" disabled={evaluate.isPending}>
                        {evaluate.isPending
                            ? t('sales_promotions.evaluator.evaluating')
                            : t('sales_promotions.evaluator.evaluate')}
                    </Button>
                </form>

                {error ? (
                    <p
                        role="alert"
                        className="text-sm text-destructive-foreground"
                    >
                        {error}
                    </p>
                ) : null}

                {result ? (
                    <div className="space-y-3 rounded-lg bg-secondary p-3">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h3 className="text-sm font-semibold">
                                {t('sales_promotions.evaluator.result_title')}
                            </h3>
                            <div className="flex flex-wrap items-center gap-3 text-sm">
                                <span className="text-muted-foreground">
                                    {t(
                                        'sales_promotions.evaluator.total_discount',
                                    )}
                                    :
                                    <span className="ml-1 font-semibold text-success tabular-nums">
                                        {formatCurrency(result.total_discount)}
                                    </span>
                                </span>
                                <span className="text-muted-foreground">
                                    {t(
                                        'sales_promotions.evaluator.final_total',
                                    )}
                                    :
                                    <span className="ml-1 font-semibold tabular-nums">
                                        {formatCurrency(result.final_total)}
                                    </span>
                                </span>
                            </div>
                        </div>

                        <div className="grid gap-3 md:grid-cols-2">
                            <div className="space-y-1">
                                <p className="text-xs font-medium text-muted-foreground">
                                    {t('sales_promotions.evaluator.applied')}
                                </p>
                                {result.applied_promotions.length === 0 ? (
                                    <p className="text-sm text-muted-foreground">
                                        {t(
                                            'sales_promotions.evaluator.no_applied',
                                        )}
                                    </p>
                                ) : (
                                    <ul className="space-y-1 text-sm">
                                        {result.applied_promotions.map(
                                            (applied) => (
                                                <li
                                                    key={applied.promotion_id}
                                                    className="flex flex-wrap items-center justify-between gap-2 rounded-md bg-background px-2 py-1"
                                                >
                                                    <span className="min-w-0">
                                                        <span className="font-medium">
                                                            {
                                                                applied.promotion_code
                                                            }
                                                        </span>
                                                        <span className="ml-1 text-muted-foreground">
                                                            {
                                                                applied.promotion_name
                                                            }
                                                        </span>
                                                        {applied.coupon_code ? (
                                                            <Badge
                                                                variant="info"
                                                                className="ml-1"
                                                            >
                                                                {
                                                                    applied.coupon_code
                                                                }
                                                            </Badge>
                                                        ) : null}
                                                    </span>
                                                    <span className="font-semibold text-success tabular-nums">
                                                        {formatCurrency(
                                                            applied.discount_amount,
                                                        )}
                                                    </span>
                                                </li>
                                            ),
                                        )}
                                    </ul>
                                )}
                            </div>

                            <div className="space-y-1">
                                <p className="text-xs font-medium text-muted-foreground">
                                    {t('sales_promotions.evaluator.rejected')}
                                </p>
                                {result.rejected.length === 0 ? (
                                    <p className="text-sm text-muted-foreground">
                                        {t(
                                            'sales_promotions.evaluator.no_rejected',
                                        )}
                                    </p>
                                ) : (
                                    <ul className="space-y-1 text-sm">
                                        {result.rejected.map((rejected) => (
                                            <li
                                                key={`${rejected.promotion_id}-${rejected.reason}`}
                                                className="flex flex-wrap items-center justify-between gap-2 rounded-md bg-background px-2 py-1"
                                            >
                                                <span className="font-medium">
                                                    {rejected.promotion_code}
                                                </span>
                                                <span className="text-xs text-muted-foreground">
                                                    {t(
                                                        `sales_promotions.reason.${rejected.reason}`,
                                                    )}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>
                        </div>
                    </div>
                ) : null}
            </CardContent>
        </Card>
    );
}

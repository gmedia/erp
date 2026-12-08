'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { LabelText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/contexts/i18n-context';
import axiosInstance from '@/lib/axios';
import type { SubscriptionPlanPricePreview } from '@/types/subscription';
import { handleApiError } from '@/utils/errorHandling';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { useState } from 'react';
import { SUBSCRIPTION_PLAN_API } from './subscription-helpers';

/**
 * Pratinjau resolusi harga ProductPrice V2 untuk paket tersimpan: backend memilih
 * harga daftar harga (price list) bila ada, jika tidak jatuh ke harga paket.
 */
export function SubscriptionPlanPricePreview({
    planUlid,
}: Readonly<{ planUlid: string | null }>) {
    const { t } = useTranslation();
    const [customerId, setCustomerId] = useState('');
    const [quantity, setQuantity] = useState('1');
    const [loading, setLoading] = useState(false);
    const [result, setResult] = useState<SubscriptionPlanPricePreview | null>(
        null,
    );

    // Kosong = pakai default backend ('1'); selain itu harus desimal positif valid.
    const trimmedQuantity = quantity.trim();
    const validQuantity =
        trimmedQuantity === '' ||
        (/^\d{1,10}(\.\d{1,2})?$/.test(trimmedQuantity) &&
            Number(trimmedQuantity) > 0);

    const runPreview = async () => {
        if (!planUlid || !validQuantity) return;
        setLoading(true);
        try {
            const response = await axiosInstance.get<{
                data: SubscriptionPlanPricePreview;
            }>(`${SUBSCRIPTION_PLAN_API}/${planUlid}/preview-price`, {
                params: {
                    ...(customerId ? { customer_id: Number(customerId) } : {}),
                    ...(trimmedQuantity === ''
                        ? {}
                        : { quantity: trimmedQuantity }),
                },
            });
            setResult(response.data.data);
        } catch (error: unknown) {
            setResult(null);
            handleApiError(error, t('page.subscriptions.plan.preview_failed'));
        } finally {
            setLoading(false);
        }
    };

    return (
        <section
            className="space-y-3 rounded-md border p-3"
            aria-label={t('page.subscriptions.plan.preview_title')}
            data-testid="plan-price-preview"
        >
            <div>
                <h3 className="text-sm font-medium">
                    <LabelText
                        label={{
                            key: 'page.subscriptions.plan.preview_title',
                            fallback: 'Price resolution preview',
                        }}
                    />
                </h3>
                <p className="text-xs text-muted-foreground">
                    <LabelText
                        label={{
                            key: planUlid
                                ? 'page.subscriptions.plan.preview_hint'
                                : 'page.subscriptions.plan.preview_save_first',
                            fallback: planUlid
                                ? 'Resolve the effective price using ProductPrice V2 (price list) rules.'
                                : 'Save the plan first to preview the resolved price.',
                        }}
                    />
                </p>
            </div>
            {planUlid ? (
                <>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="space-y-1">
                            <Label>
                                <LabelText
                                    label={{
                                        key: 'page.subscriptions.plan.preview_customer',
                                        fallback: 'Customer (optional)',
                                    }}
                                />
                            </Label>
                            <AsyncSelect
                                url="/api/customers"
                                value={customerId || undefined}
                                onValueChange={setCustomerId}
                                label={t(
                                    'page.subscriptions.plan.preview_customer',
                                )}
                                placeholder={t(
                                    'page.subscriptions.plan.preview_customer',
                                )}
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="plan-preview-quantity">
                                <LabelText
                                    label={{
                                        key: 'page.subscriptions.quantity',
                                        fallback: 'Quantity',
                                    }}
                                />
                            </Label>
                            <Input
                                id="plan-preview-quantity"
                                aria-invalid={!validQuantity}
                                inputMode="decimal"
                                value={quantity}
                                onChange={(event) =>
                                    setQuantity(event.target.value)
                                }
                            />
                        </div>
                    </div>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        disabled={loading || !validQuantity}
                        onClick={() => void runPreview()}
                    >
                        <LabelText
                            label={{
                                key: 'page.subscriptions.plan.preview_action',
                                fallback: 'Preview price',
                            }}
                        />
                    </Button>
                    {result ? (
                        <dl
                            className="grid grid-cols-2 gap-2 text-sm"
                            data-testid="plan-price-preview-result"
                        >
                            <dt className="text-muted-foreground">
                                <LabelText
                                    label={{
                                        key: 'page.subscriptions.unit_price',
                                        fallback: 'Unit Price',
                                    }}
                                />
                            </dt>
                            <dd className="text-right font-medium tabular-nums">
                                {formatCurrencyByRegionalSettings(
                                    result.unit_price,
                                    { currency: result.currency },
                                )}
                            </dd>
                            <dt className="text-muted-foreground">
                                <LabelText
                                    label={{
                                        key: 'page.subscriptions.plan.recurring_amount',
                                        fallback: 'Recurring Amount',
                                    }}
                                />
                            </dt>
                            <dd className="text-right font-medium tabular-nums">
                                {formatCurrencyByRegionalSettings(
                                    result.recurring_amount,
                                    { currency: result.currency },
                                )}
                            </dd>
                            <dt className="text-muted-foreground">
                                <LabelText
                                    label={{
                                        key: 'page.subscriptions.plan.price_source',
                                        fallback: 'Price Source',
                                    }}
                                />
                            </dt>
                            <dd className="text-right">
                                <Badge
                                    variant={
                                        result.price_source === 'price_list'
                                            ? 'info'
                                            : 'neutral'
                                    }
                                >
                                    <LabelText
                                        label={{
                                            key: `page.subscriptions.plan.price_source.${result.price_source}`,
                                            fallback: result.price_source,
                                        }}
                                    />
                                </Badge>
                            </dd>
                        </dl>
                    ) : null}
                </>
            ) : null}
        </section>
    );
}

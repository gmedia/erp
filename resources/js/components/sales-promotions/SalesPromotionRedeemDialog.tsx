'use client';

import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import { parseApiError } from '@/utils/errorHandling';
import { formatCurrency } from '@/utils/formatters';
import { useState, type FormEvent } from 'react';
import { toast } from 'sonner';
import type { SalesPromotion, SalesPromotionCoupon } from './types';
import { useSalesPromotionMutations } from './useSalesPromotions';

const DECIMAL_PATTERN = /^\d+(?:\.\d+)?$/;
const REFERENCE_TYPES = ['sales_order', 'customer_invoice', 'manual'] as const;

interface SalesPromotionRedeemDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    promotion: SalesPromotion;
    coupon: SalesPromotionCoupon;
}

export function SalesPromotionRedeemDialog({
    open,
    onOpenChange,
    promotion,
    coupon,
}: Readonly<SalesPromotionRedeemDialogProps>) {
    const { t } = useTranslation();
    const { redeem } = useSalesPromotionMutations();
    const [subtotal, setSubtotal] = useState('');
    const [customerId, setCustomerId] = useState('');
    const [referenceType, setReferenceType] = useState('sales_order');
    const [referenceCode, setReferenceCode] = useState('');
    const [error, setError] = useState<string | null>(null);

    const close = (): void => {
        if (redeem.isPending) {
            return;
        }

        setSubtotal('');
        setCustomerId('');
        setReferenceType('sales_order');
        setReferenceCode('');
        setError(null);
        onOpenChange(false);
    };

    const submit = async (event: FormEvent<HTMLFormElement>): Promise<void> => {
        event.preventDefault();

        if (!DECIMAL_PATTERN.test(subtotal.trim())) {
            setError(t('sales_promotions.redeem.invalid_subtotal'));
            return;
        }

        const parsedCustomerId = Number.parseInt(customerId.trim(), 10);
        const trimmedReferenceCode = referenceCode.trim();
        setError(null);

        try {
            const redemption = await redeem.mutateAsync({
                ulid: promotion.ulid,
                payload: {
                    coupon_code: coupon.code,
                    subtotal: subtotal.trim(),
                    customer_id:
                        Number.isFinite(parsedCustomerId) &&
                        parsedCustomerId > 0
                            ? parsedCustomerId
                            : null,
                    reference_type: referenceType,
                    reference_code:
                        trimmedReferenceCode === ''
                            ? null
                            : trimmedReferenceCode,
                },
            });
            toast.success(
                t('sales_promotions.redeem.toast_success', {
                    amount: formatCurrency(redemption.discount_amount),
                }),
            );
            setSubtotal('');
            setCustomerId('');
            setReferenceType('sales_order');
            setReferenceCode('');
            onOpenChange(false);
        } catch (mutationError) {
            const message = parseApiError(mutationError).message;
            setError(message);
            toast.error(message);
        }
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                if (!next) {
                    close();
                }
            }}
        >
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>
                        {t('sales_promotions.redeem.title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('sales_promotions.redeem.description', {
                            code: coupon.code,
                        })}
                    </DialogDescription>
                </DialogHeader>

                <form
                    className="space-y-3"
                    onSubmit={(event) => {
                        void submit(event);
                    }}
                >
                    <div className="rounded-lg bg-secondary p-3">
                        <div className="text-xs text-muted-foreground">
                            {t('sales_promotions.coupons.code')}
                        </div>
                        <div className="font-medium">{coupon.code}</div>
                    </div>

                    <div className="space-y-1">
                        <Label htmlFor="redeem-subtotal">
                            {t('sales_promotions.redeem.subtotal')}
                        </Label>
                        <Input
                            id="redeem-subtotal"
                            inputMode="decimal"
                            value={subtotal}
                            onChange={(event) => {
                                setSubtotal(event.target.value);
                                setError(null);
                            }}
                            placeholder={t(
                                'sales_promotions.evaluator.subtotal_placeholder',
                            )}
                        />
                    </div>

                    <div className="space-y-1">
                        <Label htmlFor="redeem-customer">
                            {t('sales_promotions.redeem.customer_id')}
                        </Label>
                        <Input
                            id="redeem-customer"
                            inputMode="numeric"
                            value={customerId}
                            onChange={(event) =>
                                setCustomerId(event.target.value)
                            }
                            placeholder={t(
                                'sales_promotions.redeem.customer_placeholder',
                            )}
                        />
                    </div>

                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div className="space-y-1">
                            <Label htmlFor="redeem-reference-type">
                                {t('sales_promotions.redeem.reference_type')}
                            </Label>
                            <Select
                                value={referenceType}
                                onValueChange={setReferenceType}
                            >
                                <SelectTrigger id="redeem-reference-type">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {REFERENCE_TYPES.map((value) => (
                                        <SelectItem key={value} value={value}>
                                            {t(
                                                `sales_promotions.redeem.reference_${value}`,
                                            )}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>

                        <div className="space-y-1">
                            <Label htmlFor="redeem-reference-code">
                                {t('sales_promotions.redeem.reference_code')}
                            </Label>
                            <Input
                                id="redeem-reference-code"
                                value={referenceCode}
                                onChange={(event) =>
                                    setReferenceCode(event.target.value)
                                }
                                placeholder={t(
                                    'sales_promotions.redeem.reference_code_placeholder',
                                )}
                            />
                        </div>
                    </div>

                    {error ? (
                        <p
                            role="alert"
                            className="text-sm text-destructive-foreground"
                        >
                            {error}
                        </p>
                    ) : null}

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={close}
                            disabled={redeem.isPending}
                        >
                            {t('sales_promotions.action.cancel')}
                        </Button>
                        <Button type="submit" disabled={redeem.isPending}>
                            {redeem.isPending
                                ? t('sales_promotions.redeem.submitting')
                                : t('sales_promotions.redeem.submit')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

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
import { Switch } from '@/components/ui/switch';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { toDateInputValue } from '@/utils/date-format';
import { formatDate } from '@/utils/formatters';
import { Plus } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { SalesPromotionRedeemDialog } from './SalesPromotionRedeemDialog';
import type { SalesPromotion, SalesPromotionCoupon } from './types';
import { useSalesPromotionMutations } from './useSalesPromotions';

interface CouponDialogState {
    mode: 'add' | 'edit';
    coupon?: SalesPromotionCoupon;
}

interface SalesPromotionCouponsSectionProps {
    promotion: SalesPromotion;
    canEdit: boolean;
}

function nullableNumber(value: string): number | null {
    const trimmed = value.trim();

    if (trimmed === '') {
        return null;
    }

    const parsed = Number.parseInt(trimmed, 10);

    return Number.isFinite(parsed) ? parsed : null;
}

function nullableText(value: string): string | null {
    const trimmed = value.trim();

    return trimmed === '' ? null : trimmed;
}

export function SalesPromotionCouponsSection({
    promotion,
    canEdit,
}: Readonly<SalesPromotionCouponsSectionProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const { createCoupon, updateCoupon } = useSalesPromotionMutations();
    const coupons = promotion.coupons ?? [];
    const canRedeem = can('sales_promotion.redeem');
    const [dialog, setDialog] = useState<CouponDialogState | null>(null);
    const [redeemCoupon, setRedeemCoupon] =
        useState<SalesPromotionCoupon | null>(null);
    const [code, setCode] = useState('');
    const [maxUses, setMaxUses] = useState('');
    const [expiresAt, setExpiresAt] = useState('');
    const [error, setError] = useState<string | null>(null);

    const openAdd = () => {
        setCode('');
        setMaxUses('');
        setExpiresAt('');
        setError(null);
        setDialog({ mode: 'add' });
    };

    const openEdit = (coupon: SalesPromotionCoupon) => {
        setCode(coupon.code);
        setMaxUses(coupon.max_uses !== null ? String(coupon.max_uses) : '');
        setExpiresAt(
            coupon.expires_at ? toDateInputValue(coupon.expires_at) : '',
        );
        setError(null);
        setDialog({ mode: 'edit', coupon });
    };

    const closeDialog = () => {
        setDialog(null);
        setError(null);
    };

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (dialog?.mode === 'add' && code.trim() === '') {
            setError(t('sales_promotions.validation.required'));

            return;
        }

        if (dialog === null) {
            return;
        }

        setError(null);

        if (dialog.mode === 'add') {
            createCoupon.mutate(
                {
                    ulid: promotion.ulid,
                    payload: {
                        code: code.trim(),
                        max_uses: nullableNumber(maxUses),
                        expires_at: nullableText(expiresAt),
                        is_active: true,
                    },
                },
                { onSuccess: closeDialog },
            );

            return;
        }

        if (dialog.coupon) {
            updateCoupon.mutate(
                {
                    ulid: promotion.ulid,
                    couponUlid: dialog.coupon.ulid,
                    payload: {
                        max_uses: nullableNumber(maxUses),
                        expires_at: nullableText(expiresAt),
                    },
                },
                { onSuccess: closeDialog },
            );
        }
    };

    const saving = createCoupon.isPending || updateCoupon.isPending;

    return (
        <Card className="gap-3 py-4">
            <CardHeader className="flex flex-row items-start justify-between gap-3 px-4">
                <div className="space-y-1">
                    <CardTitle className="text-base">
                        {t('sales_promotions.coupons.title')}
                    </CardTitle>
                    <CardDescription>
                        {t('sales_promotions.coupons.description')}
                    </CardDescription>
                </div>
                {canEdit ? (
                    <Button
                        type="button"
                        variant="secondary"
                        size="sm"
                        onClick={openAdd}
                    >
                        <Plus className="size-3.5" />
                        {t('sales_promotions.action.add_coupon')}
                    </Button>
                ) : null}
            </CardHeader>
            <CardContent className="px-4">
                {coupons.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('sales_promotions.coupons.empty')}
                    </p>
                ) : (
                    <>
                        <div className="hidden overflow-x-auto md:block">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>
                                            {t('sales_promotions.coupons.code')}
                                        </TableHead>
                                        <TableHead>
                                            {t('sales_promotions.coupons.used')}
                                        </TableHead>
                                        <TableHead>
                                            {t(
                                                'sales_promotions.coupons.max_uses',
                                            )}
                                        </TableHead>
                                        <TableHead>
                                            {t(
                                                'sales_promotions.coupons.expires_at',
                                            )}
                                        </TableHead>
                                        <TableHead>
                                            {t(
                                                'sales_promotions.coupons.active',
                                            )}
                                        </TableHead>
                                        {canEdit || canRedeem ? (
                                            <TableHead className="text-right">
                                                {t(
                                                    'sales_promotions.column.actions',
                                                )}
                                            </TableHead>
                                        ) : null}
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {coupons.map((coupon) => (
                                        <TableRow key={coupon.ulid}>
                                            <TableCell className="font-medium">
                                                {coupon.code}
                                            </TableCell>
                                            <TableCell className="tabular-nums">
                                                {coupon.used_count}
                                            </TableCell>
                                            <TableCell className="tabular-nums">
                                                {coupon.max_uses ?? '—'}
                                            </TableCell>
                                            <TableCell>
                                                {coupon.expires_at
                                                    ? formatDate(
                                                          coupon.expires_at,
                                                          { fallback: '—' },
                                                      )
                                                    : '—'}
                                            </TableCell>
                                            <TableCell>
                                                <div className="flex items-center gap-2">
                                                    <Switch
                                                        checked={
                                                            coupon.is_active
                                                        }
                                                        disabled={
                                                            !canEdit ||
                                                            updateCoupon.isPending
                                                        }
                                                        aria-label={t(
                                                            'sales_promotions.coupons.active',
                                                        )}
                                                        onCheckedChange={(
                                                            checked,
                                                        ) =>
                                                            updateCoupon.mutate(
                                                                {
                                                                    ulid: promotion.ulid,
                                                                    couponUlid:
                                                                        coupon.ulid,
                                                                    payload: {
                                                                        is_active:
                                                                            checked,
                                                                    },
                                                                },
                                                            )
                                                        }
                                                    />
                                                    <Badge
                                                        variant={
                                                            coupon.is_active
                                                                ? 'success'
                                                                : 'neutral'
                                                        }
                                                    >
                                                        {t(
                                                            coupon.is_active
                                                                ? 'sales_promotions.coupons.active'
                                                                : 'sales_promotions.coupons.inactive',
                                                        )}
                                                    </Badge>
                                                </div>
                                            </TableCell>
                                            {canEdit || canRedeem ? (
                                                <TableCell className="text-right">
                                                    <div className="flex justify-end gap-2">
                                                        {canRedeem ? (
                                                            <Button
                                                                type="button"
                                                                variant="secondary"
                                                                size="sm"
                                                                onClick={() =>
                                                                    setRedeemCoupon(
                                                                        coupon,
                                                                    )
                                                                }
                                                            >
                                                                {t(
                                                                    'sales_promotions.redeem.submit',
                                                                )}
                                                            </Button>
                                                        ) : null}
                                                        {canEdit ? (
                                                            <Button
                                                                type="button"
                                                                variant="secondary"
                                                                size="sm"
                                                                onClick={() =>
                                                                    openEdit(
                                                                        coupon,
                                                                    )
                                                                }
                                                            >
                                                                {t(
                                                                    'sales_promotions.action.edit',
                                                                )}
                                                            </Button>
                                                        ) : null}
                                                    </div>
                                                </TableCell>
                                            ) : null}
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>

                        <div className="space-y-2 md:hidden">
                            {coupons.map((coupon) => (
                                <div
                                    key={coupon.ulid}
                                    className="space-y-2 rounded-xl bg-secondary p-3"
                                >
                                    <div className="flex items-start justify-between gap-2">
                                        <div>
                                            <p className="font-medium">
                                                {coupon.code}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                {t(
                                                    'sales_promotions.coupons.used',
                                                )}
                                                : {coupon.used_count}
                                                {coupon.max_uses !== null
                                                    ? ` / ${coupon.max_uses}`
                                                    : ''}
                                            </p>
                                        </div>
                                        <Badge
                                            variant={
                                                coupon.is_active
                                                    ? 'success'
                                                    : 'neutral'
                                            }
                                        >
                                            {t(
                                                coupon.is_active
                                                    ? 'sales_promotions.coupons.active'
                                                    : 'sales_promotions.coupons.inactive',
                                            )}
                                        </Badge>
                                    </div>
                                    <p className="text-xs text-muted-foreground">
                                        {t(
                                            'sales_promotions.coupons.expires_at',
                                        )}
                                        :{' '}
                                        {coupon.expires_at
                                            ? formatDate(coupon.expires_at, {
                                                  fallback: '—',
                                              })
                                            : '—'}
                                    </p>
                                    {canEdit || canRedeem ? (
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <Switch
                                                checked={coupon.is_active}
                                                disabled={
                                                    updateCoupon.isPending ||
                                                    !canEdit
                                                }
                                                aria-label={t(
                                                    'sales_promotions.coupons.active',
                                                )}
                                                onCheckedChange={(checked) =>
                                                    updateCoupon.mutate({
                                                        ulid: promotion.ulid,
                                                        couponUlid: coupon.ulid,
                                                        payload: {
                                                            is_active: checked,
                                                        },
                                                    })
                                                }
                                            />
                                            <div className="flex gap-2">
                                                {canRedeem ? (
                                                    <Button
                                                        type="button"
                                                        variant="secondary"
                                                        size="sm"
                                                        onClick={() =>
                                                            setRedeemCoupon(
                                                                coupon,
                                                            )
                                                        }
                                                    >
                                                        {t(
                                                            'sales_promotions.redeem.submit',
                                                        )}
                                                    </Button>
                                                ) : null}
                                                {canEdit ? (
                                                    <Button
                                                        type="button"
                                                        variant="secondary"
                                                        size="sm"
                                                        onClick={() =>
                                                            openEdit(coupon)
                                                        }
                                                    >
                                                        {t(
                                                            'sales_promotions.action.edit',
                                                        )}
                                                    </Button>
                                                ) : null}
                                            </div>
                                        </div>
                                    ) : null}
                                </div>
                            ))}
                        </div>
                    </>
                )}
            </CardContent>

            <Dialog
                open={dialog !== null}
                onOpenChange={(open) => {
                    if (!open && !saving) {
                        closeDialog();
                    }
                }}
            >
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            {dialog?.mode === 'edit'
                                ? t('sales_promotions.coupons.edit_title')
                                : t('sales_promotions.coupons.add_title')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('sales_promotions.coupons.description')}
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submit} className="space-y-3">
                        {dialog?.mode === 'add' ? (
                            <div className="space-y-1">
                                <Label htmlFor="coupon-code">
                                    {t('sales_promotions.coupons.code')}
                                </Label>
                                <Input
                                    id="coupon-code"
                                    value={code}
                                    onChange={(event) =>
                                        setCode(event.target.value)
                                    }
                                    required
                                    maxLength={60}
                                />
                            </div>
                        ) : null}
                        <div className="space-y-1">
                            <Label htmlFor="coupon-max-uses">
                                {t('sales_promotions.coupons.max_uses')}
                            </Label>
                            <Input
                                id="coupon-max-uses"
                                type="number"
                                min={1}
                                placeholder={t(
                                    'sales_promotions.coupons.max_uses_placeholder',
                                )}
                                value={maxUses}
                                onChange={(event) =>
                                    setMaxUses(event.target.value)
                                }
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="coupon-expires-at">
                                {t('sales_promotions.coupons.expires_at')}
                            </Label>
                            <Input
                                id="coupon-expires-at"
                                type="date"
                                placeholder={t(
                                    'sales_promotions.coupons.expires_at_placeholder',
                                )}
                                value={expiresAt}
                                onChange={(event) =>
                                    setExpiresAt(event.target.value)
                                }
                            />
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
                                onClick={closeDialog}
                                disabled={saving}
                            >
                                {t('sales_promotions.action.cancel')}
                            </Button>
                            <Button type="submit" disabled={saving}>
                                {saving
                                    ? t('sales_promotions.action.saving')
                                    : t('sales_promotions.action.save')}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {redeemCoupon ? (
                <SalesPromotionRedeemDialog
                    open
                    onOpenChange={(open) => {
                        if (!open) {
                            setRedeemCoupon(null);
                        }
                    }}
                    promotion={promotion}
                    coupon={redeemCoupon}
                />
            ) : null}
        </Card>
    );
}

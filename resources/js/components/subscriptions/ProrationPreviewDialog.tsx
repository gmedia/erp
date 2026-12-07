'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useTranslation } from '@/contexts/i18n-context';
import type { SubscriptionPlanChangePreview } from '@/types/subscription';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import type { ReactNode } from 'react';

interface ProrationPreviewDialogProps {
    preview: SubscriptionPlanChangePreview | null;
    executing: boolean;
    onConfirm: () => void;
    onBack: () => void;
}

function Row({
    label,
    children,
}: Readonly<{ label: ReactNode; children: ReactNode }>) {
    return (
        <div className="flex items-center justify-between gap-3 py-1.5 text-sm">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="text-right font-medium tabular-nums">{children}</dd>
        </div>
    );
}

/**
 * Modal pratinjau prorata (BCMath di backend): angka kredit, tagihan baru, dan
 * selisih bersih ditampilkan apa adanya dari endpoint `preview-proration`.
 */
export function ProrationPreviewDialog({
    preview,
    executing,
    onConfirm,
    onBack,
}: Readonly<ProrationPreviewDialogProps>) {
    const { t } = useTranslation();
    const money = (value: string) => formatCurrencyByRegionalSettings(value);
    const proration = preview?.proration;

    return (
        <Dialog
            open={preview !== null}
            onOpenChange={(next) => {
                if (!next && !executing) onBack();
            }}
        >
            <DialogContent className="sm:max-w-[520px]">
                <DialogHeader>
                    <DialogTitle>
                        {t('page.subscriptions.proration.title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('page.subscriptions.proration.description')}
                    </DialogDescription>
                </DialogHeader>
                {preview && proration ? (
                    <dl className="divide-y" data-testid="proration-preview">
                        <Row
                            label={
                                <LabelText
                                    label={{
                                        key: 'page.subscriptions.proration.direction',
                                        fallback: 'Change type',
                                    }}
                                />
                            }
                        >
                            <Badge
                                variant={
                                    preview.direction === 'upgrade'
                                        ? 'success'
                                        : preview.direction === 'downgrade'
                                          ? 'warning'
                                          : 'neutral'
                                }
                            >
                                <LabelText
                                    label={{
                                        key: `page.subscriptions.proration.direction.${preview.direction}`,
                                        fallback: preview.direction,
                                    }}
                                />
                            </Badge>
                        </Row>
                        <Row
                            label={
                                <LabelText
                                    label={{
                                        key: 'page.subscriptions.proration.effective_date',
                                        fallback: 'Effective date',
                                    }}
                                />
                            }
                        >
                            {formatDateByRegionalSettings(
                                proration.effective_date,
                            )}
                        </Row>
                        {proration.period_start && proration.period_end ? (
                            <Row
                                label={
                                    <LabelText
                                        label={{
                                            key: 'page.subscriptions.proration.cycle',
                                            fallback: 'Current cycle',
                                        }}
                                    />
                                }
                            >
                                {formatDateByRegionalSettings(
                                    proration.period_start,
                                )}{' '}
                                –{' '}
                                {formatDateByRegionalSettings(
                                    proration.period_end,
                                )}
                            </Row>
                        ) : null}
                        <Row
                            label={
                                <LabelText
                                    label={{
                                        key: 'page.subscriptions.proration.remaining_days',
                                        fallback: 'Remaining days',
                                    }}
                                />
                            }
                        >
                            {proration.remaining_days} / {proration.total_days}
                        </Row>
                        <Row
                            label={
                                <LabelText
                                    label={{
                                        key: 'page.subscriptions.proration.old_recurring',
                                        fallback: 'Current recurring amount',
                                    }}
                                />
                            }
                        >
                            {money(proration.old_recurring_amount)}
                        </Row>
                        <Row
                            label={
                                <LabelText
                                    label={{
                                        key: 'page.subscriptions.proration.new_recurring',
                                        fallback: 'New recurring amount',
                                    }}
                                />
                            }
                        >
                            {money(proration.new_recurring_amount)}
                        </Row>
                        <Row
                            label={
                                <LabelText
                                    label={{
                                        key: 'page.subscriptions.proration.credit',
                                        fallback: 'Credit (unused)',
                                    }}
                                />
                            }
                        >
                            <span data-testid="proration-credit">
                                {money(proration.credit_amount)}
                            </span>
                        </Row>
                        <Row
                            label={
                                <LabelText
                                    label={{
                                        key: 'page.subscriptions.proration.charge',
                                        fallback: 'Charge (new plan)',
                                    }}
                                />
                            }
                        >
                            <span data-testid="proration-charge">
                                {money(proration.charge_amount)}
                            </span>
                        </Row>
                        <Row
                            label={
                                <LabelText
                                    label={{
                                        key: 'page.subscriptions.proration.net',
                                        fallback: 'Net amount',
                                    }}
                                />
                            }
                        >
                            <span data-testid="proration-net">
                                {money(proration.net_amount)}
                            </span>
                        </Row>
                        {proration.is_proratable ? null : (
                            <p className="pt-2 text-xs text-muted-foreground">
                                {t(
                                    'page.subscriptions.proration.not_proratable',
                                )}
                            </p>
                        )}
                    </dl>
                ) : null}
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={executing}
                        onClick={onBack}
                    >
                        {t('page.subscriptions.proration.back')}
                    </Button>
                    <Button
                        type="button"
                        disabled={executing}
                        onClick={onConfirm}
                    >
                        {executing
                            ? t('common.saving')
                            : t('page.subscriptions.proration.confirm')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

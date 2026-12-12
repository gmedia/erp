'use client';

import {
    formatPaymentAmount,
    newIdempotencyKey,
    PaymentIntentPanel,
} from '@/components/payments/PaymentIntentPanel';
import { PortalDialogShell } from '@/components/portal/PortalDialogShell';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import {
    usePortalPayInvoice,
    usePortalPaymentChannels,
} from '@/hooks/usePortalQueries';
import type { PortalInvoiceDetail, PortalPaymentIntent } from '@/types/portal';
import { handleApiError } from '@/utils/errorHandling';
import { Loader2 } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';

const CATEGORIES = ['virtual_account', 'qris'] as const;

type Category = (typeof CATEGORIES)[number];

interface PortalPayInvoiceDialogProps {
    open: boolean;
    onClose: () => void;
    invoice: PortalInvoiceDetail | null;
}

/**
 * Dialog bayar online portal pelanggan (VA/QRIS) — memanggil
 * `POST /api/portal/v1/customer/invoices/{ulid}/pay` lewat instance axios portal.
 */
export function PortalPayInvoiceDialog({
    open,
    onClose,
    invoice,
}: Readonly<PortalPayInvoiceDialogProps>) {
    const { t } = useTranslation();
    const channelsQuery = usePortalPaymentChannels(open);
    const pay = usePortalPayInvoice();
    const [category, setCategory] = useState<Category>('virtual_account');
    const [channel, setChannel] = useState('');
    const [intent, setIntent] = useState<PortalPaymentIntent | null>(null);

    const channels = useMemo(() => {
        const data = channelsQuery.data;
        if (!data) {
            return { virtual_account: [], qris: [] };
        }

        return {
            virtual_account: data.virtual_account ?? [],
            qris: data.qris ?? [],
        };
    }, [channelsQuery.data]);

    const availableCategories = CATEGORIES.filter(
        (item) => channels[item].length > 0,
    );

    useEffect(() => {
        if (!open) {
            return;
        }

        setIntent(null);
        setCategory(availableCategories[0] ?? 'virtual_account');
        setChannel('');
        // Reset hanya saat dialog dibuka / faktur berganti.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, invoice?.ulid]);

    useEffect(() => {
        const firstAvailable = CATEGORIES.find(
            (item) => channels[item].length > 0,
        );

        if (firstAvailable !== undefined && channels[category].length === 0) {
            setCategory(firstAvailable);
        }
    }, [category, channels]);

    useEffect(() => {
        const codes = channels[category];
        if (codes.length > 0 && !codes.includes(channel)) {
            setChannel(codes[0] ?? '');
        }
    }, [category, channel, channels]);

    const issue = (): void => {
        if (!invoice || channel === '') {
            return;
        }

        pay.mutate(
            {
                invoiceUlid: invoice.ulid,
                channelCategory: category,
                channelCode: channel,
                idempotencyKey: newIdempotencyKey(),
            },
            {
                onSuccess: (data) => setIntent(data),
                onError: (error) =>
                    handleApiError(error, t('portal_ui.pay.issue_failed')),
            },
        );
    };

    return (
        <PortalDialogShell
            open={open}
            onClose={onClose}
            title={t('portal_ui.pay.title')}
            description={t('portal_ui.pay.description')}
            testId="portal-pay-dialog"
            footer={
                <>
                    {intent === null ? (
                        <Button
                            type="button"
                            data-testid="portal-pay-issue"
                            disabled={
                                pay.isPending ||
                                channel === '' ||
                                invoice === null ||
                                availableCategories.length === 0
                            }
                            onClick={issue}
                        >
                            {pay.isPending ? (
                                <Loader2 className="mr-2 size-4 animate-spin" />
                            ) : null}
                            {pay.isPending
                                ? t('portal_ui.pay.issuing')
                                : t('portal_ui.pay.issue')}
                        </Button>
                    ) : null}
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('common.close')}
                    </Button>
                </>
            }
        >
            {invoice ? (
                <div className="space-y-3 text-sm">
                    <div className="grid grid-cols-2 gap-2 rounded-md border p-3">
                        <span className="text-muted-foreground">
                            {t('portal_ui.invoice.number')}
                        </span>
                        <span className="text-right font-medium">
                            {invoice.invoice_number}
                        </span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.invoice.outstanding')}
                        </span>
                        <span className="text-right font-medium tabular-nums">
                            {formatPaymentAmount(
                                invoice.outstanding_amount,
                                invoice.currency,
                            )}
                        </span>
                    </div>

                    {intent === null ? (
                        <div className="space-y-3">
                            {channelsQuery.isError ||
                            availableCategories.length === 0 ? (
                                <p className="text-sm text-destructive-foreground">
                                    {t('portal_ui.pay.no_channels')}
                                </p>
                            ) : null}

                            <div className="space-y-1.5">
                                <Label>{t('portal_ui.pay.category')}</Label>
                                <Select
                                    value={category}
                                    onValueChange={(next) =>
                                        setCategory(next as Category)
                                    }
                                >
                                    <SelectTrigger
                                        data-testid="portal-pay-category"
                                        aria-label={t('portal_ui.pay.category')}
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {availableCategories.map((item) => (
                                            <SelectItem key={item} value={item}>
                                                {t(
                                                    `portal_ui.pay.category_${item}`,
                                                )}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            <div className="space-y-1.5">
                                <Label>{t('portal_ui.pay.channel')}</Label>
                                <Select
                                    value={channel}
                                    onValueChange={setChannel}
                                >
                                    <SelectTrigger
                                        data-testid="portal-pay-channel"
                                        aria-label={t('portal_ui.pay.channel')}
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {channels[category].map((code) => (
                                            <SelectItem key={code} value={code}>
                                                {code}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            {channelsQuery.data?.sandbox ? (
                                <p className="text-xs text-muted-foreground">
                                    {t('portal_ui.pay.sandbox')}
                                </p>
                            ) : null}
                        </div>
                    ) : (
                        <PaymentIntentPanel
                            intent={intent}
                            translationPrefix="portal_ui.pay"
                            statusKeyPrefix="portal_ui"
                            testId="portal-pay-intent"
                        />
                    )}
                </div>
            ) : null}
        </PortalDialogShell>
    );
}

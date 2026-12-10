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
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import { useClipboard } from '@/hooks/use-clipboard';
import axios from '@/lib/axios';
import type { CustomerInvoice } from '@/types/customer-invoice';
import type {
    AvailablePaymentGateway,
    PaymentIntent,
} from '@/types/payment-gateway';
import { handleApiError } from '@/utils/errorHandling';
import { formatDateTime } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Check, Copy, Loader2 } from 'lucide-react';
import { QRCodeSVG } from 'qrcode.react';
import { useEffect, useMemo, useState } from 'react';
import { toast } from 'sonner';

interface PayInvoiceDialogProps {
    open: boolean;
    onClose: () => void;
    invoice: CustomerInvoice | null;
}

const CATEGORIES = ['virtual_account', 'qris'] as const;

type Category = (typeof CATEGORIES)[number];

/** Faktur boleh dibayar online bila belum lunas dan bermata uang IDR. */
export function canPayInvoice(invoice: CustomerInvoice | null): boolean {
    if (!invoice) return false;

    return (
        invoice.currency === 'IDR' &&
        !['draft', 'cancelled', 'void', 'paid'].includes(invoice.status) &&
        Number(invoice.amount_due) > 0
    );
}

function newIdempotencyKey(): string {
    const cryptoApi = globalThis.crypto;
    if (cryptoApi && typeof cryptoApi.randomUUID === 'function') {
        return cryptoApi.randomUUID();
    }

    const bytes = globalThis.crypto.getRandomValues(new Uint8Array(16));

    return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join(
        '',
    );
}

function formatAmount(amount: string, currency: string): string {
    return formatCurrencyByRegionalSettings(amount, { currency });
}

function CopyButton({
    value,
    testId,
}: Readonly<{ value: string; testId: string }>) {
    const { t } = useTranslation();
    const [copiedText, copy] = useClipboard();
    const copied = copiedText === value;

    return (
        <Button
            type="button"
            variant="outline"
            size="sm"
            data-testid={testId}
            onClick={() =>
                void copy(value).then((ok) =>
                    ok
                        ? toast.success(t('page.pay_invoice.copied'))
                        : toast.error(t('page.pay_invoice.copy_failed')),
                )
            }
        >
            {copied ? (
                <Check className="mr-1 size-4" />
            ) : (
                <Copy className="mr-1 size-4" />
            )}
            {t('page.pay_invoice.copy')}
        </Button>
    );
}

export function PayInvoiceDialog({
    open,
    onClose,
    invoice,
}: Readonly<PayInvoiceDialogProps>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [gatewayUlid, setGatewayUlid] = useState('');
    const [category, setCategory] = useState<Category>('virtual_account');
    const [channel, setChannel] = useState('');
    const [intent, setIntent] = useState<PaymentIntent | null>(null);

    const gatewaysQuery = useQuery({
        queryKey: ['payment-gateway-configs', 'available'],
        enabled: open,
        retry: false,
        staleTime: 60_000,
        queryFn: async () => {
            const response = await axios.get(
                '/api/payment-gateway-configs/available',
            );

            return (response.data?.data ?? []) as AvailablePaymentGateway[];
        },
    });

    const openIntentsQuery = useQuery({
        queryKey: ['payment-intents', 'invoice', invoice?.id ?? null],
        enabled: open && invoice !== null,
        retry: false,
        queryFn: async () => {
            const response = await axios.get('/api/payment-intents', {
                params: {
                    customer_invoice_id: invoice?.id,
                    per_page: 5,
                    sort: 'created_at',
                    direction: 'desc',
                },
            });

            return (response.data?.data ?? []) as PaymentIntent[];
        },
    });

    const gateways = useMemo(
        () => gatewaysQuery.data ?? [],
        [gatewaysQuery.data],
    );
    const gateway = gateways.find((item) => item.ulid === gatewayUlid) ?? null;
    const channels = useMemo(
        () => gateway?.channels[category] ?? [],
        [gateway, category],
    );

    // Reset penuh tiap dialog dibuka / faktur berganti.
    useEffect(() => {
        if (!open) return;
        setIntent(null);
        setGatewayUlid('');
        setCategory('virtual_account');
        setChannel('');
    }, [open, invoice?.id]);

    useEffect(() => {
        const first = gateways[0];
        if (gatewayUlid === '' && first !== undefined) {
            setGatewayUlid(first.ulid);
        }
    }, [gatewayUlid, gateways]);

    useEffect(() => {
        setChannel(channels[0]?.code ?? '');
    }, [channels]);

    // Lanjutkan instruksi yang masih terbuka agar pengguna tidak menerbitkan duplikat.
    useEffect(() => {
        if (intent !== null) return;

        const resumable = (openIntentsQuery.data ?? []).find((item) =>
            ['created', 'awaiting_payment'].includes(item.status),
        );

        if (resumable !== undefined) {
            setIntent(resumable);
        }
    }, [intent, openIntentsQuery.data]);

    const issue = useMutation({
        mutationFn: async () => {
            if (!invoice || !gateway) throw new Error('missing context');
            const response = await axios.post('/api/payment-intents', {
                customer_invoice_id: invoice.id,
                payment_gateway_config_id: gateway.id,
                channel_category: category,
                channel_code: channel,
                idempotency_key: newIdempotencyKey(),
            });

            return response.data?.data as PaymentIntent;
        },
        onSuccess: (data) => setIntent(data),
        onError: (error) =>
            handleApiError(error, t('page.pay_invoice.issue_failed')),
    });

    const inquire = useMutation({
        mutationFn: async (intentUlid: string) =>
            (await axios.post(`/api/payment-intents/${intentUlid}/inquire`))
                .data?.data as PaymentIntent,
        onSuccess: (data) => {
            setIntent(data);
            if (
                data.status === 'succeeded' ||
                data.status === 'partially_paid'
            ) {
                toast.success(t('page.pay_invoice.paid_message'));
                void queryClient.invalidateQueries({
                    queryKey: ['customer-invoices'],
                });
            } else {
                toast.info(t('page.pay_invoice.still_pending'));
            }
        },
        onError: (error) =>
            handleApiError(error, t('page.pay_invoice.action_failed')),
    });

    const cancel = useMutation({
        mutationFn: async (intentUlid: string) =>
            (await axios.post(`/api/payment-intents/${intentUlid}/cancel`)).data
                ?.data as PaymentIntent,
        onSuccess: (data) => {
            setIntent(data);
            toast.success(t('page.pay_invoice.cancelled_message'));
        },
        onError: (error) =>
            handleApiError(error, t('page.pay_invoice.action_failed')),
    });

    const busy = issue.isPending || inquire.isPending || cancel.isPending;
    const settled =
        intent !== null &&
        ['succeeded', 'partially_paid', 'overpaid_settled'].includes(
            intent.status,
        );
    const openIntent =
        intent !== null &&
        ['created', 'awaiting_payment'].includes(intent.status);

    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent
                mobileFullscreen
                className="max-h-dvh gap-3 overflow-y-auto p-4 sm:max-w-lg"
                data-testid="pay-invoice-dialog"
            >
                <DialogHeader>
                    <DialogTitle>{t('page.pay_invoice.title')}</DialogTitle>
                    <DialogDescription>
                        {t('page.pay_invoice.description')}
                    </DialogDescription>
                </DialogHeader>

                {invoice ? (
                    <div className="space-y-3 text-sm">
                        <div className="grid grid-cols-2 gap-2 rounded-md border p-3">
                            <span className="text-muted-foreground">
                                {t('page.pay_invoice.invoice')}
                            </span>
                            <span className="text-right font-medium">
                                {invoice.invoice_number ?? '-'}
                            </span>
                            <span className="text-muted-foreground">
                                {t('page.pay_invoice.amount_due')}
                            </span>
                            <span className="text-right font-medium tabular-nums">
                                {formatAmount(
                                    invoice.amount_due,
                                    invoice.currency,
                                )}
                            </span>
                        </div>

                        {intent === null ? (
                            <div className="space-y-3">
                                {gatewaysQuery.isError ? (
                                    <p className="text-sm text-destructive-foreground">
                                        {t('page.pay_invoice.action_failed')}
                                    </p>
                                ) : null}
                                {gateways.length === 0 &&
                                !gatewaysQuery.isLoading ? (
                                    <p className="text-sm text-muted-foreground">
                                        {t('page.pay_invoice.no_channel')}
                                    </p>
                                ) : null}

                                <div className="space-y-1.5">
                                    <Label>
                                        {t('page.pay_invoice.gateway')}
                                    </Label>
                                    <Select
                                        value={gatewayUlid}
                                        onValueChange={setGatewayUlid}
                                    >
                                        <SelectTrigger
                                            data-testid="pay-invoice-gateway"
                                            aria-label={t(
                                                'page.pay_invoice.gateway',
                                            )}
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {gateways.map((item) => (
                                                <SelectItem
                                                    key={item.ulid}
                                                    value={item.ulid}
                                                >
                                                    {item.display_label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>

                                <div className="space-y-1.5">
                                    <Label>
                                        {t('page.pay_invoice.category')}
                                    </Label>
                                    <Select
                                        value={category}
                                        onValueChange={(next) =>
                                            setCategory(next as Category)
                                        }
                                    >
                                        <SelectTrigger
                                            data-testid="pay-invoice-category"
                                            aria-label={t(
                                                'page.pay_invoice.category',
                                            )}
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {CATEGORIES.filter(
                                                (item) =>
                                                    (gateway?.channels[item]
                                                        ?.length ?? 0) > 0,
                                            ).map((item) => (
                                                <SelectItem
                                                    key={item}
                                                    value={item}
                                                >
                                                    {t(
                                                        `page.pay_invoice.category_${item}`,
                                                    )}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>

                                <div className="space-y-1.5">
                                    <Label>
                                        {t('page.pay_invoice.channel')}
                                    </Label>
                                    <Select
                                        value={channel}
                                        onValueChange={setChannel}
                                    >
                                        <SelectTrigger
                                            data-testid="pay-invoice-channel"
                                            aria-label={t(
                                                'page.pay_invoice.channel',
                                            )}
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {channels.map((item) => (
                                                <SelectItem
                                                    key={item.code}
                                                    value={item.code}
                                                >
                                                    {item.code}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>

                                {gateway?.is_sandbox ? (
                                    <p className="text-xs text-muted-foreground">
                                        {t('page.pay_invoice.sandbox_notice')}
                                    </p>
                                ) : null}
                            </div>
                        ) : (
                            <IntentPanel intent={intent} />
                        )}
                    </div>
                ) : null}

                <DialogFooter className="gap-2 sm:gap-2">
                    {intent === null ? (
                        <Button
                            type="button"
                            data-testid="pay-invoice-issue"
                            disabled={
                                busy ||
                                !gateway ||
                                channel === '' ||
                                invoice === null
                            }
                            onClick={() => issue.mutate()}
                        >
                            {issue.isPending ? (
                                <Loader2 className="mr-2 size-4 animate-spin" />
                            ) : null}
                            {issue.isPending
                                ? t('page.pay_invoice.issuing')
                                : t('page.pay_invoice.issue')}
                        </Button>
                    ) : (
                        <>
                            <Button
                                type="button"
                                variant="outline"
                                data-testid="pay-invoice-check"
                                disabled={busy || settled}
                                onClick={() => inquire.mutate(intent.ulid)}
                            >
                                {inquire.isPending
                                    ? t('page.pay_invoice.checking')
                                    : t('page.pay_invoice.check_status')}
                            </Button>
                            <Button
                                type="button"
                                variant="destructive"
                                data-testid="pay-invoice-cancel"
                                disabled={busy || !openIntent}
                                onClick={() => cancel.mutate(intent.ulid)}
                            >
                                {cancel.isPending
                                    ? t('page.pay_invoice.cancelling')
                                    : t('page.pay_invoice.cancel_intent')}
                            </Button>
                        </>
                    )}
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('common.close')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function IntentPanel({ intent }: Readonly<{ intent: PaymentIntent }>) {
    const { t } = useTranslation();
    const vaNumber = intent.presentation_payload?.va_number;
    const qrString = intent.presentation_payload?.qr_string;
    const total = intent.requested_amount;
    const surcharge = intent.customer_surcharge_amount;
    const principal = (
        (Math.round(Number(total) * 100) -
            Math.round(Number(surcharge) * 100)) /
        100
    ).toFixed(2);

    return (
        <div className="space-y-3" data-testid="pay-invoice-intent">
            <div className="grid grid-cols-2 gap-2 rounded-md border p-3">
                <span className="text-muted-foreground">
                    {t('page.pay_invoice.principal')}
                </span>
                <span className="text-right tabular-nums">
                    {formatAmount(principal, intent.currency)}
                </span>
                <span className="text-muted-foreground">
                    {t('page.pay_invoice.surcharge')}
                </span>
                <span
                    className="text-right tabular-nums"
                    data-testid="pay-invoice-surcharge"
                >
                    {formatAmount(surcharge, intent.currency)}
                </span>
                <span className="font-medium">
                    {t('page.pay_invoice.total')}
                </span>
                <span className="text-right font-medium tabular-nums">
                    {formatAmount(total, intent.currency)}
                </span>
                <span className="text-muted-foreground">
                    {t('page.pay_invoice.expires_at')}
                </span>
                <span className="text-right">
                    {formatDateTime(intent.expires_at)}
                </span>
                <span className="text-muted-foreground">
                    {t('page.pay_invoice.status')}
                </span>
                <span
                    className="text-right font-medium"
                    data-testid="pay-invoice-status"
                >
                    {t(`page.pay_invoice.status_${intent.status}`)}
                </span>
            </div>

            {vaNumber ? (
                <div className="space-y-1.5">
                    <Label>{t('page.pay_invoice.va_number')}</Label>
                    <div className="flex flex-wrap items-center gap-2">
                        <code
                            className="rounded-md border px-2 py-1 font-mono text-base"
                            data-testid="pay-invoice-va-number"
                        >
                            {vaNumber}
                        </code>
                        <CopyButton
                            value={vaNumber}
                            testId="pay-invoice-copy-va"
                        />
                    </div>
                </div>
            ) : null}

            {qrString ? (
                <div className="space-y-1.5">
                    <Label>{t('page.pay_invoice.qris_hint')}</Label>
                    {/* QRIS dirender lokal menjadi SVG inline; tidak ada request gambar eksternal. */}
                    <div className="flex justify-center rounded-md border bg-white p-3">
                        <QRCodeSVG
                            value={qrString}
                            size={192}
                            level="M"
                            aria-label={t('page.pay_invoice.qris_label')}
                            data-testid="pay-invoice-qris"
                        />
                    </div>
                </div>
            ) : null}

            {intent.status === 'succeeded' ||
            intent.status === 'partially_paid' ||
            intent.status === 'overpaid_settled' ? (
                <p className="text-sm font-medium text-success">
                    {t('page.pay_invoice.paid_message')}
                </p>
            ) : null}
        </div>
    );
}

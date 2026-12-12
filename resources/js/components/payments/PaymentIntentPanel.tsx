'use client';

import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/contexts/i18n-context';
import { useClipboard } from '@/hooks/use-clipboard';
import { formatDateTime } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { Check, Copy } from 'lucide-react';
import { QRCodeSVG } from 'qrcode.react';
import { toast } from 'sonner';

/**
 * Bentuk minimal instruksi pembayaran yang dapat dirender panel bersama; dipenuhi oleh
 * `PaymentIntent` internal dan `PortalPaymentIntent` portal pelanggan.
 */
export interface PaymentIntentPresentation {
    currency: string;
    requested_amount: string;
    customer_surcharge_amount: string;
    status: string;
    presentation_payload: {
        va_number?: string;
        qr_string?: string;
        [key: string]: unknown;
    } | null;
    expires_at: string;
}

/**
 * Panel instruksi pembayaran VA/QRIS bersama untuk dialog staf internal
 * (`PayInvoiceDialog`) dan portal pelanggan (`PortalPayInvoiceDialog`) — T5B-PR3, #1294.
 */
export function formatPaymentAmount(amount: string, currency: string): string {
    return formatCurrencyByRegionalSettings(amount, { currency });
}

export function newIdempotencyKey(): string {
    const cryptoApi = globalThis.crypto;
    if (cryptoApi && typeof cryptoApi.randomUUID === 'function') {
        return cryptoApi.randomUUID();
    }

    const bytes = globalThis.crypto.getRandomValues(new Uint8Array(16));

    return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join(
        '',
    );
}

interface PaymentCopyButtonProps {
    value: string;
    testId: string;
    /** Prefiks kunci terjemahan (`page.pay_invoice` atau `portal_ui.pay`). */
    translationPrefix?: string;
}

export function PaymentCopyButton({
    value,
    testId,
    translationPrefix = 'page.pay_invoice',
}: Readonly<PaymentCopyButtonProps>) {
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
                        ? toast.success(t(`${translationPrefix}.copied`))
                        : toast.error(t(`${translationPrefix}.copy_failed`)),
                )
            }
        >
            {copied ? (
                <Check className="mr-1 size-4" />
            ) : (
                <Copy className="mr-1 size-4" />
            )}
            {t(`${translationPrefix}.copy`)}
        </Button>
    );
}

interface PaymentIntentPanelProps {
    intent: PaymentIntentPresentation;
    /** Prefiks label panel (`page.pay_invoice` atau `portal_ui.pay`). */
    translationPrefix?: string;
    /** Prefiks status (`page.pay_invoice` atau `portal_ui`). */
    statusKeyPrefix?: string;
    testId?: string;
}

function panelTestId(panelId: string, suffix: string): string {
    return panelId === 'pay-invoice-intent'
        ? `pay-invoice-${suffix}`
        : `${panelId}-${suffix}`;
}

export function PaymentIntentPanel({
    intent,
    translationPrefix = 'page.pay_invoice',
    statusKeyPrefix = 'page.pay_invoice',
    testId = 'pay-invoice-intent',
}: Readonly<PaymentIntentPanelProps>) {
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
        <div className="space-y-3" data-testid={testId}>
            <div className="grid grid-cols-2 gap-2 rounded-md border p-3">
                <span className="text-muted-foreground">
                    {t(`${translationPrefix}.principal`)}
                </span>
                <span className="text-right tabular-nums">
                    {formatPaymentAmount(principal, intent.currency)}
                </span>
                <span className="text-muted-foreground">
                    {t(`${translationPrefix}.surcharge`)}
                </span>
                <span
                    className="text-right tabular-nums"
                    data-testid={panelTestId(testId, 'surcharge')}
                >
                    {formatPaymentAmount(surcharge, intent.currency)}
                </span>
                <span className="font-medium">
                    {t(`${translationPrefix}.total`)}
                </span>
                <span className="text-right font-medium tabular-nums">
                    {formatPaymentAmount(total, intent.currency)}
                </span>
                <span className="text-muted-foreground">
                    {t(`${translationPrefix}.expires_at`)}
                </span>
                <span className="text-right">
                    {formatDateTime(intent.expires_at)}
                </span>
                <span className="text-muted-foreground">
                    {t(`${translationPrefix}.status`)}
                </span>
                <span
                    className="text-right font-medium"
                    data-testid={panelTestId(testId, 'status')}
                >
                    {t(`${statusKeyPrefix}.status_${intent.status}`)}
                </span>
            </div>

            {vaNumber ? (
                <div className="space-y-1.5">
                    <Label>{t(`${translationPrefix}.va_number`)}</Label>
                    <div className="flex flex-wrap items-center gap-2">
                        <code
                            className="rounded-md border px-2 py-1 font-mono text-base"
                            data-testid={panelTestId(testId, 'va-number')}
                        >
                            {vaNumber}
                        </code>
                        <PaymentCopyButton
                            value={vaNumber}
                            testId={panelTestId(testId, 'copy-va')}
                            translationPrefix={translationPrefix}
                        />
                    </div>
                </div>
            ) : null}

            {qrString ? (
                <div className="space-y-1.5">
                    <Label>{t(`${translationPrefix}.qris_hint`)}</Label>
                    {/* QRIS dirender lokal menjadi SVG inline; tidak ada request gambar eksternal. */}
                    <div className="flex justify-center rounded-md border bg-white p-3">
                        <QRCodeSVG
                            value={qrString}
                            size={192}
                            level="M"
                            aria-label={t(`${translationPrefix}.qris_label`)}
                            data-testid={panelTestId(testId, 'qris')}
                        />
                    </div>
                </div>
            ) : null}

            {intent.status === 'succeeded' ||
            intent.status === 'partially_paid' ||
            intent.status === 'overpaid_settled' ? (
                <p className="text-sm font-medium text-success">
                    {t(`${translationPrefix}.paid_message`)}
                </p>
            ) : null}
        </div>
    );
}

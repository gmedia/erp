'use client';

import { useQuery } from '@tanstack/react-query';
import { useFormContext, useWatch } from 'react-hook-form';

import { BASE_CURRENCY_CODE } from '@/components/fx/fx-helpers';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import axiosInstance from '@/lib/axios';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import {
    formatCurrencyByRegionalSettings,
    formatNumberByRegionalSettings,
} from '@/utils/number-format';

const ISO_DATE = /^\d{4}-\d{2}-\d{2}$/;
const PLAIN_RATE = /^\d{1,12}(\.\d{1,6})?$/;
const PLAIN_AMOUNT = /^\d{1,13}(\.\d{1,2})?$/;

interface ResolvedRate {
    rate: string;
    effective_from: string | null;
}

interface TreasuryFxPreviewProps {
    currency: string;
    /** Tanggal dokumen (yyyy-MM-dd): kurs komersial efektif diresolusi pada tanggal ini. */
    date: string;
    /** Kurs manual (kosong = pakai kurs komersial efektif). */
    rate: string;
    /** Nominal dokumen dalam mata uang dokumen, untuk perkiraan nilai IDR. */
    amount: string;
}

const formatRate = (value: string) =>
    formatNumberByRegionalSettings(Number(value), {
        minimumFractionDigits: 0,
        maximumFractionDigits: 6,
    });

/**
 * Pratinjau kurs komersial PSAK 10 untuk dokumen bermata uang asing: kurs yang akan dipakai
 * (manual atau efektif pada tanggal dokumen) beserta perkiraan nilai dasar IDR. Hanya informasi;
 * backend tetap menetapkan kurs dan nilai dasar saat disimpan.
 */
export function TreasuryFxPreview({
    currency,
    date,
    rate,
    amount,
}: Readonly<TreasuryFxPreviewProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const foreign = currency !== '' && currency !== BASE_CURRENCY_CODE;
    const manualRate = PLAIN_RATE.test(rate) && Number(rate) > 0 ? rate : null;
    const canResolve = can('exchange_rate');

    const resolved = useQuery({
        queryKey: ['treasury-fx-preview', currency, date],
        enabled:
            foreign && manualRate === null && canResolve && ISO_DATE.test(date),
        retry: false,
        queryFn: async () => {
            const response = await axiosInstance.get<{ data: ResolvedRate }>(
                '/api/exchange-rates/resolve',
                {
                    params: {
                        from_currency: currency,
                        rate_type: 'commercial_psak10',
                        date,
                    },
                },
            );

            return response.data.data;
        },
    });

    const appliedRate = manualRate ?? resolved.data?.rate ?? null;
    const estimate =
        appliedRate !== null && PLAIN_AMOUNT.test(amount)
            ? Math.round(Number(amount) * Number(appliedRate) * 100) / 100
            : null;
    const params = {
        currency,
        date: formatDateByRegionalSettings(date),
        rate: appliedRate === null ? '' : formatRate(appliedRate),
    };

    let message: string;
    if (!foreign) {
        message = t('form_fields.treasury_fx.base_currency');
    } else if (manualRate !== null) {
        message = t('form_fields.treasury_fx.manual', params);
    } else if (!canResolve || !ISO_DATE.test(date)) {
        // Tanpa izin resolusi atau tanggal belum valid: tidak ada query, jadi jangan menampilkan status memuat.
        message = t('form_fields.treasury_fx.automatic');
    } else if (resolved.data) {
        message = t('form_fields.treasury_fx.resolved', params);
    } else if (resolved.isError) {
        message = t('form_fields.treasury_fx.unavailable', params);
    } else {
        message = t('form_fields.treasury_fx.loading');
    }

    return (
        <div
            data-testid="treasury-fx-preview"
            className="space-y-1 rounded-md border bg-muted/40 p-3 text-sm"
        >
            <p className="font-medium">{t('form_fields.treasury_fx.title')}</p>
            <p className="text-muted-foreground">{message}</p>
            {foreign && estimate !== null && (
                <p className="font-medium tabular-nums">
                    {t('form_fields.treasury_fx.estimate', {
                        amount: formatCurrencyByRegionalSettings(estimate, {
                            currency: BASE_CURRENCY_CODE,
                        }),
                    })}
                </p>
            )}
        </div>
    );
}

interface FormFxPreviewProps {
    /** Nama field mata uang formulir; abaikan bila mata uang tetap (`currency`). */
    currencyName?: string;
    /** Mata uang tetap dokumen (dialog penyelesaian). */
    currency?: string;
    dateName: string;
    rateName: string;
    amountName?: string;
    /** Nominal turunan (mis. total baris klaim) bila tidak ada kolom `amountName`. */
    amount?: string;
}

/** Penghubung `TreasuryFxPreview` ke nilai formulir react-hook-form. */
export function FormFxPreview({
    currencyName,
    currency,
    dateName,
    rateName,
    amountName,
    amount,
}: Readonly<FormFxPreviewProps>) {
    const { control } = useFormContext();
    const [watchedCurrency, date, rate, formAmount] = useWatch({
        control,
        name: [
            currencyName ?? dateName,
            dateName,
            rateName,
            amountName ?? dateName,
        ],
    }) as string[];

    return (
        <TreasuryFxPreview
            currency={currency ?? (currencyName ? (watchedCurrency ?? '') : '')}
            date={date ?? ''}
            rate={rate ?? ''}
            amount={amount ?? (amountName ? (formAmount ?? '') : '')}
        />
    );
}

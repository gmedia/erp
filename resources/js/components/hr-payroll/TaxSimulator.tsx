'use client';

import { DatePickerField } from '@/components/common/DatePickerField';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Form } from '@/components/ui/form';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import {
    type PayrollTaxPreviewResult,
    type TaxSimulationFormData,
} from '@/types/hr-payroll';
import { handleApiError } from '@/utils/errorHandling';
import { taxSimulationFormSchema } from '@/utils/hr-payroll-schemas';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { zodResolver } from '@hookform/resolvers/zod';
import { useState } from 'react';
import { useForm, useWatch } from 'react-hook-form';

const PTKP_CODES = [
    'TK/0',
    'TK/1',
    'TK/2',
    'TK/3',
    'K/0',
    'K/1',
    'K/2',
    'K/3',
    'K/I/0',
    'K/I/1',
    'K/I/2',
    'K/I/3',
];

function todayIso(): string {
    return new Date().toISOString().slice(0, 10);
}

function buildPayload(values: TaxSimulationFormData) {
    const base = {
        mode: values.mode,
        as_of_date: values.as_of_date,
        ptkp_code: values.ptkp_code,
        method: values.method,
        ...(values.bpjs_wage === '' ? {} : { bpjs_wage: values.bpjs_wage }),
        ...(values.bpjs_wage === '' ? {} : { jkk_program: 'jkk_low' }),
    };

    if (values.mode === 'december') {
        return {
            ...base,
            ytd_taxable_gross: values.ytd_taxable_gross,
            ytd_employee_jht_jp: values.ytd_employee_jht_jp,
            ytd_pph21_paid: values.ytd_pph21_paid,
            months_worked: Number(values.months_worked),
        };
    }

    return { ...base, taxable_gross: values.taxable_gross };
}

function money(value: unknown): string {
    return formatCurrencyByRegionalSettings(String(value ?? '0'), {
        currency: 'IDR',
    });
}

function ResultRow({
    label,
    value,
}: Readonly<{ label: string; value: string }>) {
    return (
        <div className="flex items-baseline justify-between gap-3 border-b border-border py-1.5 text-sm last:border-0">
            <span className="text-muted-foreground">{label}</span>
            <span className="font-medium tabular-nums">{value}</span>
        </div>
    );
}

function SimulationResult({
    result,
}: Readonly<{ result: PayrollTaxPreviewResult }>) {
    const { t } = useTranslation();
    const prefix = 'page.hr_payroll_settings';
    const tax = result.pph21;
    const isMonthly = result.mode === 'monthly';

    return (
        <Card data-testid="tax-simulation-result">
            <CardHeader>
                <CardTitle className="text-base">
                    {t(`${prefix}.sim_result`)}
                </CardTitle>
            </CardHeader>
            <CardContent>
                {isMonthly ? (
                    <>
                        <ResultRow
                            label={t(`${prefix}.sim_rate`)}
                            value={`${String(tax.rate_percent)}%`}
                        />
                        <ResultRow
                            label={t(`${prefix}.sim_ter_category`)}
                            value={String(tax.ter_category ?? '-')}
                        />
                        <ResultRow
                            label={t(`${prefix}.sim_pph21`)}
                            value={money(tax.pph21)}
                        />
                    </>
                ) : (
                    <>
                        <ResultRow
                            label={t(`${prefix}.sim_annual_tax`)}
                            value={money(tax.annual_tax)}
                        />
                        <ResultRow
                            label={t(`${prefix}.sim_ytd_paid`)}
                            value={money(tax.ytd_pph21_paid)}
                        />
                        <ResultRow
                            label={t(`${prefix}.sim_december_pph21`)}
                            value={money(tax.december_pph21)}
                        />
                    </>
                )}
                <ResultRow
                    label={t(`${prefix}.sim_tax_allowance`)}
                    value={money(tax.tax_allowance)}
                />
                {result.bpjs && (
                    <>
                        <ResultRow
                            label={t(`${prefix}.sim_bpjs_employer`)}
                            value={money(result.bpjs.total_employer)}
                        />
                        <ResultRow
                            label={t(`${prefix}.sim_bpjs_employee`)}
                            value={money(result.bpjs.total_employee)}
                        />
                    </>
                )}
            </CardContent>
        </Card>
    );
}

export function TaxSimulator() {
    const { t } = useTranslation();
    const prefix = 'form_fields.tax_simulation';
    const [result, setResult] = useState<PayrollTaxPreviewResult | null>(null);
    const [submitting, setSubmitting] = useState(false);

    const form = useForm<TaxSimulationFormData>({
        resolver: zodResolver(taxSimulationFormSchema),
        defaultValues: {
            mode: 'monthly',
            as_of_date: todayIso(),
            ptkp_code: 'TK/0',
            method: 'gross',
            taxable_gross: '',
            ytd_taxable_gross: '',
            ytd_employee_jht_jp: '',
            ytd_pph21_paid: '',
            months_worked: '12',
            bpjs_wage: '',
        },
    });
    const mode = useWatch({ control: form.control, name: 'mode' });

    const handleSubmit = async (values: TaxSimulationFormData) => {
        setSubmitting(true);
        try {
            const response = await axios.post<PayrollTaxPreviewResult>(
                '/api/payroll-rules/preview-tax',
                buildPayload(values),
            );
            setResult(response.data);
        } catch (error: unknown) {
            setResult(null);
            handleApiError(error, t('page.hr_payroll_settings.sim_failed'));
        } finally {
            setSubmitting(false);
        }
    };

    return (
        <div className="grid gap-4 lg:grid-cols-2">
            <Card>
                <CardHeader>
                    <CardTitle className="text-base">
                        {t('page.hr_payroll_settings.sim_title')}
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    <Form {...form}>
                        <form
                            onSubmit={form.handleSubmit(handleSubmit)}
                            className="grid gap-3 sm:grid-cols-2"
                            data-testid="tax-simulation-form"
                        >
                            <SelectField
                                name="mode"
                                label={t(`${prefix}.mode`)}
                                options={[
                                    {
                                        value: 'monthly',
                                        label: t(`${prefix}.mode_monthly`),
                                    },
                                    {
                                        value: 'december',
                                        label: t(`${prefix}.mode_december`),
                                    },
                                ]}
                            />
                            <SelectField
                                name="method"
                                label={t(`${prefix}.method`)}
                                options={[
                                    {
                                        value: 'gross',
                                        label: t(`${prefix}.method_gross`),
                                    },
                                    {
                                        value: 'gross_up',
                                        label: t(`${prefix}.method_gross_up`),
                                    },
                                ]}
                            />
                            <SelectField
                                name="ptkp_code"
                                label={t(`${prefix}.ptkp_code`)}
                                options={PTKP_CODES.map((value) => ({
                                    value,
                                    label: value,
                                }))}
                            />
                            <DatePickerField
                                name="as_of_date"
                                label={t(`${prefix}.as_of_date`)}
                            />
                            {mode === 'monthly' ? (
                                <InputField
                                    name="taxable_gross"
                                    label={t(`${prefix}.taxable_gross`)}
                                    inputMode="decimal"
                                    className="sm:col-span-2"
                                />
                            ) : (
                                <>
                                    <InputField
                                        name="ytd_taxable_gross"
                                        label={t(`${prefix}.ytd_taxable_gross`)}
                                        inputMode="decimal"
                                    />
                                    <InputField
                                        name="ytd_employee_jht_jp"
                                        label={t(
                                            `${prefix}.ytd_employee_jht_jp`,
                                        )}
                                        inputMode="decimal"
                                    />
                                    <InputField
                                        name="ytd_pph21_paid"
                                        label={t(`${prefix}.ytd_pph21_paid`)}
                                        inputMode="decimal"
                                    />
                                    <InputField
                                        name="months_worked"
                                        label={t(`${prefix}.months_worked`)}
                                        inputMode="numeric"
                                    />
                                </>
                            )}
                            <InputField
                                name="bpjs_wage"
                                label={t(`${prefix}.bpjs_wage`)}
                                inputMode="decimal"
                                className="sm:col-span-2"
                            />
                            <div className="sm:col-span-2">
                                <Button type="submit" disabled={submitting}>
                                    {submitting
                                        ? t('common.processing')
                                        : t(`${prefix}.submit`)}
                                </Button>
                            </div>
                        </form>
                    </Form>
                </CardContent>
            </Card>
            {result && <SimulationResult result={result} />}
        </div>
    );
}

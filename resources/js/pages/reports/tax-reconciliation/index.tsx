'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { PageHeader } from '@/components/common/PageHeader';
import {
    LabelText,
    TranslatedText,
    useTranslatableText,
} from '@/components/common/TranslatedText';
import {
    currentTaxPeriod,
    taxPeriodMonthOptions,
    taxPeriodYears,
} from '@/components/tax/taxPeriodOptions';
import {
    TaxReconciliationAmountCard,
    TaxReconciliationPositionBadge,
    TaxReconciliationStatusCounts,
    TaxReconciliationWithholdingTable,
    type TaxReconciliationAmountRow,
    type WithholdingSummaryRow,
} from '@/components/tax/TaxReconciliationSections';
import { TaxSummaryCards } from '@/components/tax/TaxSummaryCards';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { formatCurrency, formatNumber } from '@/utils/formatters';
import { translateOr } from '@/utils/i18nFallback';
import { useQuery } from '@tanstack/react-query';
import { Banknote, FileText, Receipt, Scale } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';

const ENDPOINT = '/api/reports/tax-reconciliation';
const ALL_BRANCHES = 'all';

interface TaxReconciliationBucket {
    dpp: string;
    ppn: string;
    ppnbm: string;
    count_by_status: Record<string, number>;
}

interface TaxReconciliationReport {
    period: { tax_period_year: number; tax_period_month: number };
    branch_id: number | null;
    vat_output: TaxReconciliationBucket;
    vat_input: TaxReconciliationBucket;
    vat_summary: { net_ppn_payable_idr: string; position: string };
    withholding_summary: WithholdingSummaryRow[];
    gl_reconciliation: {
        variance_ppn_output_idr: string;
        variance_ppn_input_idr: string;
    };
}

interface TaxReconciliationResponse {
    data: TaxReconciliationReport;
}

function bucketRows(
    prefix: string,
    bucket: TaxReconciliationBucket,
): TaxReconciliationAmountRow[] {
    return [
        {
            key: `${prefix}-dpp`,
            label: { key: 'tax_reconciliation.row.dpp', fallback: 'DPP' },
            value: bucket.dpp,
        },
        {
            key: `${prefix}-ppn`,
            label: { key: 'tax_reconciliation.row.ppn', fallback: 'PPN' },
            value: bucket.ppn,
        },
        {
            key: `${prefix}-ppnbm`,
            label: { key: 'tax_reconciliation.row.ppnbm', fallback: 'PPnBM' },
            value: bucket.ppnbm,
        },
    ];
}

export default function TaxReconciliationReportPage() {
    const { t } = useTranslation();
    const pageTitle = t('page.tax_reconciliation.title');
    const pageDescription = t('page.tax_reconciliation.description');

    const initialPeriod = useMemo(() => currentTaxPeriod(), []);
    const years = useMemo(
        () => taxPeriodYears(initialPeriod.year),
        [initialPeriod.year],
    );
    const monthOptions = useMemo(() => taxPeriodMonthOptions(), []);

    const [year, setYear] = useState<number>(initialPeriod.year);
    const [month, setMonth] = useState<number>(initialPeriod.month);
    const [branch, setBranch] = useState<string>(ALL_BRANCHES);

    const branchId = branch === ALL_BRANCHES ? undefined : Number(branch);
    const branchPlaceholder = useTranslatableText({
        key: 'filter.select_branch',
        fallback: 'Select branch',
    });
    const allBranchesLabel = useTranslatableText({
        key: 'filter.all_branches',
        fallback: 'All branches',
    });

    const { data, isLoading, isError } = useQuery({
        queryKey: ['tax-reconciliation-report', year, month, branchId ?? null],
        queryFn: async () => {
            const response = await axios.get<TaxReconciliationResponse>(
                ENDPOINT,
                {
                    params: {
                        tax_period_year: year,
                        tax_period_month: month,
                        ...(branchId !== undefined
                            ? { branch_id: branchId }
                            : {}),
                    },
                },
            );
            return response.data.data;
        },
    });

    const summaryItems = data
        ? [
              {
                  key: 'output_ppn',
                  title: translateOr(
                      t,
                      'tax_reconciliation.card.output_ppn',
                      'Output VAT (PPN)',
                  ),
                  icon: Receipt,
                  value: data.vat_output.ppn,
              },
              {
                  key: 'input_ppn',
                  title: translateOr(
                      t,
                      'tax_reconciliation.card.input_ppn',
                      'Input VAT (PPN)',
                  ),
                  icon: FileText,
                  value: data.vat_input.ppn,
              },
              {
                  key: 'net_ppn',
                  title: translateOr(
                      t,
                      'tax_reconciliation.card.net_ppn',
                      'Net VAT payable',
                  ),
                  icon: Scale,
                  value: data.vat_summary.net_ppn_payable_idr,
              },
              {
                  key: 'withholding_count',
                  title: translateOr(
                      t,
                      'tax_reconciliation.card.withholding_slips',
                      'Withholding slips',
                  ),
                  icon: Banknote,
                  value: data.withholding_summary.reduce(
                      (total, row) => total + row.slip_count,
                      0,
                  ),
              },
          ]
        : [];

    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: pageTitle, href: '/reports/tax-reconciliation' },
                ]}
            >
                <div className="flex w-full flex-col gap-4 p-4">
                    <PageHeader
                        title={pageTitle}
                        description={pageDescription}
                    />

                    <Card>
                        <CardContent className="grid grid-cols-1 gap-3 pt-4 sm:grid-cols-3">
                            <div className="flex flex-col gap-1.5">
                                <span className="text-sm font-medium">
                                    <TranslatedText
                                        k="column.tax_period_year"
                                        fallback="Tax year"
                                    />
                                </span>
                                <Select
                                    value={String(year)}
                                    onValueChange={(value) =>
                                        setYear(Number(value))
                                    }
                                >
                                    <SelectTrigger className="w-full">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {years.map((option) => (
                                            <SelectItem
                                                key={option}
                                                value={String(option)}
                                            >
                                                {option}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="flex flex-col gap-1.5">
                                <span className="text-sm font-medium">
                                    <TranslatedText
                                        k="column.tax_period_month"
                                        fallback="Tax month"
                                    />
                                </span>
                                <Select
                                    value={String(month)}
                                    onValueChange={(value) =>
                                        setMonth(Number(value))
                                    }
                                >
                                    <SelectTrigger className="w-full">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {monthOptions.map((option) => (
                                            <SelectItem
                                                key={option.value}
                                                value={option.value}
                                            >
                                                <LabelText
                                                    label={option.label}
                                                />
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="flex flex-col gap-1.5">
                                <span className="text-sm font-medium">
                                    <TranslatedText
                                        k="column.branch"
                                        fallback="Branch"
                                    />
                                </span>
                                <AsyncSelect
                                    url="/api/branches"
                                    value={branch}
                                    onValueChange={setBranch}
                                    placeholder={branchPlaceholder}
                                    leadingOption={{
                                        value: ALL_BRANCHES,
                                        label: allBranchesLabel,
                                    }}
                                />
                            </div>
                        </CardContent>
                    </Card>

                    {isLoading ? (
                        <p className="text-sm text-muted-foreground">
                            <TranslatedText
                                k="common.loading"
                                fallback="Loading..."
                            />
                        </p>
                    ) : null}

                    {isError ? (
                        <p className="text-sm text-destructive">
                            <TranslatedText
                                k="tax_reconciliation.load_failed"
                                fallback="Failed to load the report."
                            />
                        </p>
                    ) : null}

                    {data ? (
                        <>
                            <TaxSummaryCards
                                items={summaryItems}
                                formatValue={(value) =>
                                    typeof value === 'number'
                                        ? formatNumber(value)
                                        : formatCurrency(value)
                                }
                            />

                            <div className="grid grid-cols-1 gap-3 lg:grid-cols-2">
                                <TaxReconciliationAmountCard
                                    title={{
                                        key: 'tax_reconciliation.section.vat_output',
                                        fallback: 'Output VAT',
                                    }}
                                    rows={bucketRows('output', data.vat_output)}
                                    footer={
                                        <TaxReconciliationStatusCounts
                                            counts={
                                                data.vat_output.count_by_status
                                            }
                                        />
                                    }
                                />
                                <TaxReconciliationAmountCard
                                    title={{
                                        key: 'tax_reconciliation.section.vat_input',
                                        fallback: 'Input VAT',
                                    }}
                                    rows={bucketRows('input', data.vat_input)}
                                    footer={
                                        <TaxReconciliationStatusCounts
                                            counts={
                                                data.vat_input.count_by_status
                                            }
                                        />
                                    }
                                />
                            </div>

                            <Card className="gap-2">
                                <CardHeader className="pt-4 pb-2">
                                    <CardTitle className="text-sm font-medium">
                                        <TranslatedText
                                            k="tax_reconciliation.section.vat_summary"
                                            fallback="VAT summary"
                                        />
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="flex flex-wrap items-center gap-3">
                                    <span className="text-sm text-muted-foreground">
                                        <TranslatedText
                                            k="tax_reconciliation.row.net_ppn"
                                            fallback="Net VAT payable"
                                        />
                                    </span>
                                    <span className="font-semibold tabular-nums">
                                        {formatCurrency(
                                            data.vat_summary
                                                .net_ppn_payable_idr,
                                        )}
                                    </span>
                                    <TaxReconciliationPositionBadge
                                        position={data.vat_summary.position}
                                    />
                                </CardContent>
                            </Card>

                            <Card className="gap-2 overflow-hidden">
                                <CardHeader className="pt-4 pb-2">
                                    <CardTitle className="text-sm font-medium">
                                        <TranslatedText
                                            k="tax_reconciliation.section.withholding"
                                            fallback="Withholding tax slips"
                                        />
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="p-0">
                                    <TaxReconciliationWithholdingTable
                                        rows={data.withholding_summary}
                                    />
                                </CardContent>
                            </Card>

                            <TaxReconciliationAmountCard
                                title={{
                                    key: 'tax_reconciliation.section.gl',
                                    fallback: 'GL reconciliation variance',
                                }}
                                rows={[
                                    {
                                        key: 'gl-output',
                                        label: {
                                            key: 'tax_reconciliation.row.variance_output',
                                            fallback: 'Output VAT variance',
                                        },
                                        value: data.gl_reconciliation
                                            .variance_ppn_output_idr,
                                    },
                                    {
                                        key: 'gl-input',
                                        label: {
                                            key: 'tax_reconciliation.row.variance_input',
                                            fallback: 'Input VAT variance',
                                        },
                                        value: data.gl_reconciliation
                                            .variance_ppn_input_idr,
                                    },
                                ]}
                            />
                        </>
                    ) : null}
                </div>
            </AppLayout>
        </>
    );
}

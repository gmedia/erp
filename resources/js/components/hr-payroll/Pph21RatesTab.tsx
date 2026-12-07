'use client';

import { createSelectFilterField } from '@/components/common/filters';
import {
    progressiveBracketColumns,
    ptkpColumns,
    terBracketColumns,
} from '@/components/hr-payroll/PayrollRateColumns';
import { PayrollRateTable } from '@/components/hr-payroll/PayrollRateTable';
import { TaxSimulator } from '@/components/hr-payroll/TaxSimulator';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import {
    type Pph21ProgressiveBracket,
    type Pph21PtkpConfig,
    type Pph21TerBracket,
} from '@/types/hr-payroll';
import { useMemo } from 'react';

const TER_CATEGORIES = ['A', 'B', 'C'];

/** Tarif PPh 21 (TER A/B/C, Pasal 17, PTKP) dan kalkulator simulasi pajak. */
export function Pph21RatesTab() {
    const { t } = useTranslation();
    const prefix = 'page.hr_payroll_settings';

    const terColumns = useMemo(() => terBracketColumns(), []);
    const progressiveColumns = useMemo(() => progressiveBracketColumns(), []);
    const ptkpTableColumns = useMemo(() => ptkpColumns(), []);

    return (
        <Tabs defaultValue="ter">
            <TabsList>
                <TabsTrigger value="ter">{t(`${prefix}.sub_ter`)}</TabsTrigger>
                <TabsTrigger value="progressive">
                    {t(`${prefix}.sub_progressive`)}
                </TabsTrigger>
                <TabsTrigger value="ptkp">
                    {t(`${prefix}.sub_ptkp`)}
                </TabsTrigger>
                <TabsTrigger value="simulation">
                    {t(`${prefix}.sub_simulation`)}
                </TabsTrigger>
            </TabsList>
            <TabsContent value="ter">
                <PayrollRateTable<Pph21TerBracket>
                    endpoint="/api/pph21-ter-brackets"
                    queryKey={['pph21-ter-brackets']}
                    entityName={t(`${prefix}.sub_ter`)}
                    columns={terColumns}
                    initialFilters={{ category: 'A' }}
                    filterFields={[
                        createSelectFilterField(
                            'category',
                            {
                                key: 'column.ter_category',
                                fallback: 'TER Category',
                            },
                            TER_CATEGORIES.map((value) => ({
                                value,
                                label: {
                                    key: `${prefix}.ter_category_${value}`,
                                    fallback: value,
                                },
                            })),
                            {
                                key: `${prefix}.all_categories`,
                                fallback: 'All categories',
                            },
                        ),
                    ]}
                />
            </TabsContent>
            <TabsContent value="progressive">
                <PayrollRateTable<Pph21ProgressiveBracket>
                    endpoint="/api/pph21-progressive-brackets"
                    queryKey={['pph21-progressive-brackets']}
                    entityName={t(`${prefix}.sub_progressive`)}
                    columns={progressiveColumns}
                />
            </TabsContent>
            <TabsContent value="ptkp">
                <PayrollRateTable<Pph21PtkpConfig>
                    endpoint="/api/pph21-ptkp-configs"
                    queryKey={['pph21-ptkp-configs']}
                    entityName={t(`${prefix}.sub_ptkp`)}
                    columns={ptkpTableColumns}
                />
            </TabsContent>
            <TabsContent value="simulation">
                <TaxSimulator />
            </TabsContent>
        </Tabs>
    );
}

'use client';

import { bpjsRateColumns } from '@/components/hr-payroll/PayrollRateColumns';
import { PayrollRateTable } from '@/components/hr-payroll/PayrollRateTable';
import { useTranslation } from '@/contexts/i18n-context';
import { type BpjsRateConfig } from '@/types/hr-payroll';
import { useMemo } from 'react';

/** Tarif iuran BPJS (JKK/JKM/JKN/JHT/JP) beserta batas upah. */
export function BpjsRatesTab() {
    const { t } = useTranslation();
    const columns = useMemo(() => bpjsRateColumns(), []);

    return (
        <PayrollRateTable<BpjsRateConfig>
            endpoint="/api/bpjs-rate-configs"
            queryKey={['bpjs-rate-configs']}
            entityName={t('page.hr_payroll_settings.tab_bpjs')}
            columns={columns}
        />
    );
}

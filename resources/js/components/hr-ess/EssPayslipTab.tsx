'use client';

import { EssPayslipSheet } from '@/components/hr-ess/EssPayslipSheet';
import {
    essPayslipColumns,
    toEssPayslipRow,
    type EssPayslipRow,
} from '@/components/hr-ess/essColumns';
import { essLabel } from '@/components/hr-ess/essLabels';
import { HrLeaveTabPanel } from '@/components/hr-leaves/HrLeaveTabPanel';
import { useTranslation } from '@/contexts/i18n-context';
import { type EssPayslip } from '@/types/hr-ess';
import { useMemo, useState } from 'react';

const SEARCH_LABEL = essLabel('search_payslip', 'Search document number...');

/** Tab Slip Gaji Saya: slip dari run approved/posted/paid; detail dibuka di sheet. */
export function EssPayslipTab() {
    const { t } = useTranslation();
    const [selected, setSelected] = useState<string | null>(null);
    const columns = useMemo(
        () => (access: { onView?: (row: EssPayslipRow) => void }) =>
            essPayslipColumns({ onView: access.onView }),
        [],
    );

    return (
        <div className="grid gap-3" data-testid="ess-payslip-tab">
            <HrLeaveTabPanel<EssPayslip, EssPayslipRow, never>
                columns={columns}
                mapRow={toEssPayslipRow}
                apiEndpoint="/api/ess/payslips"
                queryKey={['ess-payslips']}
                entityName={t('page.hr_ess.tab_payslip')}
                searchPlaceholder={SEARCH_LABEL}
                onView={(row) => setSelected(row.ulid)}
            />
            <EssPayslipSheet
                ulid={selected}
                onClose={() => setSelected(null)}
            />
        </div>
    );
}

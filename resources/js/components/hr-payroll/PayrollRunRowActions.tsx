'use client';

import {
    type RowActionHandlers,
    StatusRowActions,
} from '@/components/common/StatusRowActions';
import {
    canDeletePayrollRun,
    canEditPayrollRun,
} from '@/components/hr-payroll/payrollRunStatus';
import { usePayrollRunActions } from '@/components/hr-payroll/usePayrollRunActions';
import { type PayrollRun } from '@/types/hr-payroll';

/** Menu baris payroll run: Lihat, Ubah/Hapus (hanya draf), dan aksi workflow berizin. */
export function PayrollRunRowActions(
    props: Readonly<RowActionHandlers<PayrollRun>>,
) {
    const { run, processing, processingLabel, configFor } =
        usePayrollRunActions();

    return (
        <StatusRowActions
            item={props.item}
            onView={props.onView}
            onEdit={canEditPayrollRun(props.item) ? props.onEdit : undefined}
            onDelete={
                canDeletePayrollRun(props.item) ? props.onDelete : undefined
            }
            actions={configFor(props.item)}
            run={run}
            processing={processing}
            processingLabel={processingLabel}
        />
    );
}

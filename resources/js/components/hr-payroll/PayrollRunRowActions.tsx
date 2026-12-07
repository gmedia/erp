'use client';

import {
    type RowActionHandlers,
    StatusRowActions,
} from '@/components/common/StatusRowActions';
import { usePayrollRunActions } from '@/components/hr-payroll/usePayrollRunActions';
import { type PayrollRun } from '@/types/hr-payroll';

/** Menu baris payroll run: Lihat, Ubah/Hapus (hanya draf), dan aksi workflow berizin. */
export function PayrollRunRowActions(
    props: Readonly<RowActionHandlers<PayrollRun>>,
) {
    const { run, processing, processingLabel, configFor } =
        usePayrollRunActions();
    const isDraft = props.item.status === 'draft';
    const isEditable = ['draft', 'calculated', 'rejected'].includes(
        props.item.status,
    );

    return (
        <StatusRowActions
            item={props.item}
            onView={props.onView}
            onEdit={isEditable ? props.onEdit : undefined}
            onDelete={
                isDraft || props.item.status === 'cancelled'
                    ? props.onDelete
                    : undefined
            }
            actions={configFor(props.item)}
            run={run}
            processing={processing}
            processingLabel={processingLabel}
        />
    );
}

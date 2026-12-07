'use client';

import { GenericActions } from '@/components/common/ActionsDropdown';
import { StatusActionDialog } from '@/components/common/StatusActionDialog';
import { type RowActionHandlers } from '@/components/common/StatusRowActions';
import { PayrollRunLedgerDialog } from '@/components/hr-payroll/PayrollRunLedgerDialog';
import {
    canDeletePayrollRun,
    canEditPayrollRun,
} from '@/components/hr-payroll/payrollRunStatus';
import { usePayrollRunStatusConfirm } from '@/components/hr-payroll/usePayrollRunStatusConfirm';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { type PayrollRun } from '@/types/hr-payroll';

/**
 * Menu baris payroll run: Lihat, Ubah/Hapus (hanya draf), dan aksi workflow berizin.
 * Aksi berinput (bayar, balik) membuka PayrollRunLedgerDialog agar payload valid.
 */
export function PayrollRunRowActions(
    props: Readonly<RowActionHandlers<PayrollRun>>,
) {
    const status = usePayrollRunStatusConfirm(props.item);

    return (
        <>
            <GenericActions
                item={props.item}
                onView={props.onView}
                onEdit={
                    canEditPayrollRun(props.item) ? props.onEdit : undefined
                }
                onDelete={
                    canDeletePayrollRun(props.item) ? props.onDelete : undefined
                }
                extraItems={status.actions.map(({ action, label }) => (
                    <DropdownMenuItem
                        key={action}
                        onSelect={() => status.select(action)}
                    >
                        {label}
                    </DropdownMenuItem>
                ))}
            />

            {status.inputAction !== null && status.inputConfig && (
                <PayrollRunLedgerDialog
                    kind={status.inputAction === 'pay' ? 'pay' : 'reverse'}
                    title={status.inputConfig.title}
                    description={status.inputConfig.description}
                    submitLabel={status.inputConfig.confirmLabel}
                    isProcessing={status.processing}
                    onSubmit={status.submitInput}
                    onClose={status.cancelPending}
                />
            )}

            <StatusActionDialog
                config={status.config}
                processing={status.processing}
                processingLabel={status.processingLabel}
                onConfirm={() => void status.confirm()}
                onCancel={status.cancelPending}
            />
        </>
    );
}

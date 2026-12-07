import type { StatusActionConfig } from '@/components/common/StatusActionDialog';
import type { OvertimeWorkflowAction } from './useOvertimeWorkflow';

export type OvertimeConfirmAction = Exclude<OvertimeWorkflowAction, 'reject'>;

/**
 * Teks konfirmasi aksi workflow lembur. Dipakai oleh StatusActionDialog di baris
 * tabel dan dialog detail agar konfirmasi tetap seragam.
 */
export function buildOvertimeStatusConfig(
    action: OvertimeConfirmAction,
    t: (key: string) => string,
): StatusActionConfig<OvertimeConfirmAction> {
    return {
        action,
        label: t(`page.hr_overtime.action.${action}`),
        title: t(`page.hr_overtime.confirm.${action}_title`),
        description: t(`page.hr_overtime.confirm.${action}_description`),
        confirmLabel: t(`page.hr_overtime.action.${action}`),
    };
}

'use client';

import { type StatusActionConfig } from '@/components/common/StatusActionDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityStatusAction } from '@/hooks/useEntityStatusAction';
import { usePermissions } from '@/hooks/usePermissions';
import { type PayrollRun } from '@/types/hr-payroll';

export type PayrollRunAction = 'calculate' | 'submit' | 'cancel';

const CALCULABLE = ['draft', 'calculated', 'rejected'];
const CANCELLABLE = ['draft', 'calculated', 'pending_approval', 'rejected'];

/** Aksi workflow payroll run: hitung, ajukan, batalkan (izin granular per aksi). */
export function usePayrollRunActions(
    onDone?: (action: PayrollRunAction) => void,
) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const prefix = 'page.hr_payroll_runs';

    const { run, processing } = useEntityStatusAction<
        PayrollRun,
        PayrollRunAction
    >({
        endpoint: '/api/payroll-runs',
        queryKey: 'payroll-runs',
        routeKey: 'ulid',
        successMessages: {
            calculate: t(`${prefix}.calculated_toast`),
            submit: t(`${prefix}.submitted_toast`),
            cancel: t(`${prefix}.cancelled_toast`),
        },
        failedMessage: t(`${prefix}.action_failed`),
    });

    const configFor = (
        item: PayrollRun,
    ): StatusActionConfig<PayrollRunAction>[] => {
        const number = item.document_number;
        const configs: StatusActionConfig<PayrollRunAction>[] = [];

        if (CALCULABLE.includes(item.status) && can('hr_payroll.calculate')) {
            configs.push({
                action: 'calculate',
                label: t(`${prefix}.calculate`),
                title: t(`${prefix}.calculate_title`),
                description: t(`${prefix}.calculate_description`, { number }),
                confirmLabel: t(`${prefix}.calculate_confirm`),
            });
        }

        if (item.status === 'calculated' && can('hr_payroll.submit')) {
            configs.push({
                action: 'submit',
                label: t(`${prefix}.submit`),
                title: t(`${prefix}.submit_title`),
                description: t(`${prefix}.submit_description`, { number }),
                confirmLabel: t(`${prefix}.submit_confirm`),
            });
        }

        if (CANCELLABLE.includes(item.status) && can('hr_payroll.edit')) {
            configs.push({
                action: 'cancel',
                label: t(`${prefix}.cancel_run`),
                title: t(`${prefix}.cancel_title`),
                description: t(`${prefix}.cancel_description`, { number }),
                confirmLabel: t(`${prefix}.cancel_confirm`),
            });
        }

        return configs;
    };

    const runAndNotify = async (
        item: PayrollRun,
        action: PayrollRunAction,
    ): Promise<boolean> => {
        const succeeded = await run(item, action);

        if (succeeded) {
            onDone?.(action);
        }

        return succeeded;
    };

    return {
        run: runAndNotify,
        processing,
        configFor,
        processingLabel: (action: PayrollRunAction) =>
            t(`${prefix}.processing_${action}`),
    };
}

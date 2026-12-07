'use client';

import { type StatusActionConfig } from '@/components/common/StatusActionDialog';
import {
    CALCULABLE_STATUSES,
    CANCELLABLE_STATUSES,
    PAYABLE_TO_BANK_STATUSES,
    POSTABLE_STATUSES,
    REVERSIBLE_STATUSES,
} from '@/components/hr-payroll/payrollRunStatus';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityStatusAction } from '@/hooks/useEntityStatusAction';
import { usePermissions } from '@/hooks/usePermissions';
import { type PayrollRun } from '@/types/hr-payroll';

export type PayrollRunAction =
    | 'calculate'
    | 'submit'
    | 'cancel'
    | 'post'
    | 'pay'
    | 'reverse';

/** Aksi yang meminta masukan (tanggal, akun, alasan) lewat dialog form, bukan konfirmasi ya/tidak. */
export const PAYROLL_INPUT_ACTIONS: readonly PayrollRunAction[] = [
    'pay',
    'reverse',
];

/** Aksi workflow payroll run: hitung, ajukan, batalkan, posting GL, bayar, balik (izin granular per aksi). */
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
            post: t(`${prefix}.posted_toast`),
            pay: t(`${prefix}.paid_toast`),
            reverse: t(`${prefix}.reversed_toast`),
        },
        failedMessage: t(`${prefix}.action_failed`),
    });

    const configFor = (
        item: PayrollRun,
    ): StatusActionConfig<PayrollRunAction>[] => {
        const number = item.document_number;
        const configs: StatusActionConfig<PayrollRunAction>[] = [];

        if (
            CALCULABLE_STATUSES.includes(item.status) &&
            can('hr_payroll.calculate')
        ) {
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

        if (POSTABLE_STATUSES.includes(item.status) && can('hr_payroll.post')) {
            configs.push({
                action: 'post',
                label: t(`${prefix}.post`),
                title: t(`${prefix}.post_title`),
                description: t(`${prefix}.post_description`, { number }),
                confirmLabel: t(`${prefix}.post_confirm`),
            });
        }

        if (
            PAYABLE_TO_BANK_STATUSES.includes(item.status) &&
            can('hr_payroll.pay')
        ) {
            configs.push({
                action: 'pay',
                label: t(`${prefix}.mark_paid`),
                title: t(`${prefix}.pay_title`),
                description: t(`${prefix}.pay_description`, { number }),
                confirmLabel: t(`${prefix}.pay_confirm`),
            });
        }

        if (
            REVERSIBLE_STATUSES.includes(item.status) &&
            can('hr_payroll.reverse')
        ) {
            configs.push({
                action: 'reverse',
                label: t(`${prefix}.reverse`),
                title: t(`${prefix}.reverse_title`),
                description: t(`${prefix}.reverse_description`, { number }),
                confirmLabel: t(`${prefix}.reverse_confirm`),
            });
        }

        if (
            CANCELLABLE_STATUSES.includes(item.status) &&
            can('hr_payroll.edit')
        ) {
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
        body?: object,
    ): Promise<boolean> => {
        const succeeded = await run(item, action, body);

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

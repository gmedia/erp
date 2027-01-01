'use client';

import { useEffect, useMemo, useRef, useState } from 'react';

import {
    extractBudgetWarnings,
    formatBudgetWarningToast,
    parseDecimalForDisplay,
    type BudgetCheckLineInput,
    type BudgetCommitmentCheckResult,
} from '@/components/budgets/budget-control-helpers';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { AlertTriangleIcon, InfoIcon } from 'lucide-react';
import { toast } from 'sonner';

interface BudgetCommitmentBannerProps {
    enabled: boolean;
    date: string;
    branchId?: string | number | null;
    departmentId?: string | number | null;
    excludePurchaseRequestId?: number | null;
    excludePurchaseOrderId?: number | null;
    lines: readonly BudgetCheckLineInput[];
}

export function notifyBudgetWarnings(
    response: unknown,
    fallbackTitle = 'Budget limit exceeded',
): void {
    const warnings = extractBudgetWarnings(response);
    const text = formatBudgetWarningToast(warnings, fallbackTitle);

    if (text !== null) {
        toast.warning(text);
    }
}

export function BudgetCommitmentBanner({
    enabled,
    date,
    branchId = null,
    departmentId = null,
    excludePurchaseRequestId = null,
    excludePurchaseOrderId = null,
    lines,
}: Readonly<BudgetCommitmentBannerProps>) {
    const { t } = useTranslation();
    const [result, setResult] = useState<BudgetCommitmentCheckResult | null>(
        null,
    );
    const sequenceRef = useRef(0);

    const payloadKey = useMemo(
        () =>
            JSON.stringify({
                enabled,
                date,
                branchId: branchId ? Number(branchId) : null,
                departmentId: departmentId ? Number(departmentId) : null,
                excludePurchaseRequestId,
                excludePurchaseOrderId,
                lines,
            }),
        [
            enabled,
            date,
            branchId,
            departmentId,
            excludePurchaseRequestId,
            excludePurchaseOrderId,
            lines,
        ],
    );

    useEffect(() => {
        const parsed = JSON.parse(payloadKey) as {
            enabled: boolean;
            date: string;
            branchId: number | null;
            departmentId: number | null;
            excludePurchaseRequestId: number | null;
            excludePurchaseOrderId: number | null;
            lines: BudgetCheckLineInput[];
        };
        const shouldCheck =
            parsed.enabled &&
            /^\d{4}-\d{2}-\d{2}$/.test(parsed.date) &&
            parsed.lines.length > 0;

        if (!shouldCheck) {
            setResult(null);
            return;
        }

        const currentSequence = ++sequenceRef.current;
        const timer = window.setTimeout(() => {
            void axios
                .post<{ data: BudgetCommitmentCheckResult }>(
                    '/api/budgets/check-commitment',
                    {
                        date: parsed.date,
                        branch_id: parsed.branchId,
                        department_id: parsed.departmentId,
                        exclude_purchase_request_id:
                            parsed.excludePurchaseRequestId,
                        exclude_purchase_order_id:
                            parsed.excludePurchaseOrderId,
                        lines: parsed.lines,
                    },
                )
                .then((response) => {
                    if (sequenceRef.current === currentSequence) {
                        setResult(response.data?.data ?? null);
                    }
                })
                .catch(() => {
                    // Fail silently in preview banner; server enforces budget rules on submit/approve.
                    if (sequenceRef.current === currentSequence) {
                        setResult(null);
                    }
                });
        }, 350);

        return () => {
            window.clearTimeout(timer);
        };
    }, [payloadKey]);

    if (!result || result.mode === 'off' || !result.summary) {
        return null;
    }

    const { mode, exceeded, summary, warnings } = result;
    const isBlockingExceeded = exceeded && mode === 'block';
    const formatAmount = (value: string) =>
        formatCurrencyByRegionalSettings(parseDecimalForDisplay(value), {
            locale: FORMAT_LOCALE,
            minimumFractionDigits: 0,
            maximumFractionDigits: 2,
        });

    return (
        <Alert
            className={
                isBlockingExceeded
                    ? 'border-destructive bg-destructive-soft text-foreground'
                    : exceeded
                      ? 'border-warning bg-warning-soft text-foreground'
                      : 'border-border bg-muted/40 text-foreground'
            }
            data-testid="budget-commitment-banner"
            role="status"
        >
            {exceeded ? (
                <AlertTriangleIcon
                    className={
                        isBlockingExceeded
                            ? 'size-4 text-destructive-foreground'
                            : 'size-4 text-warning'
                    }
                />
            ) : (
                <InfoIcon className="size-4 text-muted-foreground" />
            )}
            <AlertTitle className="flex flex-wrap items-center gap-2">
                <span>
                    {exceeded
                        ? t('budgets.warning.exceeded_title')
                        : t('budgets.warning.available_title')}
                </span>
                <Badge
                    variant={
                        isBlockingExceeded
                            ? 'destructive-soft'
                            : mode === 'block'
                              ? 'neutral'
                              : 'warning'
                    }
                >
                    {t(
                        mode === 'block'
                            ? 'budgets.warning.mode_block'
                            : 'budgets.warning.mode_warn',
                    )}
                </Badge>
            </AlertTitle>
            <AlertDescription className="space-y-1">
                {exceeded && warnings[0]?.message ? (
                    <p>{warnings[0].message}</p>
                ) : (
                    <p>
                        {t('budgets.warning.available_detail')
                            .replace(
                                ':remaining',
                                formatAmount(summary.remaining_amount),
                            )
                            .replace(
                                ':budget',
                                formatAmount(summary.budget_amount),
                            )}
                    </p>
                )}
                <div className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground">
                    <span>
                        {t('budgets.warning.budget_amount')}:{' '}
                        {formatAmount(summary.budget_amount)}
                    </span>
                    <span>
                        {t('budgets.warning.actual_spent')}:{' '}
                        {formatAmount(summary.actual_spent)}
                    </span>
                    <span>
                        {t('budgets.warning.open_commitments')}:{' '}
                        {formatAmount(summary.open_commitments)}
                    </span>
                    <span>
                        {t('budgets.warning.projected_total')}:{' '}
                        {formatAmount(summary.projected_total)}
                    </span>
                </div>
            </AlertDescription>
        </Alert>
    );
}

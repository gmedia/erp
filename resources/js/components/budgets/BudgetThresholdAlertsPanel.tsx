'use client';

import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import {
    type BudgetAlertPaginatedResponse,
    type BudgetThresholdAlert,
} from '@/types/budget';
import { handleApiError } from '@/utils/errorHandling';
import {
    formatCurrency,
    formatDateTime,
    formatPercent,
} from '@/utils/formatters';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { toast } from 'sonner';

function thresholdVariant(threshold: number): BadgeVariant {
    if (threshold >= 100) {
        return 'destructive-soft';
    }

    if (threshold >= 90) {
        return 'warning';
    }

    return 'info';
}

function alertStatusVariant(status: string): BadgeVariant {
    return status === 'acknowledged' ? 'success' : 'warning';
}

export function BudgetThresholdAlertsPanel() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const [threshold, setThreshold] = useState('all');
    const [status, setStatus] = useState('all');
    const [page, setPage] = useState(1);
    const [acknowledging, setAcknowledging] = useState<string | null>(null);

    const canAcknowledge = can('budget.acknowledge_alert');

    const query = useQuery({
        queryKey: ['budget-alerts', threshold, status, page],
        queryFn: async () => {
            const params: Record<string, string | number> = {
                page,
                per_page: 10,
            };

            if (threshold !== 'all') {
                params.threshold_percent = Number(threshold);
            }

            if (status !== 'all') {
                params.status = status;
            }

            const response = await axios.get<BudgetAlertPaginatedResponse>(
                '/api/budget-alerts',
                { params },
            );

            return response.data;
        },
    });

    const alerts = query.data?.data ?? [];
    const meta = query.data?.meta;

    const handleAcknowledge = async (alert: BudgetThresholdAlert) => {
        setAcknowledging(alert.ulid);

        try {
            await axios.post(`/api/budget-alerts/${alert.ulid}/acknowledge`);
            toast.success(t('budgets.alert.acknowledged'));
            await queryClient.invalidateQueries({
                queryKey: ['budget-alerts'],
            });
        } catch (error) {
            handleApiError(error, t('budgets.alert.action_failed'));
        } finally {
            setAcknowledging(null);
        }
    };

    return (
        <div className="space-y-3">
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div className="grid gap-1.5">
                    <Label htmlFor="budget-alert-threshold-filter">
                        {t('budgets.alert.filter_threshold')}
                    </Label>
                    <Select
                        value={threshold}
                        onValueChange={(value) => {
                            setThreshold(value);
                            setPage(1);
                        }}
                    >
                        <SelectTrigger id="budget-alert-threshold-filter">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">
                                {t('budgets.alert.all_thresholds')}
                            </SelectItem>
                            <SelectItem value="80">
                                {t('budgets.alert.threshold_80')}
                            </SelectItem>
                            <SelectItem value="90">
                                {t('budgets.alert.threshold_90')}
                            </SelectItem>
                            <SelectItem value="100">
                                {t('budgets.alert.threshold_100')}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </div>

                <div className="grid gap-1.5">
                    <Label htmlFor="budget-alert-status-filter">
                        {t('budgets.alert.filter_status')}
                    </Label>
                    <Select
                        value={status}
                        onValueChange={(value) => {
                            setStatus(value);
                            setPage(1);
                        }}
                    >
                        <SelectTrigger id="budget-alert-status-filter">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">
                                {t('budgets.alert.all_statuses')}
                            </SelectItem>
                            <SelectItem value="open">
                                {t('budgets.alert.status_open')}
                            </SelectItem>
                            <SelectItem value="acknowledged">
                                {t('budgets.alert.status_acknowledged')}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </div>
            </div>

            {query.isLoading ? (
                <p className="text-sm text-muted-foreground">
                    {t('budgets.alert.loading')}
                </p>
            ) : query.isError ? (
                <p className="text-sm text-destructive-foreground">
                    {t('budgets.alert.load_failed')}
                </p>
            ) : alerts.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t('budgets.alert.empty')}
                </p>
            ) : (
                <div className="min-w-0 overflow-x-auto rounded-md border">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>
                                    {t('budgets.alert.column_budget')}
                                </TableHead>
                                <TableHead>
                                    {t('budgets.alert.column_scope')}
                                </TableHead>
                                <TableHead>
                                    {t('budgets.alert.column_threshold')}
                                </TableHead>
                                <TableHead className="text-right tabular-nums">
                                    {t('budgets.alert.column_utilization')}
                                </TableHead>
                                <TableHead className="text-right tabular-nums">
                                    {t('budgets.alert.column_budget_amount')}
                                </TableHead>
                                <TableHead className="text-right tabular-nums">
                                    {t('budgets.alert.column_actual')}
                                </TableHead>
                                <TableHead className="text-right tabular-nums">
                                    {t('budgets.alert.column_committed')}
                                </TableHead>
                                <TableHead>
                                    {t('budgets.alert.column_status')}
                                </TableHead>
                                <TableHead>
                                    {t('budgets.alert.column_triggered_at')}
                                </TableHead>
                                <TableHead>
                                    {t('budgets.alert.column_acknowledged_by')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('common.actions')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {alerts.map((alert) => {
                                const line = alert.budget_line;
                                const scopeLabel = line
                                    ? [line.account_code, line.account_name]
                                          .filter(Boolean)
                                          .join(' - ') || `#${line.id}`
                                    : t('budgets.alert.scope_total');

                                return (
                                    <TableRow key={alert.ulid}>
                                        <TableCell className="font-medium">
                                            {alert.budget?.name ?? '-'}
                                        </TableCell>
                                        <TableCell>{scopeLabel}</TableCell>
                                        <TableCell>
                                            <Badge
                                                variant={thresholdVariant(
                                                    alert.threshold_percent,
                                                )}
                                            >
                                                {alert.threshold_percent}%
                                            </Badge>
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {formatPercent(
                                                Number(
                                                    alert.utilization_percent,
                                                ),
                                            )}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {formatCurrency(
                                                alert.budget_amount,
                                            )}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {formatCurrency(
                                                alert.actual_amount,
                                            )}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {formatCurrency(
                                                alert.committed_amount,
                                            )}
                                        </TableCell>
                                        <TableCell>
                                            <Badge
                                                variant={alertStatusVariant(
                                                    alert.status,
                                                )}
                                            >
                                                {t(
                                                    `budgets.alert.status_${alert.status}`,
                                                )}
                                            </Badge>
                                        </TableCell>
                                        <TableCell>
                                            {formatDateTime(alert.triggered_at)}
                                        </TableCell>
                                        <TableCell>
                                            {alert.acknowledged_by?.name ?? '-'}
                                        </TableCell>
                                        <TableCell>
                                            <div className="flex justify-end">
                                                {alert.status === 'open' &&
                                                canAcknowledge ? (
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        disabled={
                                                            acknowledging ===
                                                            alert.ulid
                                                        }
                                                        onClick={() =>
                                                            void handleAcknowledge(
                                                                alert,
                                                            )
                                                        }
                                                    >
                                                        {acknowledging ===
                                                        alert.ulid
                                                            ? t('common.saving')
                                                            : t(
                                                                  'budgets.alert.acknowledge',
                                                              )}
                                                    </Button>
                                                ) : null}
                                            </div>
                                        </TableCell>
                                    </TableRow>
                                );
                            })}
                        </TableBody>
                    </Table>
                </div>
            )}

            {meta && meta.last_page > 1 ? (
                <div className="flex items-center justify-end gap-2">
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={page <= 1}
                        onClick={() => setPage((current) => current - 1)}
                    >
                        {t('pagination.previous')}
                    </Button>
                    <span className="text-sm text-muted-foreground tabular-nums">
                        {meta.current_page} / {meta.last_page}
                    </span>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={page >= meta.last_page}
                        onClick={() => setPage((current) => current + 1)}
                    >
                        {t('pagination.next')}
                    </Button>
                </div>
            ) : null}
        </div>
    );
}

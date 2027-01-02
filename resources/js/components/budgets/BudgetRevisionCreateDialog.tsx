'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { type Budget, type BudgetLine } from '@/types/budget';
import { handleApiError } from '@/utils/errorHandling';
import { formatCurrency } from '@/utils/formatters';
import { useEffect, useMemo, useState } from 'react';
import { toast } from 'sonner';

interface BudgetRevisionCreateDialogProps {
    open: boolean;
    onClose: () => void;
    onCreated: () => void;
}

type LineWithId = BudgetLine & { id: number };

function deltaTextClass(value: number): string {
    if (value < 0) {
        return 'text-destructive-foreground';
    }

    if (value > 0) {
        return 'text-success';
    }

    return 'text-muted-foreground';
}

export function BudgetRevisionCreateDialog({
    open,
    onClose,
    onCreated,
}: Readonly<BudgetRevisionCreateDialogProps>) {
    const { t } = useTranslation();
    const [selectedBudget, setSelectedBudget] = useState<Budget | null>(null);
    const [loadingBudget, setLoadingBudget] = useState(false);
    const [reason, setReason] = useState('');
    const [amounts, setAmounts] = useState<Record<number, string>>({});
    const [submitting, setSubmitting] = useState(false);

    useEffect(() => {
        if (!open) {
            setSelectedBudget(null);
            setReason('');
            setAmounts({});
            setLoadingBudget(false);
        }
    }, [open]);

    const lines = useMemo<LineWithId[]>(
        () =>
            (selectedBudget?.lines ?? []).filter(
                (line): line is LineWithId => typeof line.id === 'number',
            ),
        [selectedBudget],
    );

    const currentTotal = useMemo(
        () =>
            lines.reduce(
                (sum, line) => sum + Number(line.allocated_amount || 0),
                0,
            ),
        [lines],
    );

    const newTotal = useMemo(
        () =>
            lines.reduce((sum, line) => {
                const value = amounts[line.id] ?? line.allocated_amount;

                return sum + (Number(value) || 0);
            }, 0),
        [amounts, lines],
    );

    const totalDelta = newTotal - currentTotal;

    const handleBudgetSelect = async (item: Budget) => {
        setSelectedBudget(null);
        setAmounts({});
        setLoadingBudget(true);

        try {
            const response = await axios.get<{ data: Budget }>(
                `/api/budgets/${item.ulid}`,
            );
            const budget = response.data.data;
            const initialAmounts: Record<number, string> = {};

            for (const line of budget.lines ?? []) {
                if (typeof line.id === 'number') {
                    initialAmounts[line.id] = String(line.allocated_amount);
                }
            }

            setSelectedBudget(budget);
            setAmounts(initialAmounts);
        } catch (error) {
            handleApiError(error, t('budgets.revision.load_failed'));
        } finally {
            setLoadingBudget(false);
        }
    };

    const handleSubmit = async () => {
        if (!selectedBudget || lines.length === 0 || reason.trim() === '') {
            toast.error(t('budgets.revision.action_failed'));

            return;
        }

        const payloadLines = lines.map((line) => {
            const raw = (
                amounts[line.id] ?? String(line.allocated_amount)
            ).trim();

            return {
                budget_line_id: line.id,
                new_amount: raw === '' ? '0' : raw,
            };
        });

        if (
            payloadLines.some(
                (line) =>
                    !Number.isFinite(Number(line.new_amount)) ||
                    Number(line.new_amount) < 0,
            )
        ) {
            toast.error(t('budgets.revision.action_failed'));

            return;
        }

        setSubmitting(true);

        try {
            await axios.post(`/api/budgets/${selectedBudget.ulid}/revisions`, {
                reason: reason.trim(),
                lines: payloadLines,
            });
            toast.success(t('budgets.revision.created'));
            onCreated();
            onClose();
        } catch (error) {
            handleApiError(error, t('budgets.revision.action_failed'));
        } finally {
            setSubmitting(false);
        }
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                if (!next && !submitting) {
                    onClose();
                }
            }}
        >
            <DialogContent
                mobileFullscreen
                className="max-h-dvh overflow-y-auto sm:max-w-3xl"
            >
                <DialogHeader>
                    <DialogTitle>
                        {t('budgets.revision.create_title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('budgets.revision.create_description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    <div className="grid gap-1.5">
                        <AsyncSelect<Budget>
                            url="/api/budgets"
                            label={t('budgets.revision.budget')}
                            placeholder={t('budgets.revision.select_budget')}
                            valueFn={(item) => item.ulid}
                            labelFn={(item) => item.name}
                            onItemSelect={(item) => {
                                void handleBudgetSelect(item);
                            }}
                        />
                    </div>

                    <div className="grid gap-1.5">
                        <Label htmlFor="budget-revision-reason">
                            {t('budgets.revision.reason')}
                        </Label>
                        <Textarea
                            id="budget-revision-reason"
                            value={reason}
                            onChange={(event) => setReason(event.target.value)}
                            placeholder={t(
                                'budgets.revision.reason_placeholder',
                            )}
                        />
                    </div>

                    {loadingBudget ? (
                        <p className="text-sm text-muted-foreground">
                            {t('common.loading')}
                        </p>
                    ) : selectedBudget ? (
                        <div className="space-y-3">
                            <div className="min-w-0 overflow-x-auto rounded-md border">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>
                                                {t(
                                                    'budgets.revision.line_account',
                                                )}
                                            </TableHead>
                                            <TableHead className="text-right tabular-nums">
                                                {t(
                                                    'budgets.revision.line_current',
                                                )}
                                            </TableHead>
                                            <TableHead className="text-right tabular-nums">
                                                {t('budgets.revision.line_new')}
                                            </TableHead>
                                            <TableHead className="text-right tabular-nums">
                                                {t(
                                                    'budgets.revision.line_delta',
                                                )}
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {lines.length === 0 ? (
                                            <TableRow>
                                                <TableCell
                                                    colSpan={4}
                                                    className="text-center text-muted-foreground"
                                                >
                                                    {t(
                                                        'budgets.revision.no_lines',
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        ) : (
                                            lines.map((line) => {
                                                const current = Number(
                                                    line.allocated_amount || 0,
                                                );
                                                const next = Number(
                                                    amounts[line.id] ??
                                                        line.allocated_amount,
                                                );
                                                const delta =
                                                    (Number.isFinite(next)
                                                        ? next
                                                        : 0) - current;

                                                return (
                                                    <TableRow key={line.id}>
                                                        <TableCell>
                                                            {line.account
                                                                ? `${line.account.code} - ${line.account.name}`
                                                                : `#${line.account_id}`}
                                                        </TableCell>
                                                        <TableCell className="text-right tabular-nums">
                                                            {formatCurrency(
                                                                current,
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="w-40">
                                                            <Input
                                                                type="number"
                                                                min={0}
                                                                step="0.01"
                                                                aria-label={`${t('budgets.revision.line_new')} ${line.account?.name ?? line.account_id}`}
                                                                value={
                                                                    amounts[
                                                                        line.id
                                                                    ] ??
                                                                    String(
                                                                        line.allocated_amount,
                                                                    )
                                                                }
                                                                onChange={(
                                                                    event,
                                                                ) =>
                                                                    setAmounts(
                                                                        (
                                                                            currentAmounts,
                                                                        ) => ({
                                                                            ...currentAmounts,
                                                                            [line.id]:
                                                                                event
                                                                                    .target
                                                                                    .value,
                                                                        }),
                                                                    )
                                                                }
                                                            />
                                                        </TableCell>
                                                        <TableCell
                                                            className={`text-right tabular-nums ${deltaTextClass(delta)}`}
                                                        >
                                                            {delta > 0
                                                                ? '+'
                                                                : ''}
                                                            {formatCurrency(
                                                                delta,
                                                            )}
                                                        </TableCell>
                                                    </TableRow>
                                                );
                                            })
                                        )}
                                    </TableBody>
                                </Table>
                            </div>

                            <div className="grid grid-cols-1 gap-2 text-sm sm:grid-cols-3">
                                <div>
                                    <p className="text-muted-foreground">
                                        {t('budgets.revision.previous_total')}
                                    </p>
                                    <p className="font-semibold tabular-nums">
                                        {formatCurrency(currentTotal)}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-muted-foreground">
                                        {t('budgets.revision.new_total')}
                                    </p>
                                    <p className="font-semibold tabular-nums">
                                        {formatCurrency(newTotal)}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-muted-foreground">
                                        {t('budgets.revision.total_delta')}
                                    </p>
                                    <p
                                        className={`font-semibold tabular-nums ${deltaTextClass(totalDelta)}`}
                                    >
                                        {totalDelta > 0 ? '+' : ''}
                                        {formatCurrency(totalDelta)}
                                    </p>
                                </div>
                            </div>
                        </div>
                    ) : (
                        <p className="text-sm text-muted-foreground">
                            {t('budgets.revision.no_budget_selected')}
                        </p>
                    )}
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={onClose}
                        disabled={submitting}
                    >
                        {t('common.cancel')}
                    </Button>
                    <Button
                        type="button"
                        onClick={() => void handleSubmit()}
                        disabled={
                            submitting ||
                            loadingBudget ||
                            selectedBudget === null ||
                            lines.length === 0 ||
                            reason.trim() === ''
                        }
                    >
                        {submitting
                            ? t('common.saving')
                            : t('budgets.revision.submit')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

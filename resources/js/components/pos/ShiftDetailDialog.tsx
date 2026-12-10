'use client';

import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';

import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { formatCurrency, formatDateTime } from '@/utils/formatters';

import type { ShiftDetailResponse, ShiftStatus } from './pos-types';

const ENDPOINT = '/api/pos/shifts';

const STATUS_META: Record<ShiftStatus, { key: string; variant: BadgeVariant }> =
    {
        open: { key: 'page.pos_shifts.status_open', variant: 'info' },
        closing_review: {
            key: 'page.pos_shifts.status_closing_review',
            variant: 'warning',
        },
        closed: { key: 'page.pos_shifts.status_closed', variant: 'success' },
    };

const MOVEMENT_LABEL_KEYS: Record<string, string> = {
    opening_float: 'page.pos_shifts.movement_opening_float',
    cash_in: 'page.pos_shifts.movement_cash_in',
    cash_drop: 'page.pos_shifts.movement_cash_drop',
    petty_expense: 'page.pos_shifts.movement_petty_expense',
    closing_transfer: 'page.pos_shifts.movement_closing_transfer',
};

export function ShiftStatusBadge({
    status,
}: Readonly<{ status: ShiftStatus }>) {
    const { t } = useTranslation();
    const meta = STATUS_META[status] ?? STATUS_META.open;

    return <Badge variant={meta.variant}>{t(meta.key)}</Badge>;
}

function AmountRow({
    label,
    value,
    emphasis = false,
}: Readonly<{ label: string; value: string; emphasis?: boolean }>) {
    return (
        <div className="flex items-baseline justify-between gap-3">
            <dt className="text-muted-foreground">{label}</dt>
            <dd
                className={
                    emphasis
                        ? 'font-semibold text-foreground tabular-nums'
                        : 'text-foreground tabular-nums'
                }
            >
                {formatCurrency(value)}
            </dd>
        </div>
    );
}

export function ShiftDetailDialog({
    ulid,
    canApprove,
    currentUserId,
    isApproving,
    onClose,
    onApprove,
}: Readonly<{
    ulid: string;
    canApprove: boolean;
    currentUserId: number | null;
    isApproving: boolean;
    onClose: () => void;
    onApprove: (ulid: string) => void;
}>) {
    const { t } = useTranslation();
    const [confirmOpen, setConfirmOpen] = useState(false);

    const detailQuery = useQuery<ShiftDetailResponse>({
        queryKey: ['pos-shift', ulid],
        queryFn: async () => {
            const { data } = await axios.get<ShiftDetailResponse>(
                `${ENDPOINT}/${ulid}`,
            );

            return data;
        },
    });

    const shift = detailQuery.data?.data ?? null;
    const isOwnShift =
        shift !== null &&
        currentUserId !== null &&
        (Number(shift.cashier_user_id) === Number(currentUserId) ||
            (shift.closed_by_user_id !== null &&
                Number(shift.closed_by_user_id) === Number(currentUserId)));
    const canApproveNow =
        canApprove &&
        shift !== null &&
        shift.status === 'closing_review' &&
        !isOwnShift;

    return (
        <>
            <Dialog
                open
                onOpenChange={(open) => {
                    if (!open) {
                        onClose();
                    }
                }}
            >
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>
                            {shift === null
                                ? t('page.pos_shifts.title')
                                : t('page.pos_shifts.detail_title', {
                                      number: shift.shift_number,
                                  })}
                        </DialogTitle>
                        <DialogDescription>
                            {t('page.pos_shifts.detail_description')}
                        </DialogDescription>
                    </DialogHeader>

                    {detailQuery.isLoading ? (
                        <div className="space-y-3">
                            <Skeleton className="h-6 w-48" />
                            <Skeleton className="h-24 w-full" />
                            <Skeleton className="h-24 w-full" />
                        </div>
                    ) : detailQuery.isError || shift === null ? (
                        <div className="space-y-3 rounded-lg border border-destructive/30 bg-destructive-soft p-4">
                            <p className="text-sm text-destructive-foreground">
                                {t('page.pos_shifts.load_failed')}
                            </p>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => void detailQuery.refetch()}
                            >
                                {t('page.pos_shifts.retry')}
                            </Button>
                        </div>
                    ) : (
                        <div className="space-y-4">
                            <div className="flex flex-wrap items-center gap-2">
                                <ShiftStatusBadge status={shift.status} />
                                <Badge variant="outline">
                                    {t(
                                        shift.report_type === 'z_report'
                                            ? 'page.pos_shifts.report_type_z'
                                            : 'page.pos_shifts.report_type_x',
                                    )}
                                </Badge>
                                <span className="text-sm text-muted-foreground">
                                    {shift.terminal_code ?? '-'} ·{' '}
                                    {shift.terminal_name ?? '-'}
                                </span>
                            </div>

                            <dl className="grid gap-2 rounded-lg border border-border bg-muted/40 p-4 sm:grid-cols-2">
                                <AmountRow
                                    label={t('page.pos_shifts.opening_cash')}
                                    value={shift.opening_cash_amount}
                                />
                                <AmountRow
                                    label={t('page.pos_shifts.cash_sales')}
                                    value={shift.cash_sales_amount}
                                />
                                <AmountRow
                                    label={t('page.pos_shifts.cash_refunds')}
                                    value={shift.cash_refunds_amount}
                                />
                                <AmountRow
                                    label={t('page.pos_shifts.cash_in')}
                                    value={shift.cash_in_amount}
                                />
                                <AmountRow
                                    label={t('page.pos_shifts.cash_drop')}
                                    value={shift.cash_drop_amount}
                                />
                                <AmountRow
                                    label={t('page.pos_shifts.petty_expense')}
                                    value={shift.petty_expense_amount}
                                />
                                <AmountRow
                                    label={t('page.pos_shifts.expected_cash')}
                                    value={shift.expected_cash_amount}
                                    emphasis
                                />
                                <AmountRow
                                    label={t('page.pos_shifts.counted_cash')}
                                    value={shift.counted_cash_amount ?? ''}
                                />
                                <AmountRow
                                    label={t('page.pos_shifts.variance')}
                                    value={shift.cash_variance_amount}
                                    emphasis
                                />
                            </dl>

                            <div className="space-y-2">
                                <h3 className="text-sm font-semibold text-foreground">
                                    {t('page.pos_shifts.movements')}
                                </h3>
                                {shift.movements.length === 0 ? (
                                    <p className="text-sm text-muted-foreground">
                                        {t('page.pos_shifts.no_movements')}
                                    </p>
                                ) : (
                                    <ul className="divide-y divide-border rounded-lg border border-border">
                                        {shift.movements.map((movement) => (
                                            <li
                                                key={movement.ulid}
                                                className="flex items-center justify-between gap-3 px-3 py-2 text-sm"
                                            >
                                                <div className="min-w-0">
                                                    <div className="font-medium text-foreground">
                                                        {t(
                                                            MOVEMENT_LABEL_KEYS[
                                                                movement
                                                                    .movement_type
                                                            ] ??
                                                                movement.movement_type,
                                                        )}
                                                    </div>
                                                    <div className="truncate text-xs text-muted-foreground">
                                                        {formatDateTime(
                                                            movement.created_at,
                                                        )}
                                                        {movement.reason
                                                            ? ` · ${movement.reason}`
                                                            : ''}
                                                    </div>
                                                </div>
                                                <div className="shrink-0 tabular-nums">
                                                    {formatCurrency(
                                                        movement.amount,
                                                    )}
                                                </div>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>

                            {shift.status === 'closing_review' &&
                                canApprove && (
                                    <div className="flex flex-col items-start gap-2 border-t border-border pt-4">
                                        {isOwnShift ? (
                                            <p className="text-sm text-muted-foreground">
                                                {t(
                                                    'page.pos_shifts.self_approval_forbidden',
                                                )}
                                            </p>
                                        ) : null}
                                        <Button
                                            type="button"
                                            disabled={
                                                !canApproveNow || isApproving
                                            }
                                            onClick={() => setConfirmOpen(true)}
                                        >
                                            {isApproving
                                                ? t('page.pos_shifts.approving')
                                                : t(
                                                      'page.pos_shifts.approve_variance',
                                                  )}
                                        </Button>
                                    </div>
                                )}
                        </div>
                    )}
                </DialogContent>
            </Dialog>

            <AlertDialog open={confirmOpen} onOpenChange={setConfirmOpen}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('page.pos_shifts.approve_title')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t('page.pos_shifts.approve_message')}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>
                            {t('item_dialog.cancel')}
                        </AlertDialogCancel>
                        <AlertDialogAction
                            disabled={isApproving}
                            onClick={(event) => {
                                event.preventDefault();
                                setConfirmOpen(false);
                                onApprove(ulid);
                            }}
                        >
                            {t('page.pos_shifts.approve_confirm')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </>
    );
}

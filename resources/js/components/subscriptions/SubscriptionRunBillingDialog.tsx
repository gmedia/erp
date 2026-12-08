'use client';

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
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
import { useTranslation } from '@/contexts/i18n-context';
import axiosInstance from '@/lib/axios';
import type {
    SubscriptionBillingExecution,
    SubscriptionBillingPreview,
} from '@/types/subscription';
import {
    formatDateByRegionalSettings,
    toDateInputValue,
} from '@/utils/date-format';
import { handleApiError } from '@/utils/errorHandling';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import {
    SUBSCRIPTION_BILLING_RECORD_QUERY_NAME,
    SUBSCRIPTION_BILLING_RUN_API,
    SUBSCRIPTION_BILLING_RUN_SUMMARY_KEY,
    SUBSCRIPTION_QUERY_NAME,
} from './subscription-helpers';

const todayIso = () => toDateInputValue(new Date());

function Stat({
    label,
    value,
    testId,
}: Readonly<{ label: string; value: string; testId: string }>) {
    return (
        <div className="rounded-md border p-2.5">
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd
                className="text-sm font-semibold tabular-nums"
                data-testid={testId}
            >
                {value}
            </dd>
        </div>
    );
}

/**
 * Dialog penagihan manual dua langkah: pratinjau (dry-run, tanpa efek samping) lalu eksekusi batch
 * setelah konfirmasi. Eksekusi dapat langsung (sinkron) atau diantrekan lewat job.
 */
export function SubscriptionRunBillingDialog({
    open,
    onOpenChange,
}: Readonly<{ open: boolean; onOpenChange: (open: boolean) => void }>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [asOfDate, setAsOfDate] = useState(todayIso);
    const [queue, setQueue] = useState(false);
    const [preview, setPreview] = useState<SubscriptionBillingPreview | null>(
        null,
    );
    const [previewing, setPreviewing] = useState(false);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [executing, setExecuting] = useState(false);

    useEffect(() => {
        if (open) {
            setAsOfDate(todayIso());
            setQueue(false);
            setPreview(null);
            setConfirmOpen(false);
        }
    }, [open]);

    const refresh = () => {
        void queryClient.invalidateQueries({
            queryKey: [SUBSCRIPTION_BILLING_RECORD_QUERY_NAME],
        });
        void queryClient.invalidateQueries({
            queryKey: SUBSCRIPTION_BILLING_RUN_SUMMARY_KEY,
        });
        void queryClient.invalidateQueries({
            queryKey: [SUBSCRIPTION_QUERY_NAME],
        });
    };

    const runPreview = async () => {
        setPreviewing(true);
        try {
            const response = await axiosInstance.post<{
                data: SubscriptionBillingPreview;
            }>(`${SUBSCRIPTION_BILLING_RUN_API}/preview`, {
                as_of_date: asOfDate,
            });
            setPreview(response.data.data);
        } catch (error: unknown) {
            handleApiError(
                error,
                t('page.subscriptions.runs.dialog.preview_failed'),
            );
        } finally {
            setPreviewing(false);
        }
    };

    const execute = async () => {
        setExecuting(true);
        try {
            const response = await axiosInstance.post<{
                data: SubscriptionBillingExecution;
            }>(`${SUBSCRIPTION_BILLING_RUN_API}/execute`, {
                as_of_date: asOfDate,
                async: queue,
            });
            const result = response.data.data;

            toast.success(
                result.queued
                    ? t('page.subscriptions.runs.result.queued')
                    : t('page.subscriptions.runs.result.done', {
                          created: String(result.created ?? 0),
                          existing: String(result.existing ?? 0),
                          failed: String(result.failed ?? 0),
                      }),
            );
            setConfirmOpen(false);
            refresh();
            onOpenChange(false);
        } catch (error: unknown) {
            handleApiError(error, t('page.subscriptions.runs.result.failed'));
            setConfirmOpen(false);
        } finally {
            setExecuting(false);
        }
    };

    const money = (value: string | null) =>
        value === null ? '-' : formatCurrencyByRegionalSettings(value);
    const canExecute = preview !== null && preview.count > 0;

    return (
        <>
            <Dialog
                open={open}
                onOpenChange={(next) => {
                    if (!executing) onOpenChange(next);
                }}
            >
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-[640px]">
                    <DialogHeader>
                        <DialogTitle>
                            {t('page.subscriptions.runs.dialog.title')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('page.subscriptions.runs.dialog.description')}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="space-y-3">
                        <div className="space-y-1.5">
                            <Label htmlFor="billing-run-date">
                                {t('page.subscriptions.runs.dialog.as_of_date')}
                            </Label>
                            <Input
                                id="billing-run-date"
                                type="date"
                                value={asOfDate}
                                onChange={(event) => {
                                    setAsOfDate(event.target.value);
                                    setPreview(null);
                                }}
                            />
                        </div>
                        <div className="flex items-center gap-2">
                            <Checkbox
                                id="billing-run-queue"
                                checked={queue}
                                onCheckedChange={(checked) =>
                                    setQueue(checked === true)
                                }
                            />
                            <Label htmlFor="billing-run-queue">
                                {t('page.subscriptions.runs.dialog.queue')}
                            </Label>
                        </div>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={previewing || asOfDate === ''}
                            onClick={() => void runPreview()}
                        >
                            {previewing
                                ? t('page.subscriptions.runs.dialog.previewing')
                                : t('page.subscriptions.runs.dialog.preview')}
                        </Button>

                        {preview ? (
                            <div
                                className="space-y-3"
                                data-testid="billing-run-preview"
                            >
                                <dl className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                                    <Stat
                                        label={t(
                                            'page.subscriptions.runs.dialog.count',
                                        )}
                                        value={String(preview.count)}
                                        testId="preview-count"
                                    />
                                    <Stat
                                        label={t(
                                            'page.subscriptions.runs.dialog.estimated_net',
                                        )}
                                        value={money(preview.estimated_net)}
                                        testId="preview-net"
                                    />
                                    <Stat
                                        label={t(
                                            'page.subscriptions.runs.dialog.estimated_tax',
                                        )}
                                        value={money(preview.estimated_tax)}
                                        testId="preview-tax"
                                    />
                                    <Stat
                                        label={t(
                                            'page.subscriptions.runs.dialog.estimated_total',
                                        )}
                                        value={money(preview.estimated_total)}
                                        testId="preview-total"
                                    />
                                </dl>
                                {preview.items.length === 0 ? (
                                    <p className="text-sm text-muted-foreground">
                                        {t(
                                            'page.subscriptions.runs.dialog.empty',
                                        )}
                                    </p>
                                ) : (
                                    <ul className="max-h-64 divide-y overflow-y-auto rounded-md border">
                                        {preview.items.map((item) => (
                                            <li
                                                key={item.ulid}
                                                className="flex items-start justify-between gap-3 p-2.5 text-sm"
                                                data-testid="preview-item"
                                            >
                                                <div className="min-w-0">
                                                    <p className="font-medium">
                                                        {
                                                            item.subscription_number
                                                        }
                                                    </p>
                                                    <p className="truncate text-xs text-muted-foreground">
                                                        {item.customer_name}
                                                    </p>
                                                    {item.period_start &&
                                                    item.period_end ? (
                                                        <p className="text-xs text-muted-foreground">
                                                            {formatDateByRegionalSettings(
                                                                item.period_start,
                                                            )}{' '}
                                                            –{' '}
                                                            {formatDateByRegionalSettings(
                                                                item.period_end,
                                                            )}
                                                        </p>
                                                    ) : null}
                                                    {item.error ? (
                                                        <p className="text-xs text-destructive-foreground">
                                                            {t(
                                                                'page.subscriptions.runs.dialog.item_error',
                                                            )}
                                                            : {item.error}
                                                        </p>
                                                    ) : null}
                                                </div>
                                                <span className="shrink-0 font-medium tabular-nums">
                                                    {money(item.total)}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>
                        ) : null}
                    </div>

                    <DialogFooter className="gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            disabled={executing}
                            onClick={() => onOpenChange(false)}
                        >
                            {t('page.subscriptions.runs.dialog.close')}
                        </Button>
                        <Button
                            type="button"
                            disabled={!canExecute || executing}
                            onClick={() => setConfirmOpen(true)}
                        >
                            {t('page.subscriptions.runs.dialog.execute')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <AlertDialog
                open={confirmOpen}
                onOpenChange={(next) => {
                    if (!executing) setConfirmOpen(next);
                }}
            >
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('page.subscriptions.runs.confirm.title')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t('page.subscriptions.runs.confirm.description')}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel disabled={executing}>
                            {t('common.cancel')}
                        </AlertDialogCancel>
                        <AlertDialogAction
                            disabled={executing}
                            onClick={(event) => {
                                event.preventDefault();
                                void execute();
                            }}
                        >
                            {executing
                                ? t('page.subscriptions.runs.dialog.executing')
                                : t('page.subscriptions.runs.confirm.confirm')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </>
    );
}

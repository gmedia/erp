'use client';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Separator } from '@/components/ui/separator';
import { useTranslation } from '@/contexts/i18n-context';

import type { RfAlternateBinLot, RfOutboxEntry } from './rf-scanner-types';

type RfConflictDialogProps = {
    entry: RfOutboxEntry | null;
    onOpenChange: (open: boolean) => void;
    onUseAlternate: (
        entry: RfOutboxEntry,
        alternate: RfAlternateBinLot,
    ) => void;
    onPartialPick: (entry: RfOutboxEntry) => void;
    onRemove: (entry: RfOutboxEntry) => void;
};

function ConflictMetric({
    label,
    value,
    testId,
}: Readonly<{ label: string; value: string; testId: string }>) {
    return (
        <div className="rounded-lg bg-secondary/60 p-3">
            <div className="text-xs text-muted-foreground">{label}</div>
            <div
                className="mt-1 text-right text-lg font-semibold tabular-nums"
                data-testid={testId}
            >
                {value}
            </div>
        </div>
    );
}

export function RfConflictDialog({
    entry,
    onOpenChange,
    onUseAlternate,
    onPartialPick,
    onRemove,
}: Readonly<RfConflictDialogProps>) {
    const { t } = useTranslation();
    const details = entry?.conflict ?? null;
    const open = entry !== null && details !== null;
    const canPartialPick =
        entry !== null &&
        details !== null &&
        entry.payload.operation_type === 'pick' &&
        Number(details.available_qty) > 0;
    const alternates = details?.alternate_bins_lots ?? [];

    return (
        <Dialog
            open={open}
            onOpenChange={(nextOpen) => {
                if (!nextOpen) {
                    onOpenChange(false);
                }
            }}
        >
            <DialogContent
                className="max-h-[90vh] overflow-y-auto sm:max-w-2xl"
                data-testid="rf-conflict-dialog"
            >
                <DialogHeader>
                    <DialogTitle>
                        {t('page.wms_rf_scanner.conflict_title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('page.wms_rf_scanner.conflict_description')}
                    </DialogDescription>
                </DialogHeader>

                {entry !== null && details !== null && (
                    <div className="space-y-4">
                        <div className="grid gap-3 sm:grid-cols-3">
                            <ConflictMetric
                                label={t(
                                    'page.wms_rf_scanner.conflict_requested_qty',
                                )}
                                value={details.requested_qty}
                                testId="rf-conflict-requested"
                            />
                            <ConflictMetric
                                label={t(
                                    'page.wms_rf_scanner.conflict_available_qty',
                                )}
                                value={details.available_qty}
                                testId="rf-conflict-available"
                            />
                            <ConflictMetric
                                label={t(
                                    'page.wms_rf_scanner.conflict_shortfall_qty',
                                )}
                                value={details.shortfall_qty}
                                testId="rf-conflict-shortfall"
                            />
                        </div>

                        {entry.lastError ? (
                            <p className="text-sm text-muted-foreground">
                                {entry.lastError}
                            </p>
                        ) : null}

                        <Separator />

                        <div className="space-y-3">
                            <div className="flex items-center justify-between gap-2">
                                <h3 className="text-sm font-semibold">
                                    {t(
                                        'page.wms_rf_scanner.conflict_alternates_title',
                                    )}
                                </h3>
                                <Badge variant="neutral">
                                    {t(
                                        'page.wms_rf_scanner.conflict_fefo_order',
                                    )}
                                </Badge>
                            </div>

                            {alternates.length === 0 ? (
                                <p className="rounded-lg bg-secondary/50 p-3 text-sm text-muted-foreground">
                                    {t(
                                        'page.wms_rf_scanner.conflict_alternates_empty',
                                    )}
                                </p>
                            ) : (
                                <ul
                                    className="space-y-2"
                                    data-testid="rf-conflict-alternates"
                                >
                                    {alternates.map((alternate, index) => (
                                        <li
                                            key={`${alternate.warehouse_bin_id}-${alternate.product_lot_id ?? 'no-lot'}`}
                                            className="flex flex-col gap-3 rounded-lg bg-secondary/50 p-3 sm:flex-row sm:items-center sm:justify-between"
                                            data-testid="rf-conflict-alternate"
                                        >
                                            <div className="min-w-0 space-y-1 text-sm">
                                                <div className="flex items-center gap-2">
                                                    <Badge variant="outline">
                                                        {t(
                                                            'page.wms_rf_scanner.conflict_alternate_rank',
                                                            {
                                                                rank: String(
                                                                    index + 1,
                                                                ),
                                                            },
                                                        )}
                                                    </Badge>
                                                    <span className="font-medium">
                                                        {alternate.bin_code}
                                                    </span>
                                                </div>
                                                <div className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground">
                                                    <span>
                                                        {t(
                                                            'page.wms_rf_scanner.conflict_alternate_lot',
                                                        )}
                                                        :{' '}
                                                        <span className="font-mono text-foreground">
                                                            {alternate.lot_number ??
                                                                '—'}
                                                        </span>
                                                    </span>
                                                    <span>
                                                        {t(
                                                            'page.wms_rf_scanner.conflict_alternate_expiry',
                                                        )}
                                                        :{' '}
                                                        <span className="text-foreground tabular-nums">
                                                            {alternate.expiry_date ??
                                                                '—'}
                                                        </span>
                                                    </span>
                                                </div>
                                            </div>
                                            <div className="flex items-center gap-3 sm:shrink-0">
                                                <div className="text-right text-sm">
                                                    <div className="text-xs text-muted-foreground">
                                                        {t(
                                                            'page.wms_rf_scanner.conflict_alternate_available',
                                                        )}
                                                    </div>
                                                    <div className="font-semibold tabular-nums">
                                                        {
                                                            alternate.unreserved_available_qty
                                                        }
                                                    </div>
                                                </div>
                                                <Button
                                                    type="button"
                                                    variant="secondary"
                                                    size="sm"
                                                    onClick={() =>
                                                        onUseAlternate(
                                                            entry,
                                                            alternate,
                                                        )
                                                    }
                                                    data-testid="rf-use-alternate"
                                                >
                                                    {t(
                                                        'page.wms_rf_scanner.conflict_use_alternate',
                                                    )}
                                                </Button>
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    </div>
                )}

                {entry !== null && details !== null && (
                    <DialogFooter className="gap-2 sm:justify-between">
                        <Button
                            type="button"
                            variant="destructive-soft"
                            onClick={() => onRemove(entry)}
                            data-testid="rf-remove-conflict"
                        >
                            {t('page.wms_rf_scanner.conflict_remove')}
                        </Button>
                        <div className="flex flex-col items-stretch gap-2 sm:flex-row sm:items-center">
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={() => onOpenChange(false)}
                            >
                                {t('common.close')}
                            </Button>
                            <Button
                                type="button"
                                onClick={() => onPartialPick(entry)}
                                disabled={!canPartialPick}
                                data-testid="rf-partial-pick"
                            >
                                {t(
                                    'page.wms_rf_scanner.conflict_partial_pick',
                                    { qty: details.available_qty },
                                )}
                            </Button>
                        </div>
                    </DialogFooter>
                )}

                {entry !== null && details !== null && !canPartialPick ? (
                    <p className="text-xs text-muted-foreground">
                        {t('page.wms_rf_scanner.conflict_partial_pick_hint')}
                    </p>
                ) : null}
            </DialogContent>
        </Dialog>
    );
}

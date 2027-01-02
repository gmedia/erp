'use client';

import { AlertTriangle, Info } from 'lucide-react';
import { useMemo, useState } from 'react';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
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
import { Label } from '@/components/ui/label';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { formatCurrency, formatDateTime } from '@/utils/formatters';

import type { AccountOption } from './pos-types';

export type PosStockVarianceTracking = 'none' | 'lot' | 'serial';

export type PosStockVarianceStatus =
    | 'pending_review'
    | 'resolved_via_receipt'
    | 'resolved_via_transfer'
    | 'resolved_via_inbound_adjustment'
    | 'resolved_via_stocktake';

export type PosStockVarianceOrder = {
    id: number;
    ulid: string;
    order_number: string;
    status: string;
    stock_reconciliation_status: string;
    effective_posting_date: string | null;
    tax_status: string | null;
    tax_treatment: string | null;
    transacted_at: string | null;
    pending_payment_proofs_count: number;
};

export type PosStockVarianceOrderItem = {
    id: number;
    quantity: string;
    allocated_quantity: string;
    shortage_quantity: string;
    scanned_serial_numbers: string[];
    lot_reconciliation_status: string;
};

export type PosStockVariance = {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number;
    warehouse_id: number;
    pos_order_id: number;
    pos_order_item_id: number;
    product_id: number;
    tracking_mode: PosStockVarianceTracking;
    shortage_quantity: string;
    provisional_unit_cost: string;
    provisional_cogs_amount: string;
    status: PosStockVarianceStatus;
    resolution_journal_entry_id: number | null;
    resolved_by: number | null;
    resolved_at: string | null;
    notes: string | null;
    created_at: string | null;
    updated_at: string | null;
    pos_order: PosStockVarianceOrder | null;
    pos_order_item: PosStockVarianceOrderItem | null;
    product: { id: number; code: string | null; name: string } | null;
    warehouse: { id: number; name: string } | null;
    branch: { id: number; name: string } | null;
    resolver: { id: number; name: string } | null;
    resolution_journal_entry: {
        id: number;
        ulid: string;
        entry_number: string;
    } | null;
};

export type ReconcileStockVariancePayload = {
    resolution_mode: Exclude<PosStockVarianceStatus, 'pending_review'>;
    notes?: string;
    counter_account_id?: number;
    allow_expired_lot?: boolean;
    serial_numbers?: string[];
};

export const POS_STOCK_VARIANCE_STATUS_META: Record<
    PosStockVarianceStatus,
    { key: string; fallback: string; variant: BadgeVariant }
> = {
    pending_review: {
        key: 'page.pos_variances.status_pending_review',
        fallback: 'Pending Review',
        variant: 'warning',
    },
    resolved_via_receipt: {
        key: 'page.pos_variances.status_resolved_via_receipt',
        fallback: 'Resolved: Receipt',
        variant: 'success',
    },
    resolved_via_transfer: {
        key: 'page.pos_variances.status_resolved_via_transfer',
        fallback: 'Resolved: Transfer',
        variant: 'success',
    },
    resolved_via_inbound_adjustment: {
        key: 'page.pos_variances.status_resolved_via_inbound_adjustment',
        fallback: 'Resolved: Inbound Adjustment',
        variant: 'success',
    },
    resolved_via_stocktake: {
        key: 'page.pos_variances.status_resolved_via_stocktake',
        fallback: 'Resolved: Stocktake Absorbed',
        variant: 'info',
    },
};

export function PosStockVarianceStatusBadge({
    status,
}: Readonly<{ status: PosStockVarianceStatus }>) {
    const { t } = useTranslation();
    const meta = POS_STOCK_VARIANCE_STATUS_META[status] ?? {
        key: 'page.pos_variances.status_pending_review',
        fallback: 'Pending Review',
        variant: 'warning' as BadgeVariant,
    };

    return <Badge variant={meta.variant}>{t(meta.key)}</Badge>;
}

export const POS_TAX_STATUS_META: Record<
    string,
    { key: string; fallback: string; variant: BadgeVariant }
> = {
    ready: {
        key: 'page.pos_variances.tax_status_ready',
        fallback: 'Tax ready',
        variant: 'info',
    },
    pending_closed_period_review: {
        key: 'page.pos_variances.tax_status_pending_closed_period_review',
        fallback: 'Pending period review',
        variant: 'warning',
    },
    exported: {
        key: 'page.pos_variances.tax_status_exported',
        fallback: 'Tax exported',
        variant: 'success',
    },
    amendment_draft: {
        key: 'page.pos_variances.tax_status_amendment_draft',
        fallback: 'Tax amendment draft',
        variant: 'warning',
    },
};

const TAX_TREATMENT_LABEL_KEYS: Record<string, string> = {
    digunggung: 'page.pos_variances.tax_treatment_digunggung',
    standard_tax_invoice:
        'page.pos_variances.tax_treatment_standard_tax_invoice',
};

export function PosTaxStatusBadge({
    status,
}: Readonly<{ status: string | null }>) {
    const { t } = useTranslation();

    if (status === null || status === '') {
        return <span className="text-muted-foreground">-</span>;
    }

    const meta = POS_TAX_STATUS_META[status] ?? {
        key: 'page.pos_variances.tax_status_ready',
        fallback: 'Tax ready',
        variant: 'neutral' as BadgeVariant,
    };

    return <Badge variant={meta.variant}>{t(meta.key)}</Badge>;
}

export function PosPendingProofsBadge({ count }: Readonly<{ count: number }>) {
    const { t } = useTranslation();

    if (!Number.isFinite(count) || count <= 0) {
        return <span className="text-muted-foreground">-</span>;
    }

    return (
        <Badge variant="warning">
            {t('page.pos_variances.pending_payment_proofs_badge', {
                count: String(count),
            })}
        </Badge>
    );
}

const TRACKING_LABEL_KEYS: Record<PosStockVarianceTracking, string> = {
    none: 'page.pos_variances.tracking_none',
    lot: 'page.pos_variances.tracking_lot',
    serial: 'page.pos_variances.tracking_serial',
};

const REPLENISHMENT_MODES: ReconcileStockVariancePayload['resolution_mode'][] =
    [
        'resolved_via_receipt',
        'resolved_via_transfer',
        'resolved_via_inbound_adjustment',
    ];

function isReplenishmentMode(
    mode: ReconcileStockVariancePayload['resolution_mode'],
): boolean {
    return REPLENISHMENT_MODES.includes(mode);
}

function parseSerialNumbers(raw: string): string[] {
    return raw
        .split(/[\n,;]+/)
        .map((value) => value.trim())
        .filter((value) => value !== '');
}

function DetailRow({
    label,
    children,
}: Readonly<{ label: string; children: React.ReactNode }>) {
    return (
        <div className="flex items-baseline justify-between gap-3">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="text-right font-medium text-foreground tabular-nums">
                {children}
            </dd>
        </div>
    );
}

export function ReconcileStockVarianceDialog({
    variance,
    canOverrideExpiredLot,
    isSubmitting,
    onClose,
    onSubmit,
}: Readonly<{
    variance: PosStockVariance;
    canOverrideExpiredLot: boolean;
    isSubmitting: boolean;
    onClose: () => void;
    onSubmit: (payload: ReconcileStockVariancePayload) => void;
}>) {
    const { t } = useTranslation();

    const [mode, setMode] = useState<
        ReconcileStockVariancePayload['resolution_mode']
    >('resolved_via_stocktake');
    const [notes, setNotes] = useState(variance.notes ?? '');
    const [counterAccountId, setCounterAccountId] = useState('');
    const [allowExpiredLot, setAllowExpiredLot] = useState(false);
    const scannedSerials =
        variance.pos_order_item?.scanned_serial_numbers ?? [];
    const [serialRaw, setSerialRaw] = useState(() => scannedSerials.join('\n'));

    const replenishment = isReplenishmentMode(mode);
    const isLot = variance.tracking_mode === 'lot';
    const isSerial = variance.tracking_mode === 'serial';
    const serialNumbers = useMemo(
        () => parseSerialNumbers(serialRaw),
        [serialRaw],
    );
    const shortageCount = Number(variance.shortage_quantity);
    const serialMismatch =
        isSerial &&
        replenishment &&
        serialNumbers.length > 0 &&
        serialNumbers.length !== Math.trunc(shortageCount);
    const duplicateSerials =
        new Set(serialNumbers).size !== serialNumbers.length;
    const notesTooLong = notes.trim().length > 2000;
    const canSubmit =
        !isSubmitting && !serialMismatch && !duplicateSerials && !notesTooLong;

    const submit = () => {
        if (!canSubmit) {
            return;
        }

        const payload: ReconcileStockVariancePayload = {
            resolution_mode: mode,
        };
        const trimmedNotes = notes.trim();

        if (trimmedNotes !== '') {
            payload.notes = trimmedNotes;
        }

        if (replenishment && isLot && allowExpiredLot) {
            payload.allow_expired_lot = true;
        }

        if (replenishment && isSerial && serialNumbers.length > 0) {
            payload.serial_numbers = serialNumbers;
        }

        if (!replenishment && counterAccountId !== '') {
            payload.counter_account_id = Number(counterAccountId);
        }

        onSubmit(payload);
    };

    return (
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
                        {t('page.pos_variances.reconcile_title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('page.pos_variances.reconcile_description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    <dl className="grid gap-1.5 rounded-lg border border-border bg-muted/40 p-3 text-sm">
                        <DetailRow label={t('page.pos_variances.order_number')}>
                            {variance.pos_order?.order_number ?? '-'}
                        </DetailRow>
                        <DetailRow label={t('page.pos_variances.product')}>
                            {variance.product === null
                                ? '-'
                                : `${variance.product.code ?? '-'} · ${variance.product.name}`}
                        </DetailRow>
                        <DetailRow label={t('page.pos_variances.warehouse')}>
                            {variance.warehouse?.name ?? '-'}
                        </DetailRow>
                        <DetailRow
                            label={t(
                                'page.pos_variances.effective_posting_date',
                            )}
                        >
                            {variance.pos_order?.effective_posting_date ?? '-'}
                        </DetailRow>
                        <DetailRow
                            label={t('page.pos_variances.transacted_at')}
                        >
                            {formatDateTime(variance.pos_order?.transacted_at, {
                                fallback: '-',
                            })}
                        </DetailRow>
                        <div className="flex items-baseline justify-between gap-3">
                            <dt className="text-muted-foreground">
                                {t('page.pos_variances.tax_status')}
                            </dt>
                            <dd>
                                <PosTaxStatusBadge
                                    status={
                                        variance.pos_order?.tax_status ?? null
                                    }
                                />
                            </dd>
                        </div>
                        <DetailRow
                            label={t('page.pos_variances.tax_treatment')}
                        >
                            {variance.pos_order?.tax_treatment == null
                                ? '-'
                                : t(
                                      TAX_TREATMENT_LABEL_KEYS[
                                          variance.pos_order.tax_treatment
                                      ] ??
                                          'page.pos_variances.tax_treatment_standard_tax_invoice',
                                  )}
                        </DetailRow>
                        <div className="flex items-baseline justify-between gap-3">
                            <dt className="text-muted-foreground">
                                {t('page.pos_variances.pending_payment_proofs')}
                            </dt>
                            <dd>
                                <PosPendingProofsBadge
                                    count={
                                        variance.pos_order
                                            ?.pending_payment_proofs_count ?? 0
                                    }
                                />
                            </dd>
                        </div>
                        <DetailRow
                            label={t('page.pos_variances.shortage_quantity')}
                        >
                            {variance.shortage_quantity}
                        </DetailRow>
                        <DetailRow
                            label={t(
                                'page.pos_variances.provisional_unit_cost',
                            )}
                        >
                            {formatCurrency(variance.provisional_unit_cost)}
                        </DetailRow>
                        <DetailRow
                            label={t(
                                'page.pos_variances.provisional_cogs_amount',
                            )}
                        >
                            {formatCurrency(variance.provisional_cogs_amount)}
                        </DetailRow>
                        <div className="flex items-baseline justify-between gap-3">
                            <dt className="text-muted-foreground">
                                {t('page.pos_variances.tracking_mode')}
                            </dt>
                            <dd>
                                <Badge variant="outline">
                                    {t(
                                        TRACKING_LABEL_KEYS[
                                            variance.tracking_mode
                                        ],
                                    )}
                                </Badge>
                            </dd>
                        </div>
                        <DetailRow label={t('page.pos_variances.resolver')}>
                            {variance.resolver?.name ?? '-'}
                        </DetailRow>
                        <DetailRow
                            label={t(
                                'page.pos_variances.resolution_journal_entry',
                            )}
                        >
                            {variance.resolution_journal_entry?.entry_number ??
                                '-'}
                        </DetailRow>
                    </dl>

                    <Alert>
                        <Info />
                        <AlertTitle>
                            {t('page.pos_variances.clearing_account_title')}
                        </AlertTitle>
                        <AlertDescription>
                            {t('page.pos_variances.clearing_account_hint', {
                                amount: formatCurrency(
                                    variance.provisional_cogs_amount,
                                ),
                            })}
                        </AlertDescription>
                    </Alert>

                    <div className="space-y-2">
                        <Label>{t('page.pos_variances.resolution_mode')}</Label>
                        <RadioGroup
                            value={
                                replenishment ? 'replenishment' : 'stocktake'
                            }
                            onValueChange={(value) => {
                                if (value === 'replenishment') {
                                    if (!isReplenishmentMode(mode)) {
                                        setMode('resolved_via_receipt');
                                    }

                                    return;
                                }

                                setMode('resolved_via_stocktake');
                            }}
                            className="gap-2"
                        >
                            <div className="rounded-lg border border-border p-3">
                                <div className="flex items-start gap-2">
                                    <RadioGroupItem
                                        id="pos-variance-mode-replenishment"
                                        value="replenishment"
                                        className="mt-0.5"
                                    />
                                    <div className="space-y-1">
                                        <Label
                                            htmlFor="pos-variance-mode-replenishment"
                                            className="font-medium"
                                        >
                                            {t(
                                                'page.pos_variances.mode_replenishment',
                                            )}
                                        </Label>
                                        <p className="text-xs text-muted-foreground">
                                            {t(
                                                'page.pos_variances.mode_replenishment_hint',
                                            )}
                                        </p>
                                        {replenishment ? (
                                            <div className="flex flex-wrap gap-1 pt-1">
                                                {REPLENISHMENT_MODES.map(
                                                    (option) => (
                                                        <Button
                                                            key={option}
                                                            type="button"
                                                            size="sm"
                                                            variant={
                                                                mode === option
                                                                    ? 'secondary'
                                                                    : 'outline'
                                                            }
                                                            onClick={() =>
                                                                setMode(option)
                                                            }
                                                        >
                                                            {t(
                                                                `page.pos_variances.mode_${option}`,
                                                            )}
                                                        </Button>
                                                    ),
                                                )}
                                            </div>
                                        ) : null}
                                    </div>
                                </div>
                            </div>

                            <div className="rounded-lg border border-border p-3">
                                <div className="flex items-start gap-2">
                                    <RadioGroupItem
                                        id="pos-variance-mode-stocktake"
                                        value="stocktake"
                                        className="mt-0.5"
                                    />
                                    <div className="space-y-1">
                                        <Label
                                            htmlFor="pos-variance-mode-stocktake"
                                            className="font-medium"
                                        >
                                            {t(
                                                'page.pos_variances.mode_stocktake',
                                            )}
                                        </Label>
                                        <p className="text-xs text-muted-foreground">
                                            {t(
                                                'page.pos_variances.mode_stocktake_hint',
                                            )}
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </RadioGroup>
                    </div>

                    {replenishment && isLot ? (
                        <div className="flex items-start gap-2 rounded-lg border border-border p-3">
                            <Checkbox
                                id="pos-variance-allow-expired-lot"
                                checked={allowExpiredLot}
                                disabled={!canOverrideExpiredLot}
                                onCheckedChange={(checked) =>
                                    setAllowExpiredLot(checked === true)
                                }
                            />
                            <div className="space-y-1">
                                <Label htmlFor="pos-variance-allow-expired-lot">
                                    {t('page.pos_variances.allow_expired_lot')}
                                </Label>
                                <p className="text-xs text-muted-foreground">
                                    {canOverrideExpiredLot
                                        ? t(
                                              'page.pos_variances.allow_expired_lot_hint',
                                          )
                                        : t(
                                              'page.pos_variances.allow_expired_lot_forbidden',
                                          )}
                                </p>
                            </div>
                        </div>
                    ) : null}

                    {replenishment && isSerial ? (
                        <div className="space-y-1.5">
                            <Label htmlFor="pos-variance-serials">
                                {t('page.pos_variances.serial_numbers')}
                            </Label>
                            <Textarea
                                id="pos-variance-serials"
                                value={serialRaw}
                                rows={3}
                                placeholder={t(
                                    'page.pos_variances.serial_numbers_placeholder',
                                )}
                                onChange={(event) =>
                                    setSerialRaw(event.target.value)
                                }
                            />
                            {scannedSerials.length > 0 ? (
                                <p className="text-xs text-muted-foreground">
                                    {t(
                                        'page.pos_variances.serial_numbers_scanned_hint',
                                        {
                                            count: String(
                                                scannedSerials.length,
                                            ),
                                        },
                                    )}
                                </p>
                            ) : null}
                            {serialMismatch ? (
                                <p className="text-xs text-destructive-foreground">
                                    {t(
                                        'page.pos_variances.serial_numbers_mismatch',
                                        { count: variance.shortage_quantity },
                                    )}
                                </p>
                            ) : null}
                            {duplicateSerials ? (
                                <p className="text-xs text-destructive-foreground">
                                    {t(
                                        'page.pos_variances.serial_numbers_duplicate',
                                    )}
                                </p>
                            ) : null}
                            {!serialMismatch && !duplicateSerials ? (
                                <p className="text-xs text-muted-foreground">
                                    {t(
                                        'page.pos_variances.serial_numbers_hint',
                                    )}
                                </p>
                            ) : null}
                        </div>
                    ) : null}

                    {!replenishment ? (
                        <div className="space-y-1.5">
                            <Label>
                                {t('page.pos_variances.counter_account')}
                            </Label>
                            <AsyncSelect<AccountOption>
                                url="/api/accounts?type=expense&has_children=0&is_active=1"
                                label={t('page.pos_variances.counter_account')}
                                value={counterAccountId || undefined}
                                leadingOption={{
                                    value: '',
                                    label: t(
                                        'page.pos_variances.counter_account_default',
                                    ),
                                }}
                                placeholder={t(
                                    'page.pos_variances.counter_account_placeholder',
                                )}
                                labelFn={(account) =>
                                    `${account.code} — ${account.name}`
                                }
                                onValueChange={(value) =>
                                    setCounterAccountId(value)
                                }
                            />
                            <p className="text-xs text-muted-foreground">
                                {t('page.pos_variances.counter_account_hint')}
                            </p>
                        </div>
                    ) : null}

                    <div className="space-y-1.5">
                        <Label htmlFor="pos-variance-notes">
                            {t('page.pos_variances.notes')}
                        </Label>
                        <Textarea
                            id="pos-variance-notes"
                            value={notes}
                            rows={3}
                            maxLength={2000}
                            onChange={(event) => setNotes(event.target.value)}
                        />
                        {notesTooLong ? (
                            <p className="text-xs text-destructive-foreground">
                                {t('page.pos_variances.notes_too_long')}
                            </p>
                        ) : null}
                    </div>

                    {replenishment ? (
                        <Alert>
                            <AlertTriangle />
                            <AlertTitle>
                                {t(
                                    'page.pos_variances.replenishment_warning_title',
                                )}
                            </AlertTitle>
                            <AlertDescription>
                                {t(
                                    'page.pos_variances.replenishment_warning_hint',
                                )}
                            </AlertDescription>
                        </Alert>
                    ) : null}
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={onClose}
                        disabled={isSubmitting}
                    >
                        {t('common.cancel')}
                    </Button>
                    <Button
                        type="button"
                        onClick={submit}
                        disabled={!canSubmit}
                    >
                        {t('page.pos_variances.reconcile_submit')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

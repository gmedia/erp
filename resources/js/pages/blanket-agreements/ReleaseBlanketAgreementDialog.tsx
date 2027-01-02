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
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { formatNumber } from '@/utils/formatters';
import { useState } from 'react';
import { toast } from 'sonner';
import {
    todayInputValue,
    ui,
    type BlanketAgreement,
} from './blanket-agreements-types';

interface ReleaseBlanketAgreementDialogProps {
    agreement: BlanketAgreement;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => Promise<void> | void;
}

const DATE_ONLY = /^\d{4}-\d{2}-\d{2}$/;
const DECIMAL = /^\d+(?:\.\d{1,4})?$/;

export function ReleaseBlanketAgreementDialog({
    agreement,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<ReleaseBlanketAgreementDialogProps>) {
    const { t } = useTranslation();
    const items = agreement.items ?? [];
    const [warehouseId, setWarehouseId] = useState('');
    const [releaseDate, setReleaseDate] = useState(todayInputValue());
    const [notes, setNotes] = useState('');
    const [quantities, setQuantities] = useState<Record<number, string>>({});

    const setQuantity = (itemId: number, value: string) => {
        setQuantities((current) => ({ ...current, [itemId]: value }));
    };

    const handleSubmit = async () => {
        if (!warehouseId || !DATE_ONLY.test(releaseDate)) {
            toast.error(ui(t, 'release.invalid'));
            return;
        }

        const lines: Array<{
            blanket_purchase_agreement_item_id: number;
            quantity: string;
        }> = [];

        for (const item of items) {
            const raw = (quantities[item.id] ?? '').trim();

            if (raw === '') {
                continue;
            }

            if (!DECIMAL.test(raw) || Number.parseFloat(raw) <= 0) {
                toast.error(ui(t, 'release.invalid'));
                return;
            }

            lines.push({
                blanket_purchase_agreement_item_id: item.id,
                quantity: raw,
            });
        }

        if (lines.length === 0) {
            toast.error(ui(t, 'release.no_quantity'));
            return;
        }

        try {
            await onSubmit({
                warehouse_id: Number(warehouseId),
                release_date: releaseDate,
                notes: notes.trim() === '' ? null : notes.trim(),
                items: lines,
            });
        } catch {
            // Error toast ditangani pemanggil; dialog tetap terbuka.
        }
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent
                mobileFullscreen
                className="max-h-[90vh] overflow-y-auto sm:max-w-2xl"
                data-testid="blanket-agreement-release-dialog"
            >
                <DialogHeader>
                    <DialogTitle>{ui(t, 'release.title')}</DialogTitle>
                    <DialogDescription>
                        {ui(t, 'release.description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="space-y-1.5">
                            <Label>{ui(t, 'release.warehouse')}</Label>
                            <AsyncSelect
                                url="/api/warehouses"
                                label={ui(t, 'release.warehouse')}
                                value={warehouseId}
                                onValueChange={setWarehouseId}
                                placeholder={ui(
                                    t,
                                    'release.warehouse_placeholder',
                                )}
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="bpa-release-date">
                                {ui(t, 'release.release_date')}
                            </Label>
                            <Input
                                id="bpa-release-date"
                                type="date"
                                min={agreement.start_date}
                                max={agreement.end_date}
                                value={releaseDate}
                                onChange={(event) =>
                                    setReleaseDate(event.target.value)
                                }
                            />
                        </div>
                    </div>

                    <div className="space-y-2">
                        {items.map((item) => (
                            <div
                                key={item.id}
                                className="grid gap-2 rounded-lg border border-border bg-card p-3 sm:grid-cols-[1fr_10rem] sm:items-end"
                                data-testid="blanket-agreement-release-line"
                            >
                                <div className="min-w-0 space-y-1">
                                    <p className="truncate text-sm font-medium text-foreground">
                                        {item.product?.name ?? item.description}
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        {ui(t, 'release.remaining')}:{' '}
                                        <span className="tabular-nums">
                                            {formatNumber(item.remaining_qty, {
                                                maximumFractionDigits: 4,
                                            })}
                                        </span>{' '}
                                        {item.unit?.name ?? ''}
                                    </p>
                                </div>
                                <div className="space-y-1.5">
                                    <Label
                                        htmlFor={`bpa-release-qty-${item.id}`}
                                        className="text-xs"
                                    >
                                        {ui(t, 'release.quantity')}
                                    </Label>
                                    <Input
                                        id={`bpa-release-qty-${item.id}`}
                                        inputMode="decimal"
                                        value={quantities[item.id] ?? ''}
                                        onChange={(event) =>
                                            setQuantity(
                                                item.id,
                                                event.target.value,
                                            )
                                        }
                                        placeholder="0"
                                    />
                                </div>
                            </div>
                        ))}
                    </div>

                    <div className="space-y-1.5">
                        <Label htmlFor="bpa-release-notes">
                            {ui(t, 'release.notes')}
                        </Label>
                        <Textarea
                            id="bpa-release-notes"
                            rows={2}
                            value={notes}
                            onChange={(event) => setNotes(event.target.value)}
                        />
                    </div>
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={onClose}
                        disabled={isSaving}
                    >
                        {ui(t, 'release.cancel')}
                    </Button>
                    <Button
                        type="button"
                        onClick={() => void handleSubmit()}
                        disabled={isSaving}
                        data-testid="blanket-agreement-release-submit"
                    >
                        {ui(
                            t,
                            isSaving ? 'release.submitting' : 'release.submit',
                        )}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

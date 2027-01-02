'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import type { DemandForecastReportItem } from '@/components/reports/demand-forecast/Columns';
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
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { toDateInputValue } from '@/utils/date-format';
import { handleApiError } from '@/utils/errorHandling';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import { Loader2, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';

export type ReplenishmentTarget = 'purchase_request' | 'purchase_rfq';

export type DemandForecastReplenishmentDocument = {
    type: ReplenishmentTarget;
    id: number;
    ulid: string;
    number: string | null;
    status: string;
};

export type DemandForecastReplenishmentResult = {
    id: number;
    ulid: string;
    target_type: ReplenishmentTarget;
    idempotent_replay: boolean;
    item_count: number;
    total_requested_qty: string;
    document: DemandForecastReplenishmentDocument | null;
};

type SupplierRow = {
    key: string;
    supplier_id: string;
};

type CreateReplenishmentDialogProps = {
    selectedRows: DemandForecastReportItem[];
    canCreatePurchaseRequest: boolean;
    canCreatePurchaseRfq: boolean;
    onClose: () => void;
    onSuccess: (result: DemandForecastReplenishmentResult) => void;
};

const DECIMAL_PATTERN = /^\d+(?:\.\d{1,4})?$/;

function rowKey(row: DemandForecastReportItem): string {
    return `${row.warehouse.id}:${row.product.id}`;
}

function newSupplierRow(): SupplierRow {
    return {
        key: Math.random().toString(36).slice(2),
        supplier_id: '',
    };
}

function newIdempotencyKey(): string {
    if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) {
        return crypto.randomUUID();
    }

    return `replenishment-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

function singleNumber(values: Array<number | null | undefined>): number | null {
    const unique = Array.from(
        new Set(
            values.filter(
                (value): value is number => typeof value === 'number',
            ),
        ),
    );

    return unique.length === 1 ? (unique[0] ?? null) : null;
}

function formatQty(value: string): string {
    return formatNumberByRegionalSettings(value, {
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    });
}

export function CreateReplenishmentDialog({
    selectedRows,
    canCreatePurchaseRequest,
    canCreatePurchaseRfq,
    onClose,
    onSuccess,
}: Readonly<CreateReplenishmentDialogProps>) {
    const { t } = useTranslation();
    const allowedTargets: ReplenishmentTarget[] = [];

    if (canCreatePurchaseRequest) {
        allowedTargets.push('purchase_request');
    }

    if (canCreatePurchaseRfq) {
        allowedTargets.push('purchase_rfq');
    }

    const branchIds = Array.from(
        new Set(
            selectedRows
                .map((row) => row.warehouse.branch.id)
                .filter((id): id is number => typeof id === 'number'),
        ),
    );
    const hasMixedBranches = branchIds.length > 1;
    const initialBranchId = singleNumber(
        selectedRows.map((row) => row.warehouse.branch.id),
    );
    const initialWarehouseId = singleNumber(
        selectedRows.map((row) => row.warehouse.id),
    );

    const [targetType, setTargetType] = useState<ReplenishmentTarget>(
        allowedTargets[0] ?? 'purchase_request',
    );
    const [branchId, setBranchId] = useState(
        initialBranchId !== null ? String(initialBranchId) : '',
    );
    const [branchLabel, setBranchLabel] = useState(
        initialBranchId !== null
            ? (selectedRows.find(
                  (row) => row.warehouse.branch.id === initialBranchId,
              )?.warehouse.branch.name ?? '')
            : '',
    );
    const [warehouseId, setWarehouseId] = useState(
        initialWarehouseId !== null ? String(initialWarehouseId) : '',
    );
    const [warehouseLabel, setWarehouseLabel] = useState(
        initialWarehouseId !== null
            ? (selectedRows.find(
                  (row) => row.warehouse.id === initialWarehouseId,
              )?.warehouse.name ?? '')
            : '',
    );
    const [departmentId, setDepartmentId] = useState('');
    const [suppliers, setSuppliers] = useState<SupplierRow[]>([
        newSupplierRow(),
    ]);
    const [neededByDate, setNeededByDate] = useState(
        toDateInputValue(new Date(Date.now() + 7 * 24 * 60 * 60 * 1000)),
    );
    const [notes, setNotes] = useState('');
    const [quantities, setQuantities] = useState<Record<string, string>>(() =>
        Object.fromEntries(
            selectedRows.map((row) => [rowKey(row), row.suggested_reorder_qty]),
        ),
    );
    const [idempotencyKey] = useState(newIdempotencyKey);
    const [submitting, setSubmitting] = useState(false);
    const [formError, setFormError] = useState<string | null>(null);

    const updateSupplier = (index: number, supplierId: string) => {
        setSuppliers((current) =>
            current.map((supplier, itemIndex) =>
                itemIndex === index
                    ? { ...supplier, supplier_id: supplierId }
                    : supplier,
            ),
        );
    };

    const handleSubmit = async () => {
        setFormError(null);

        if (hasMixedBranches) {
            setFormError(t('demand_forecast.replenishment.mixed_branches'));
            return;
        }

        if (branchId === '') {
            setFormError(t('demand_forecast.replenishment.branch_required'));
            return;
        }

        if (selectedRows.length === 0) {
            setFormError(t('demand_forecast.replenishment.no_items'));
            return;
        }

        const items: Array<{ product_id: number; quantity: string }> = [];

        for (const row of selectedRows) {
            const quantity = (quantities[rowKey(row)] ?? '').trim();

            if (
                DECIMAL_PATTERN.test(quantity) !== true ||
                Number.parseFloat(quantity) <= 0
            ) {
                setFormError(
                    t('demand_forecast.replenishment.invalid_quantity'),
                );
                return;
            }

            items.push({
                product_id: row.product.id,
                quantity,
            });
        }

        const supplierIds =
            targetType === 'purchase_rfq'
                ? Array.from(
                      new Set(
                          suppliers
                              .map((supplier) => Number(supplier.supplier_id))
                              .filter((id) => Number.isFinite(id) && id > 0),
                      ),
                  )
                : [];

        const payload: Record<string, unknown> = {
            target_type: targetType,
            branch_id: Number(branchId),
            warehouse_id: warehouseId !== '' ? Number(warehouseId) : null,
            department_id: departmentId !== '' ? Number(departmentId) : null,
            needed_by_date: neededByDate !== '' ? neededByDate : null,
            notes: notes.trim() !== '' ? notes.trim() : null,
            idempotency_key: idempotencyKey,
            horizon_days: selectedRows[0]?.horizon_days,
            lookback_days: selectedRows[0]?.lookback_days,
            items,
        };

        if (targetType === 'purchase_rfq') {
            payload.supplier_ids = supplierIds;
        }

        setSubmitting(true);

        try {
            const response = await axios.post<{
                data: DemandForecastReplenishmentResult;
            }>('/api/reports/demand-forecast/replenishments', payload);

            onSuccess(response.data.data);
        } catch (error) {
            const parsed = handleApiError(
                error,
                t('demand_forecast.replenishment.failed'),
            );
            setFormError(parsed.message);
        } finally {
            setSubmitting(false);
        }
    };

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !submitting) {
                    onClose();
                }
            }}
        >
            <DialogContent
                mobileFullscreen
                closeLabel={t('demand_forecast.replenishment.cancel')}
                className="max-h-[90vh] overflow-y-auto sm:max-w-3xl"
                data-testid="demand-forecast-replenishment-dialog"
            >
                <DialogHeader>
                    <DialogTitle>
                        {t('demand_forecast.replenishment.dialog_title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('demand_forecast.replenishment.dialog_description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    {hasMixedBranches ? (
                        <p
                            role="alert"
                            className="rounded-md border border-destructive/40 bg-destructive-soft px-3 py-2 text-sm text-destructive"
                        >
                            {t('demand_forecast.replenishment.mixed_branches')}
                        </p>
                    ) : null}

                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="space-y-1.5">
                            <Label htmlFor="df-replenishment-target">
                                {t('demand_forecast.replenishment.target')}
                            </Label>
                            <Select
                                value={targetType}
                                onValueChange={(value) =>
                                    setTargetType(value as ReplenishmentTarget)
                                }
                                disabled={submitting}
                            >
                                <SelectTrigger
                                    id="df-replenishment-target"
                                    aria-label={t(
                                        'demand_forecast.replenishment.target',
                                    )}
                                    data-testid="replenishment-target"
                                >
                                    <SelectValue
                                        placeholder={t(
                                            'demand_forecast.replenishment.target_placeholder',
                                        )}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    {allowedTargets.includes(
                                        'purchase_request',
                                    ) ? (
                                        <SelectItem value="purchase_request">
                                            {t(
                                                'demand_forecast.replenishment.target_purchase_request',
                                            )}
                                        </SelectItem>
                                    ) : null}
                                    {allowedTargets.includes('purchase_rfq') ? (
                                        <SelectItem value="purchase_rfq">
                                            {t(
                                                'demand_forecast.replenishment.target_purchase_rfq',
                                            )}
                                        </SelectItem>
                                    ) : null}
                                </SelectContent>
                            </Select>
                        </div>

                        <div className="space-y-1.5">
                            <Label>
                                {t('demand_forecast.replenishment.branch')}
                            </Label>
                            <AsyncSelect
                                url="/api/branches"
                                value={branchId}
                                onValueChange={(value) => {
                                    setBranchId(value);
                                    setBranchLabel('');
                                    setWarehouseId('');
                                    setWarehouseLabel('');
                                }}
                                label={t(
                                    'demand_forecast.replenishment.branch',
                                )}
                                placeholder={t(
                                    'demand_forecast.replenishment.branch_placeholder',
                                )}
                                initialLabel={branchLabel}
                                disabled={submitting}
                            />
                        </div>

                        <div className="space-y-1.5">
                            <Label>
                                {t('demand_forecast.replenishment.warehouse')}
                            </Label>
                            <AsyncSelect
                                url={
                                    branchId !== ''
                                        ? `/api/warehouses?branch_id=${encodeURIComponent(branchId)}`
                                        : '/api/warehouses'
                                }
                                value={warehouseId}
                                onValueChange={setWarehouseId}
                                label={t(
                                    'demand_forecast.replenishment.warehouse',
                                )}
                                placeholder={t(
                                    'demand_forecast.replenishment.warehouse_placeholder',
                                )}
                                initialLabel={warehouseLabel}
                                disabled={submitting}
                            />
                        </div>

                        <div className="space-y-1.5">
                            <Label>
                                {t('demand_forecast.replenishment.department')}
                            </Label>
                            <AsyncSelect
                                url="/api/departments"
                                value={departmentId}
                                onValueChange={setDepartmentId}
                                label={t(
                                    'demand_forecast.replenishment.department',
                                )}
                                placeholder={t(
                                    'demand_forecast.replenishment.department_placeholder',
                                )}
                                disabled={submitting}
                            />
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="df-replenishment-needed-by">
                                {t(
                                    'demand_forecast.replenishment.needed_by_date',
                                )}
                            </Label>
                            <Input
                                id="df-replenishment-needed-by"
                                type="date"
                                value={neededByDate}
                                onChange={(event) =>
                                    setNeededByDate(event.target.value)
                                }
                                disabled={submitting}
                            />
                        </div>
                    </div>

                    {targetType === 'purchase_rfq' ? (
                        <div className="space-y-2">
                            <div className="flex items-center justify-between gap-2">
                                <Label>
                                    {t(
                                        'demand_forecast.replenishment.suppliers',
                                    )}
                                </Label>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    size="sm"
                                    disabled={submitting}
                                    onClick={() =>
                                        setSuppliers((current) => [
                                            ...current,
                                            newSupplierRow(),
                                        ])
                                    }
                                >
                                    <Plus className="size-3.5" />
                                    {t(
                                        'demand_forecast.replenishment.add_supplier',
                                    )}
                                </Button>
                            </div>
                            {suppliers.map((supplier, index) => (
                                <div
                                    key={supplier.key}
                                    className="flex items-end gap-2"
                                >
                                    <div className="flex-1">
                                        <AsyncSelect
                                            url="/api/suppliers"
                                            value={supplier.supplier_id}
                                            onValueChange={(value) =>
                                                updateSupplier(index, value)
                                            }
                                            label={t(
                                                'demand_forecast.replenishment.suppliers',
                                            )}
                                            placeholder={t(
                                                'demand_forecast.replenishment.supplier_placeholder',
                                            )}
                                            disabled={submitting}
                                        />
                                    </div>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        aria-label={t(
                                            'demand_forecast.replenishment.remove_supplier',
                                        )}
                                        disabled={
                                            submitting || suppliers.length <= 1
                                        }
                                        onClick={() =>
                                            setSuppliers((current) =>
                                                current.filter(
                                                    (_, itemIndex) =>
                                                        itemIndex !== index,
                                                ),
                                            )
                                        }
                                    >
                                        <Trash2 className="size-4" />
                                    </Button>
                                </div>
                            ))}
                        </div>
                    ) : null}

                    <div className="space-y-2">
                        <div className="flex items-center justify-between gap-2">
                            <Label>
                                {t('demand_forecast.replenishment.items')}
                            </Label>
                            <span className="text-xs text-muted-foreground">
                                {t(
                                    'demand_forecast.replenishment.selected_count',
                                    { count: String(selectedRows.length) },
                                )}
                            </span>
                        </div>
                        <div className="max-h-56 overflow-y-auto rounded-md border border-border">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>
                                            {t(
                                                'demand_forecast.replenishment.product',
                                            )}
                                        </TableHead>
                                        <TableHead>
                                            {t(
                                                'demand_forecast.replenishment.warehouse_column',
                                            )}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {t(
                                                'demand_forecast.replenishment.suggested_qty',
                                            )}
                                        </TableHead>
                                        <TableHead>
                                            {t(
                                                'demand_forecast.replenishment.quantity',
                                            )}
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {selectedRows.map((row) => (
                                        <TableRow key={rowKey(row)}>
                                            <TableCell>
                                                <div className="font-medium">
                                                    {row.product.name}
                                                </div>
                                                <div className="text-xs text-muted-foreground">
                                                    {row.product.code ?? '-'}
                                                </div>
                                            </TableCell>
                                            <TableCell>
                                                {row.warehouse.name}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {formatQty(
                                                    row.suggested_reorder_qty,
                                                )}
                                            </TableCell>
                                            <TableCell>
                                                <Input
                                                    type="number"
                                                    min="0.01"
                                                    step="0.0001"
                                                    aria-label={t(
                                                        'demand_forecast.replenishment.quantity',
                                                    )}
                                                    className="h-8 w-28"
                                                    value={
                                                        quantities[
                                                            rowKey(row)
                                                        ] ?? ''
                                                    }
                                                    onChange={(event) =>
                                                        setQuantities(
                                                            (current) => ({
                                                                ...current,
                                                                [rowKey(row)]:
                                                                    event.target
                                                                        .value,
                                                            }),
                                                        )
                                                    }
                                                    disabled={submitting}
                                                />
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    </div>

                    <div className="space-y-1.5">
                        <Label htmlFor="df-replenishment-notes">
                            {t('demand_forecast.replenishment.notes')}
                        </Label>
                        <Textarea
                            id="df-replenishment-notes"
                            value={notes}
                            onChange={(event) => setNotes(event.target.value)}
                            placeholder={t(
                                'demand_forecast.replenishment.notes_placeholder',
                            )}
                            disabled={submitting}
                        />
                    </div>

                    {formError !== null ? (
                        <p role="alert" className="text-sm text-destructive">
                            {formError}
                        </p>
                    ) : null}
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={onClose}
                        disabled={submitting}
                    >
                        {t('demand_forecast.replenishment.cancel')}
                    </Button>
                    <Button
                        type="button"
                        onClick={() => void handleSubmit()}
                        disabled={
                            submitting ||
                            hasMixedBranches ||
                            branchId === '' ||
                            selectedRows.length === 0
                        }
                        data-testid="replenishment-submit"
                    >
                        {submitting ? (
                            <>
                                <Loader2 className="size-4 animate-spin" />
                                {t('demand_forecast.replenishment.submitting')}
                            </>
                        ) : (
                            t('demand_forecast.replenishment.submit')
                        )}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

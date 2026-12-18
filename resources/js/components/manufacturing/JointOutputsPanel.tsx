'use client';

import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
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
import { Skeleton } from '@/components/ui/skeleton';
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
import axiosInstance from '@/lib/axios';
import { parseApiError } from '@/utils/errorHandling';
import {
    formatCurrencyByRegionalSettings,
    formatNumberByRegionalSettings,
} from '@/utils/number-format';
import {
    useMutation,
    useQueries,
    useQuery,
    useQueryClient,
} from '@tanstack/react-query';
import { useState } from 'react';
import { toast } from 'sonner';

type OutputMode = 'bom-version' | 'production-order';
type OutputRole = 'primary' | 'co_product' | 'by_product';
type AllocationMethod =
    'nrv' | 'weight' | 'fixed_percent' | 'by_product_credit';

interface JointOutputRow {
    id: number;
    ulid: string;
    product_id: number;
    output_role: OutputRole;
    allocation_method: AllocationMethod;
    allocation_percent: string | null;
    yield_quantity?: string;
    planned_qty?: string;
    actual_good_qty?: string;
    scrap_qty?: string;
    estimated_selling_price: string;
    separable_further_cost: string;
    physical_weight_factor: string;
    allocated_total_cost?: string;
    allocated_unit_cost?: string;
    lot_code?: string | null;
}

interface ProductOption {
    id: number;
    code: string;
    name: string;
}

interface PreviewRow {
    key: number | string;
    output_role: OutputRole;
    actual_good_qty: string;
    allocation_method: AllocationMethod;
    allocation_percent: string | null;
    estimated_selling_price: string;
    separable_further_cost: string;
    physical_weight_factor: string;
    by_product_credit: string;
    allocated_total_cost: string;
    allocated_unit_cost: string;
}

interface PreviewResult {
    data: PreviewRow[];
    total_joint_pool: string;
}

interface EditableOutputRow {
    key: string;
    product_id: string;
    output_role: OutputRole;
    allocation_method: AllocationMethod;
    allocation_percent: string;
    yield_quantity: string;
    planned_qty: string;
    actual_good_qty: string;
    scrap_qty: string;
    estimated_selling_price: string;
    separable_further_cost: string;
    physical_weight_factor: string;
    lot_code: string;
}

export interface JointOutputsPanelProps {
    mode: OutputMode;
    /** ULID versi BOM atau ULID perintah produksi (route key publik). */
    ulid: string;
}

const ROLES: readonly OutputRole[] = ['primary', 'co_product', 'by_product'];
const METHODS: readonly AllocationMethod[] = [
    'nrv',
    'weight',
    'fixed_percent',
    'by_product_credit',
];
const ROLE_VARIANT: Record<OutputRole, BadgeVariant> = {
    primary: 'default',
    co_product: 'info',
    by_product: 'neutral',
};
const EMPTY_OUTPUTS: JointOutputRow[] = [];
const EMPTY_PRODUCTS: ProductOption[] = [];

let rowKeySequence = 0;

function nextRowKey(): string {
    rowKeySequence += 1;

    return `joint-output-row-${rowKeySequence}`;
}

function trimDecimal(value: string | null | undefined): string {
    if (value === null || value === undefined || value === '') {
        return '';
    }

    return value.includes('.')
        ? value.replace(/0+$/, '').replace(/\.$/, '')
        : value;
}

function formatQuantity(value: string | null | undefined): string {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return formatNumberByRegionalSettings(value, {
        maximumFractionDigits: 4,
    });
}

function formatMoney(value: string | null | undefined): string {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return formatCurrencyByRegionalSettings(value, {
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    });
}

function formatUnitCost(value: string | null | undefined): string {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return formatCurrencyByRegionalSettings(value, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 6,
    });
}

function formatPercent(value: string | null): string {
    if (value === null || value === '') {
        return '-';
    }

    return `${formatNumberByRegionalSettings(value, {
        maximumFractionDigits: 4,
    })}%`;
}

function isNonNegativeDecimal(value: string): boolean {
    const trimmed = value.trim();

    return /^\d+(\.\d+)?$/.test(trimmed) && Number(trimmed) >= 0;
}

function isPositiveDecimal(value: string): boolean {
    return isNonNegativeDecimal(value) && Number(value.trim()) > 0;
}

function isPercentValue(value: string): boolean {
    if (value.trim() === '') {
        return true;
    }

    return isNonNegativeDecimal(value) && Number(value.trim()) <= 100;
}

function toEditableRow(output: JointOutputRow): EditableOutputRow {
    return {
        key: `output-${output.id}`,
        product_id: String(output.product_id),
        output_role: output.output_role,
        allocation_method: output.allocation_method,
        allocation_percent: trimDecimal(output.allocation_percent),
        yield_quantity: trimDecimal(output.yield_quantity),
        planned_qty: trimDecimal(output.planned_qty),
        actual_good_qty: trimDecimal(output.actual_good_qty),
        scrap_qty: trimDecimal(output.scrap_qty),
        estimated_selling_price: trimDecimal(output.estimated_selling_price),
        separable_further_cost: trimDecimal(output.separable_further_cost),
        physical_weight_factor: trimDecimal(output.physical_weight_factor),
        lot_code: output.lot_code ?? '',
    };
}

function emptyEditableRow(): EditableOutputRow {
    return {
        key: nextRowKey(),
        product_id: '',
        output_role: 'co_product',
        allocation_method: 'nrv',
        allocation_percent: '',
        yield_quantity: '',
        planned_qty: '',
        actual_good_qty: '',
        scrap_qty: '',
        estimated_selling_price: '0',
        separable_further_cost: '0',
        physical_weight_factor: '1',
        lot_code: '',
    };
}

function validateRows(
    rows: readonly EditableOutputRow[],
    mode: OutputMode,
    translate: (key: string) => string,
): string | null {
    if (rows.length === 0) {
        return translate('manufacturing_outputs.ui.dialog.empty');
    }

    const seenProducts = new Set<number>();

    for (const row of rows) {
        const productId = Number(row.product_id);

        if (
            row.product_id === '' ||
            !Number.isInteger(productId) ||
            productId <= 0
        ) {
            return translate(
                'manufacturing_outputs.ui.validation.product_required',
            );
        }

        if (seenProducts.has(productId)) {
            return translate(
                'manufacturing_outputs.ui.validation.product_duplicate',
            );
        }

        seenProducts.add(productId);

        if (mode === 'bom-version') {
            if (!isPositiveDecimal(row.yield_quantity)) {
                return translate(
                    'manufacturing_outputs.ui.validation.quantity_invalid',
                );
            }
        } else {
            for (const quantity of [
                row.planned_qty,
                row.actual_good_qty,
                row.scrap_qty,
            ]) {
                if (quantity.trim() !== '' && !isNonNegativeDecimal(quantity)) {
                    return translate(
                        'manufacturing_outputs.ui.validation.number_invalid',
                    );
                }
            }
        }

        if (
            !isNonNegativeDecimal(
                row.estimated_selling_price.trim() === ''
                    ? '0'
                    : row.estimated_selling_price,
            ) ||
            !isNonNegativeDecimal(
                row.separable_further_cost.trim() === ''
                    ? '0'
                    : row.separable_further_cost,
            ) ||
            !isNonNegativeDecimal(
                row.physical_weight_factor.trim() === ''
                    ? '1'
                    : row.physical_weight_factor,
            )
        ) {
            return translate(
                'manufacturing_outputs.ui.validation.number_invalid',
            );
        }

        if (!isPercentValue(row.allocation_percent)) {
            return translate(
                'manufacturing_outputs.ui.validation.percent_invalid',
            );
        }
    }

    return null;
}

function buildPayload(rows: readonly EditableOutputRow[], mode: OutputMode) {
    return {
        outputs: rows.map((row) => {
            const common = {
                product_id: Number(row.product_id),
                output_role: row.output_role,
                allocation_method: row.allocation_method,
                allocation_percent:
                    row.allocation_percent.trim() === ''
                        ? null
                        : row.allocation_percent.trim(),
                estimated_selling_price:
                    row.estimated_selling_price.trim() === ''
                        ? '0'
                        : row.estimated_selling_price.trim(),
                separable_further_cost:
                    row.separable_further_cost.trim() === ''
                        ? '0'
                        : row.separable_further_cost.trim(),
                physical_weight_factor:
                    row.physical_weight_factor.trim() === ''
                        ? '1'
                        : row.physical_weight_factor.trim(),
            };

            if (mode === 'bom-version') {
                return {
                    ...common,
                    yield_quantity: row.yield_quantity.trim(),
                };
            }

            return {
                ...common,
                planned_qty:
                    row.planned_qty.trim() === ''
                        ? '0'
                        : row.planned_qty.trim(),
                actual_good_qty:
                    row.actual_good_qty.trim() === ''
                        ? '0'
                        : row.actual_good_qty.trim(),
                scrap_qty:
                    row.scrap_qty.trim() === '' ? '0' : row.scrap_qty.trim(),
                lot_code:
                    row.lot_code.trim() === '' ? null : row.lot_code.trim(),
            };
        }),
    };
}

function DecimalField({
    id,
    label,
    value,
    onChange,
}: Readonly<{
    id: string;
    label: string;
    value: string;
    onChange: (value: string) => void;
}>) {
    return (
        <div className="min-w-0 space-y-1">
            <Label htmlFor={id}>{label}</Label>
            <Input
                id={id}
                inputMode="decimal"
                value={value}
                onChange={(event) => onChange(event.target.value)}
                className="w-full min-w-0 text-right tabular-nums"
            />
        </div>
    );
}

/**
 * Panel output bersama (co-product / by-product) untuk versi BOM dan perintah produksi.
 * Memuat output dari `/api/manufacturing-outputs`, menyinkronkan baris lewat dialog, dan
 * (mode perintah produksi) menampilkan pratinjau alokasi biaya bersama berbasis BCMath.
 */
export function JointOutputsPanel({
    mode,
    ulid,
}: Readonly<JointOutputsPanelProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const canEdit = can(
        mode === 'bom-version' ? 'bom.edit' : 'production_order.edit',
    );
    const endpoint =
        mode === 'bom-version'
            ? `/api/manufacturing-outputs/bom-versions/${ulid}`
            : `/api/manufacturing-outputs/production-orders/${ulid}`;
    const queryKey = ['manufacturing-outputs', mode, ulid] as const;

    const [dialogOpen, setDialogOpen] = useState(false);
    const [editableRows, setEditableRows] = useState<EditableOutputRow[]>([]);
    const [dialogError, setDialogError] = useState<string | null>(null);
    const [preview, setPreview] = useState<PreviewResult | null>(null);
    const [previewError, setPreviewError] = useState<string | null>(null);

    const outputsQuery = useQuery<JointOutputRow[]>({
        queryKey,
        enabled: canEdit && ulid !== '',
        retry: false,
        queryFn: async () => {
            const response = await axiosInstance.get(endpoint);

            return (response.data?.data ?? []) as JointOutputRow[];
        },
    });

    const outputs = outputsQuery.data ?? EMPTY_OUTPUTS;
    const productIds = [...new Set(outputs.map((output) => output.product_id))];

    const productQueries = useQueries({
        queries: productIds.map((productId) => ({
            queryKey: ['manufacturing-outputs', 'product', productId],
            enabled: canEdit && productId > 0,
            retry: false,
            staleTime: 5 * 60 * 1000,
            queryFn: async (): Promise<ProductOption | null> => {
                try {
                    const response = await axiosInstance.get('/api/products', {
                        params: { id: productId, per_page: 1 },
                    });
                    const rows = (response.data?.data ?? []) as ProductOption[];

                    return rows.find((row) => row.id === productId) ?? null;
                } catch {
                    return null;
                }
            },
        })),
    });

    const productById = new Map<number, ProductOption>();
    productIds.forEach((productId, index) => {
        const product = productQueries[index]?.data;

        if (product) {
            productById.set(productId, product);
        }
    });

    const productOptionsQuery = useQuery<ProductOption[]>({
        queryKey: ['manufacturing-outputs', 'product-options'],
        enabled: canEdit && dialogOpen,
        retry: false,
        staleTime: 5 * 60 * 1000,
        queryFn: async () => {
            try {
                const response = await axiosInstance.get('/api/products', {
                    params: { per_page: 100 },
                });

                return (response.data?.data ?? []) as ProductOption[];
            } catch {
                return EMPTY_PRODUCTS;
            }
        },
    });

    const mergedProducts = new Map<number, ProductOption>(productById);

    for (const product of productOptionsQuery.data ?? EMPTY_PRODUCTS) {
        if (!mergedProducts.has(product.id)) {
            mergedProducts.set(product.id, product);
        }
    }

    const productOptions = [...mergedProducts.values()].sort((a, b) =>
        `${a.code} ${a.name}`.localeCompare(`${b.code} ${b.name}`),
    );

    const productLabel = (productId: number): string => {
        const product = productById.get(productId);

        if (product) {
            return `${product.code} - ${product.name}`;
        }

        return t('manufacturing_outputs.ui.product_fallback', {
            id: String(productId),
        });
    };

    const saveMutation = useMutation({
        mutationFn: async (rows: EditableOutputRow[]) => {
            await axiosInstance.put(endpoint, buildPayload(rows, mode));
        },
        onSuccess: async () => {
            setDialogError(null);
            setPreview(null);
            setPreviewError(null);
            await queryClient.invalidateQueries({ queryKey });
            toast.success(t('manufacturing_outputs.ui.toast.saved'));
            setDialogOpen(false);
        },
        onError: (error) => {
            setDialogError(parseApiError(error).message);
        },
    });

    const previewMutation = useMutation<PreviewResult, unknown, void>({
        mutationFn: async () => {
            const response = await axiosInstance.post(
                `${endpoint}/preview-allocation`,
                {},
            );

            return response.data as PreviewResult;
        },
        onSuccess: (result) => {
            setPreviewError(null);
            setPreview(result);
        },
        onError: (error) => {
            setPreview(null);
            setPreviewError(parseApiError(error).message);
        },
    });

    if (!canEdit) {
        return null;
    }

    const openManageDialog = () => {
        setEditableRows(
            outputs.length > 0
                ? outputs.map(toEditableRow)
                : [emptyEditableRow()],
        );
        setDialogError(null);
        setDialogOpen(true);
    };

    const updateRow = (key: string, patch: Partial<EditableOutputRow>) => {
        setEditableRows((rows) =>
            rows.map((row) => (row.key === key ? { ...row, ...patch } : row)),
        );
    };

    const removeRow = (key: string) => {
        setEditableRows((rows) => rows.filter((row) => row.key !== key));
    };

    const handleSave = () => {
        const error = validateRows(editableRows, mode, t);

        if (error !== null) {
            setDialogError(error);

            return;
        }

        setDialogError(null);
        saveMutation.mutate(editableRows);
    };

    const outputsError = outputsQuery.isError
        ? parseApiError(outputsQuery.error).message
        : null;

    return (
        <Card className="min-w-0 gap-3 py-3" data-testid="joint-outputs-panel">
            <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-2 space-y-0 px-4">
                <div className="min-w-0 space-y-1">
                    <CardTitle className="text-sm font-semibold">
                        {t('manufacturing_outputs.ui.title')}
                    </CardTitle>
                    <p className="text-xs text-muted-foreground">
                        {t('manufacturing_outputs.ui.description')}
                    </p>
                </div>
                <div className="flex flex-wrap gap-2">
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        className="max-sm:h-11"
                        data-testid="joint-outputs-manage-button"
                        onClick={openManageDialog}
                    >
                        {t('manufacturing_outputs.ui.manage')}
                    </Button>
                    {mode === 'production-order' ? (
                        <Button
                            type="button"
                            size="sm"
                            className="max-sm:h-11"
                            data-testid="joint-outputs-preview-button"
                            disabled={
                                previewMutation.isPending ||
                                outputs.length === 0
                            }
                            onClick={() => previewMutation.mutate()}
                        >
                            {t('manufacturing_outputs.ui.preview')}
                        </Button>
                    ) : null}
                </div>
            </CardHeader>
            <CardContent className="min-w-0 space-y-3 px-4">
                {outputsQuery.isLoading ? (
                    <Skeleton className="h-16 w-full" />
                ) : null}
                {outputsError !== null ? (
                    <Alert
                        variant="destructive"
                        role="alert"
                        data-testid="joint-outputs-error"
                    >
                        <AlertDescription>{outputsError}</AlertDescription>
                    </Alert>
                ) : null}
                {!outputsQuery.isLoading &&
                outputsError === null &&
                outputs.length === 0 ? (
                    <p
                        className="text-sm text-muted-foreground"
                        data-testid="joint-outputs-empty"
                    >
                        {t('manufacturing_outputs.ui.empty')}
                    </p>
                ) : null}
                {outputs.length > 0 ? (
                    <Table data-testid="joint-outputs-table" edgeFade={false}>
                        <TableHeader>
                            <TableRow>
                                <TableHead>
                                    {t('manufacturing_outputs.ui.product')}
                                </TableHead>
                                <TableHead>
                                    {t('manufacturing_outputs.ui.role')}
                                </TableHead>
                                <TableHead>
                                    {t(
                                        'manufacturing_outputs.ui.allocation_method',
                                    )}
                                </TableHead>
                                {mode === 'bom-version' ? (
                                    <TableHead className="text-right">
                                        {t(
                                            'manufacturing_outputs.ui.yield_qty',
                                        )}
                                    </TableHead>
                                ) : (
                                    <>
                                        <TableHead className="text-right">
                                            {t(
                                                'manufacturing_outputs.ui.planned_qty',
                                            )}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {t(
                                                'manufacturing_outputs.ui.actual_good_qty',
                                            )}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {t(
                                                'manufacturing_outputs.ui.scrap_qty',
                                            )}
                                        </TableHead>
                                    </>
                                )}
                                <TableHead className="text-right">
                                    {t(
                                        'manufacturing_outputs.ui.estimated_selling_price',
                                    )}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t(
                                        'manufacturing_outputs.ui.separable_further_cost',
                                    )}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t(
                                        'manufacturing_outputs.ui.allocated_total_cost',
                                    )}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t(
                                        'manufacturing_outputs.ui.allocated_unit_cost',
                                    )}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {outputs.map((output) => (
                                <TableRow
                                    key={output.ulid}
                                    data-testid="joint-outputs-row"
                                    data-role={output.output_role}
                                >
                                    <TableCell className="max-w-56 min-w-0">
                                        <div className="truncate font-medium">
                                            {productLabel(output.product_id)}
                                        </div>
                                        {mode === 'production-order' &&
                                        output.lot_code ? (
                                            <div className="truncate text-xs text-muted-foreground">
                                                {output.lot_code}
                                            </div>
                                        ) : null}
                                    </TableCell>
                                    <TableCell>
                                        <Badge
                                            variant={
                                                ROLE_VARIANT[output.output_role]
                                            }
                                        >
                                            {t(
                                                `manufacturing_outputs.ui.role.${output.output_role}`,
                                            )}
                                        </Badge>
                                    </TableCell>
                                    <TableCell>
                                        <div>
                                            {t(
                                                `manufacturing_outputs.ui.method.${output.allocation_method}`,
                                            )}
                                        </div>
                                        {output.allocation_method ===
                                            'fixed_percent' &&
                                        output.allocation_percent !== null ? (
                                            <div className="text-xs text-muted-foreground tabular-nums">
                                                {formatPercent(
                                                    output.allocation_percent,
                                                )}
                                            </div>
                                        ) : null}
                                    </TableCell>
                                    {mode === 'bom-version' ? (
                                        <TableCell className="text-right tabular-nums">
                                            {formatQuantity(
                                                output.yield_quantity,
                                            )}
                                        </TableCell>
                                    ) : (
                                        <>
                                            <TableCell className="text-right tabular-nums">
                                                {formatQuantity(
                                                    output.planned_qty,
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {formatQuantity(
                                                    output.actual_good_qty,
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {formatQuantity(
                                                    output.scrap_qty,
                                                )}
                                            </TableCell>
                                        </>
                                    )}
                                    <TableCell className="text-right tabular-nums">
                                        {formatMoney(
                                            output.estimated_selling_price,
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {formatMoney(
                                            output.separable_further_cost,
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {mode === 'production-order'
                                            ? formatMoney(
                                                  output.allocated_total_cost,
                                              )
                                            : '-'}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {mode === 'production-order'
                                            ? formatUnitCost(
                                                  output.allocated_unit_cost,
                                              )
                                            : '-'}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                ) : null}
                {previewError !== null ? (
                    <Alert
                        variant="destructive"
                        role="alert"
                        data-testid="joint-outputs-preview-error"
                    >
                        <AlertDescription>{previewError}</AlertDescription>
                    </Alert>
                ) : null}
                {preview !== null ? (
                    <section
                        className="min-w-0 space-y-2"
                        data-testid="joint-outputs-preview"
                    >
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h3 className="text-sm font-semibold">
                                {t('manufacturing_outputs.ui.preview.title')}
                            </h3>
                            <div className="text-sm">
                                <span className="text-muted-foreground">
                                    {t(
                                        'manufacturing_outputs.ui.preview.total_joint_pool',
                                    )}
                                    :{' '}
                                </span>
                                <span
                                    className="font-medium tabular-nums"
                                    data-testid="joint-outputs-total-pool"
                                >
                                    {formatMoney(preview.total_joint_pool)}
                                </span>
                            </div>
                        </div>
                        <Table
                            data-testid="joint-outputs-preview-table"
                            edgeFade={false}
                        >
                            <TableHeader>
                                <TableRow>
                                    <TableHead>
                                        {t('manufacturing_outputs.ui.product')}
                                    </TableHead>
                                    <TableHead>
                                        {t('manufacturing_outputs.ui.role')}
                                    </TableHead>
                                    <TableHead>
                                        {t(
                                            'manufacturing_outputs.ui.allocation_method',
                                        )}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t(
                                            'manufacturing_outputs.ui.actual_good_qty',
                                        )}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t(
                                            'manufacturing_outputs.ui.preview.by_product_credit',
                                        )}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t(
                                            'manufacturing_outputs.ui.allocated_total_cost',
                                        )}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t(
                                            'manufacturing_outputs.ui.allocated_unit_cost',
                                        )}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {preview.data.map((row, index) => {
                                    const output = outputs.find(
                                        (item) =>
                                            String(item.id) === String(row.key),
                                    );
                                    const product = output
                                        ? productById.get(output.product_id)
                                        : undefined;
                                    const label = product
                                        ? `${product.code} - ${product.name}`
                                        : output
                                          ? t(
                                                'manufacturing_outputs.ui.product_fallback',
                                                {
                                                    id: String(
                                                        output.product_id,
                                                    ),
                                                },
                                            )
                                          : `#${row.key}`;

                                    return (
                                        <TableRow
                                            key={`${row.key}-${index}`}
                                            data-testid="joint-outputs-preview-row"
                                        >
                                            <TableCell className="max-w-56 min-w-0">
                                                <div className="truncate font-medium">
                                                    {label}
                                                </div>
                                            </TableCell>
                                            <TableCell>
                                                <Badge
                                                    variant={
                                                        ROLE_VARIANT[
                                                            row.output_role
                                                        ]
                                                    }
                                                >
                                                    {t(
                                                        `manufacturing_outputs.ui.role.${row.output_role}`,
                                                    )}
                                                </Badge>
                                            </TableCell>
                                            <TableCell>
                                                {t(
                                                    `manufacturing_outputs.ui.method.${row.allocation_method}`,
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {formatQuantity(
                                                    row.actual_good_qty,
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {formatMoney(
                                                    row.by_product_credit,
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {formatMoney(
                                                    row.allocated_total_cost,
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {formatUnitCost(
                                                    row.allocated_unit_cost,
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    );
                                })}
                            </TableBody>
                        </Table>
                    </section>
                ) : null}
            </CardContent>

            <Dialog
                open={dialogOpen}
                onOpenChange={(open) => {
                    setDialogOpen(open);
                    if (!open) {
                        setDialogError(null);
                    }
                }}
            >
                <DialogContent
                    mobileFullscreen
                    className="sm:max-w-3xl"
                    data-testid="joint-outputs-dialog"
                >
                    <DialogHeader>
                        <DialogTitle>
                            {t('manufacturing_outputs.ui.dialog.title')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('manufacturing_outputs.ui.dialog.description')}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="max-h-[60vh] min-h-0 space-y-3 overflow-y-auto pr-1 max-sm:max-h-[70dvh]">
                        {dialogError !== null ? (
                            <Alert
                                variant="destructive"
                                role="alert"
                                data-testid="joint-outputs-dialog-error"
                            >
                                <AlertDescription>
                                    {dialogError}
                                </AlertDescription>
                            </Alert>
                        ) : null}
                        {editableRows.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {t('manufacturing_outputs.ui.dialog.empty')}
                            </p>
                        ) : null}
                        {editableRows.map((row, index) => (
                            <div
                                key={row.key}
                                className="min-w-0 space-y-3 rounded-md border p-3"
                                data-testid="joint-output-row"
                            >
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <span className="text-xs font-medium text-muted-foreground">
                                        {t(
                                            'manufacturing_outputs.ui.dialog.row',
                                            { number: String(index + 1) },
                                        )}
                                    </span>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        className="max-sm:h-11"
                                        onClick={() => removeRow(row.key)}
                                    >
                                        {t(
                                            'manufacturing_outputs.ui.dialog.remove_row',
                                        )}
                                    </Button>
                                </div>
                                <div className="grid min-w-0 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                    <div className="min-w-0 space-y-1">
                                        <Label htmlFor={`${row.key}-product`}>
                                            {t(
                                                'manufacturing_outputs.ui.product',
                                            )}
                                        </Label>
                                        <Select
                                            value={row.product_id}
                                            onValueChange={(value) =>
                                                updateRow(row.key, {
                                                    product_id: value,
                                                })
                                            }
                                        >
                                            <SelectTrigger
                                                id={`${row.key}-product`}
                                                aria-label={t(
                                                    'manufacturing_outputs.ui.product',
                                                )}
                                                className="w-full min-w-0"
                                            >
                                                <SelectValue
                                                    placeholder={t(
                                                        'manufacturing_outputs.ui.dialog.product_placeholder',
                                                    )}
                                                />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {productOptions.map(
                                                    (product) => (
                                                        <SelectItem
                                                            key={product.id}
                                                            value={String(
                                                                product.id,
                                                            )}
                                                        >
                                                            {`${product.code} - ${product.name}`}
                                                        </SelectItem>
                                                    ),
                                                )}
                                            </SelectContent>
                                        </Select>
                                        {productOptions.length === 0 &&
                                        !productOptionsQuery.isLoading ? (
                                            <p className="text-xs text-muted-foreground">
                                                {t(
                                                    'manufacturing_outputs.ui.dialog.no_products',
                                                )}
                                            </p>
                                        ) : null}
                                    </div>
                                    <div className="min-w-0 space-y-1">
                                        <Label htmlFor={`${row.key}-role`}>
                                            {t('manufacturing_outputs.ui.role')}
                                        </Label>
                                        <Select
                                            value={row.output_role}
                                            onValueChange={(value) =>
                                                updateRow(row.key, {
                                                    output_role:
                                                        value as OutputRole,
                                                })
                                            }
                                        >
                                            <SelectTrigger
                                                id={`${row.key}-role`}
                                                aria-label={t(
                                                    'manufacturing_outputs.ui.role',
                                                )}
                                                className="w-full min-w-0"
                                            >
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {ROLES.map((role) => (
                                                    <SelectItem
                                                        key={role}
                                                        value={role}
                                                    >
                                                        {t(
                                                            `manufacturing_outputs.ui.role.${role}`,
                                                        )}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </div>
                                    <div className="min-w-0 space-y-1">
                                        <Label htmlFor={`${row.key}-method`}>
                                            {t(
                                                'manufacturing_outputs.ui.allocation_method',
                                            )}
                                        </Label>
                                        <Select
                                            value={row.allocation_method}
                                            onValueChange={(value) =>
                                                updateRow(row.key, {
                                                    allocation_method:
                                                        value as AllocationMethod,
                                                })
                                            }
                                        >
                                            <SelectTrigger
                                                id={`${row.key}-method`}
                                                aria-label={t(
                                                    'manufacturing_outputs.ui.allocation_method',
                                                )}
                                                className="w-full min-w-0"
                                            >
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {METHODS.map((method) => (
                                                    <SelectItem
                                                        key={method}
                                                        value={method}
                                                    >
                                                        {t(
                                                            `manufacturing_outputs.ui.method.${method}`,
                                                        )}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </div>
                                    {mode === 'bom-version' ? (
                                        <DecimalField
                                            id={`${row.key}-yield`}
                                            label={t(
                                                'manufacturing_outputs.ui.yield_qty',
                                            )}
                                            value={row.yield_quantity}
                                            onChange={(value) =>
                                                updateRow(row.key, {
                                                    yield_quantity: value,
                                                })
                                            }
                                        />
                                    ) : (
                                        <>
                                            <DecimalField
                                                id={`${row.key}-planned`}
                                                label={t(
                                                    'manufacturing_outputs.ui.planned_qty',
                                                )}
                                                value={row.planned_qty}
                                                onChange={(value) =>
                                                    updateRow(row.key, {
                                                        planned_qty: value,
                                                    })
                                                }
                                            />
                                            <DecimalField
                                                id={`${row.key}-actual`}
                                                label={t(
                                                    'manufacturing_outputs.ui.actual_good_qty',
                                                )}
                                                value={row.actual_good_qty}
                                                onChange={(value) =>
                                                    updateRow(row.key, {
                                                        actual_good_qty: value,
                                                    })
                                                }
                                            />
                                            <DecimalField
                                                id={`${row.key}-scrap`}
                                                label={t(
                                                    'manufacturing_outputs.ui.scrap_qty',
                                                )}
                                                value={row.scrap_qty}
                                                onChange={(value) =>
                                                    updateRow(row.key, {
                                                        scrap_qty: value,
                                                    })
                                                }
                                            />
                                        </>
                                    )}
                                    {row.allocation_method ===
                                    'fixed_percent' ? (
                                        <DecimalField
                                            id={`${row.key}-percent`}
                                            label={t(
                                                'manufacturing_outputs.ui.allocation_percent',
                                            )}
                                            value={row.allocation_percent}
                                            onChange={(value) =>
                                                updateRow(row.key, {
                                                    allocation_percent: value,
                                                })
                                            }
                                        />
                                    ) : null}
                                    {row.allocation_method === 'weight' ? (
                                        <DecimalField
                                            id={`${row.key}-weight`}
                                            label={t(
                                                'manufacturing_outputs.ui.weight_factor',
                                            )}
                                            value={row.physical_weight_factor}
                                            onChange={(value) =>
                                                updateRow(row.key, {
                                                    physical_weight_factor:
                                                        value,
                                                })
                                            }
                                        />
                                    ) : null}
                                    <DecimalField
                                        id={`${row.key}-price`}
                                        label={t(
                                            'manufacturing_outputs.ui.estimated_selling_price',
                                        )}
                                        value={row.estimated_selling_price}
                                        onChange={(value) =>
                                            updateRow(row.key, {
                                                estimated_selling_price: value,
                                            })
                                        }
                                    />
                                    <DecimalField
                                        id={`${row.key}-separable`}
                                        label={t(
                                            'manufacturing_outputs.ui.separable_further_cost',
                                        )}
                                        value={row.separable_further_cost}
                                        onChange={(value) =>
                                            updateRow(row.key, {
                                                separable_further_cost: value,
                                            })
                                        }
                                    />
                                    {mode === 'production-order' ? (
                                        <div className="min-w-0 space-y-1">
                                            <Label htmlFor={`${row.key}-lot`}>
                                                {t(
                                                    'manufacturing_outputs.ui.lot_code',
                                                )}
                                            </Label>
                                            <Input
                                                id={`${row.key}-lot`}
                                                value={row.lot_code}
                                                onChange={(event) =>
                                                    updateRow(row.key, {
                                                        lot_code:
                                                            event.target.value,
                                                    })
                                                }
                                                className="w-full min-w-0"
                                            />
                                        </div>
                                    ) : null}
                                </div>
                            </div>
                        ))}
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            className="max-sm:h-11"
                            data-testid="joint-outputs-add-row-button"
                            onClick={() =>
                                setEditableRows((rows) => [
                                    ...rows,
                                    emptyEditableRow(),
                                ])
                            }
                        >
                            {t('manufacturing_outputs.ui.dialog.add_row')}
                        </Button>
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            className="max-sm:h-11"
                            onClick={() => setDialogOpen(false)}
                        >
                            {t('manufacturing_outputs.ui.dialog.cancel')}
                        </Button>
                        <Button
                            type="button"
                            className="max-sm:h-11"
                            data-testid="joint-outputs-save-button"
                            disabled={
                                saveMutation.isPending ||
                                editableRows.length === 0
                            }
                            onClick={handleSave}
                        >
                            {saveMutation.isPending
                                ? t('manufacturing_outputs.ui.dialog.saving')
                                : t('manufacturing_outputs.ui.dialog.save')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </Card>
    );
}

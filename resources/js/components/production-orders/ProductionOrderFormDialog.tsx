'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { TextareaField } from '@/components/common/TextareaField';
import { Alert, AlertDescription } from '@/components/ui/alert';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { usePermissions } from '@/hooks/usePermissions';
import axiosInstance from '@/lib/axios';
import type {
    ProductionOrderBomOption,
    ProductionOrderItem,
    ProductionOrderProductOption,
} from '@/types/manufacturing-production-order';
import { mapFirstValidationErrors, parseApiError } from '@/utils/errorHandling';
import { todayIso } from '@/utils/treasury-helpers';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { memo, useMemo, useState } from 'react';
import { useFormContext, useWatch } from 'react-hook-form';
import { toast } from 'sonner';
import {
    PRODUCTION_ORDER_API_ENDPOINT,
    PRODUCTION_ORDER_QUERY_KEY,
    productionOrderPath,
    trimDecimal,
} from './production-order-helpers';
import {
    createProductionOrderFormSchema,
    type ProductionOrderFormData,
} from './production-order-schemas';

interface ProductionOrderFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** null = tambah; nilai = ubah order draft. */
    entity: ProductionOrderItem | null;
}

const FINISHED_TYPES = new Set(['finished_good', 'work_in_progress']);
const isFinishedProduct = (item: ProductionOrderProductOption) =>
    FINISHED_TYPES.has(item.type);
const productLabel = (item: ProductionOrderProductOption) =>
    `${item.code} - ${item.name}`;
const warehouseLabel = (item: { code: string; name: string }) =>
    `${item.code} - ${item.name}`;

function getDefaults(
    entity?: ProductionOrderItem | null,
): ProductionOrderFormData {
    return {
        branch_id: entity?.branch_id ? String(entity.branch_id) : '',
        product_id: entity ? String(entity.product_id) : '',
        bom_version_id: entity?.bom_version_id
            ? String(entity.bom_version_id)
            : '',
        quantity: entity ? trimDecimal(entity.quantity) : '1',
        source_warehouse_id: entity?.source_warehouse_id
            ? String(entity.source_warehouse_id)
            : '',
        target_warehouse_id: entity?.target_warehouse_id
            ? String(entity.target_warehouse_id)
            : '',
        sales_order_id: entity?.sales_order_id
            ? String(entity.sales_order_id)
            : '',
        planned_start_date: entity?.planned_start_date ?? todayIso(),
        planned_end_date: entity?.planned_end_date ?? '',
        notes: entity?.notes ?? '',
    };
}

function buildPayload(values: ProductionOrderFormData, isEdit: boolean) {
    const toId = (value: string) => (value === '' ? null : Number(value));

    return {
        ...(isEdit
            ? {}
            : {
                  product_id: Number(values.product_id),
                  ...(values.branch_id
                      ? { branch_id: Number(values.branch_id) }
                      : {}),
              }),
        quantity: values.quantity,
        bom_version_id: toId(values.bom_version_id),
        source_warehouse_id: toId(values.source_warehouse_id),
        target_warehouse_id: toId(values.target_warehouse_id),
        sales_order_id: toId(values.sales_order_id),
        planned_start_date: values.planned_start_date,
        planned_end_date: values.planned_end_date || null,
        notes: values.notes.trim() || null,
    };
}

const AUTO_VERSION = 'auto';

/** Pilih versi BOM aktif milik produk jadi; komponen dan kuantitas dimuat otomatis sebagai pratinjau. */
function BomVersionPicker({
    entity,
}: Readonly<{ entity: ProductionOrderItem | null }>) {
    const { t } = useTranslation();
    const { control, setValue } = useFormContext<ProductionOrderFormData>();
    const productId = useWatch({ control, name: 'product_id' });
    const branchId = useWatch({ control, name: 'branch_id' });
    const versionId = useWatch({ control, name: 'bom_version_id' });

    const {
        data: boms,
        isError,
        error,
    } = useQuery<ProductionOrderBomOption[]>({
        queryKey: ['production-order-form', 'boms', productId, branchId],
        enabled: productId !== '',
        queryFn: async () => {
            // Header BOM non-aktif / milik cabang lain ditolak 422 saat simpan: jangan tampilkan di pemilih.
            const response = await axiosInstance.get('/api/boms', {
                params: {
                    finished_product_id: productId,
                    is_active: 1,
                    per_page: 20,
                    ...(branchId ? { branch_id: branchId } : {}),
                },
            });

            return (response.data?.data ?? []) as ProductionOrderBomOption[];
        },
    });

    const versions = useMemo(
        () =>
            (boms ?? []).flatMap((bom) =>
                bom.versions
                    .filter((version) => version.status === 'active')
                    .map((version) => ({ bom, version })),
            ),
        [boms],
    );
    const selected = versions.find(
        ({ version }) => String(version.id) === versionId,
    );

    return (
        <div className="space-y-2" data-testid="production-order-bom-picker">
            <div className="text-sm leading-none font-medium">
                {t('page.production_orders.form.bom_version')}
            </div>
            {productId === '' ? (
                <p className="text-sm text-muted-foreground">
                    {t('page.production_orders.form.select_product_first')}
                </p>
            ) : (
                <>
                    <Select
                        value={versionId === '' ? AUTO_VERSION : versionId}
                        onValueChange={(next) =>
                            setValue(
                                'bom_version_id',
                                next === AUTO_VERSION ? '' : next,
                                { shouldDirty: true },
                            )
                        }
                    >
                        <SelectTrigger
                            className="w-full min-w-0"
                            aria-label={t(
                                'page.production_orders.form.bom_version',
                            )}
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={AUTO_VERSION}>
                                {t('page.production_orders.form.bom_auto')}
                            </SelectItem>
                            {versions.map(({ bom, version }) => (
                                <SelectItem
                                    key={version.id}
                                    value={String(version.id)}
                                >
                                    {`${bom.code} · v${version.version_number}`}
                                </SelectItem>
                            ))}
                            {entity?.bom_version &&
                            !versions.some(
                                ({ version }) =>
                                    version.id === entity.bom_version?.id,
                            ) ? (
                                <SelectItem
                                    value={String(entity.bom_version.id)}
                                >
                                    {`${entity.bom_version.bom.code} · v${entity.bom_version.version_number}`}
                                </SelectItem>
                            ) : null}
                        </SelectContent>
                    </Select>
                    {isError ? (
                        <Alert
                            variant="destructive"
                            role="alert"
                            data-testid="production-order-bom-error"
                        >
                            <AlertDescription>
                                {t('page.production_orders.error.bom')}{' '}
                                {parseApiError(error).message}
                            </AlertDescription>
                        </Alert>
                    ) : null}
                    {!isError && boms !== undefined && versions.length === 0 ? (
                        <Alert>
                            <AlertDescription>
                                {t('page.production_orders.form.no_active_bom')}
                            </AlertDescription>
                        </Alert>
                    ) : null}
                </>
            )}
            {selected ? (
                <ul
                    className="space-y-1 rounded-md border p-2 text-sm"
                    data-testid="production-order-bom-preview"
                >
                    {selected.version.lines.map((line) => (
                        <li
                            key={line.id}
                            className="flex justify-between gap-2"
                        >
                            <span className="truncate">
                                {line.raw_material.code} -{' '}
                                {line.raw_material.name}
                            </span>
                            <span className="tabular-nums">
                                {trimDecimal(line.quantity)}
                                {line.unit ? ` ${line.unit.name}` : ''}
                            </span>
                        </li>
                    ))}
                </ul>
            ) : null}
        </div>
    );
}

/** Pemilih cabang/produk/gudang yang membersihkan dependensi saat cabang atau produk berubah. */
function OrderFields({
    entity,
    canPickBranch,
}: Readonly<{ entity: ProductionOrderItem | null; canPickBranch: boolean }>) {
    const { control, setValue } = useFormContext<ProductionOrderFormData>();
    const branchId = useWatch({ control, name: 'branch_id' });
    const isEdit = entity !== null;
    const warehouseUrl = branchId
        ? `/api/warehouses?branch_id=${branchId}`
        : '/api/warehouses';

    const clear = (...names: Array<keyof ProductionOrderFormData>) =>
        names.forEach((name) =>
            setValue(name, '', { shouldDirty: true, shouldValidate: false }),
        );

    return (
        <>
            {canPickBranch && !isEdit ? (
                <AsyncSelectField
                    name="branch_id"
                    url="/api/branches"
                    label={{
                        key: 'page.production_orders.column.branch',
                        fallback: 'Branch',
                    }}
                    placeholder={{
                        key: 'page.production_orders.form.select_branch',
                        fallback: 'Select branch',
                    }}
                    onItemSelect={() =>
                        clear(
                            'bom_version_id',
                            'source_warehouse_id',
                            'target_warehouse_id',
                            'sales_order_id',
                        )
                    }
                />
            ) : null}
            <AsyncSelectField<ProductionOrderProductOption>
                name="product_id"
                url="/api/products"
                disabled={isEdit}
                initialLabel={
                    entity
                        ? `${entity.product.code} - ${entity.product.name}`
                        : undefined
                }
                label={{
                    key: 'page.production_orders.column.product',
                    fallback: 'Finished Product',
                }}
                placeholder={{
                    key: 'page.production_orders.form.select_product',
                    fallback: 'Select finished product',
                }}
                labelFn={productLabel}
                filterItems={isFinishedProduct}
                onItemSelect={() => clear('bom_version_id')}
            />
            <BomVersionPicker entity={entity} />
            <div className="grid gap-3 sm:grid-cols-2">
                <AsyncSelectField<{ code: string; name: string }>
                    key={`source-${branchId}`}
                    name="source_warehouse_id"
                    url={warehouseUrl}
                    labelFn={warehouseLabel}
                    initialLabel={
                        entity?.source_warehouse
                            ? warehouseLabel(entity.source_warehouse)
                            : undefined
                    }
                    label={{
                        key: 'page.production_orders.form.source_warehouse',
                        fallback: 'Source Warehouse',
                    }}
                    placeholder={{
                        key: 'page.production_orders.form.select_warehouse',
                        fallback: 'Select warehouse',
                    }}
                />
                <AsyncSelectField<{ code: string; name: string }>
                    key={`target-${branchId}`}
                    name="target_warehouse_id"
                    url={warehouseUrl}
                    labelFn={warehouseLabel}
                    initialLabel={
                        entity?.target_warehouse
                            ? warehouseLabel(entity.target_warehouse)
                            : undefined
                    }
                    label={{
                        key: 'page.production_orders.form.target_warehouse',
                        fallback: 'Target Warehouse',
                    }}
                    placeholder={{
                        key: 'page.production_orders.form.select_warehouse',
                        fallback: 'Select warehouse',
                    }}
                />
            </div>
            <AsyncSelectField<{ order_number: string }>
                key={`sales-order-${branchId}`}
                name="sales_order_id"
                url={
                    branchId
                        ? `/api/sales-orders?branch_id=${branchId}`
                        : '/api/sales-orders'
                }
                labelFn={(item) => item.order_number}
                initialLabel={entity?.sales_order?.order_number}
                label={{
                    key: 'page.production_orders.form.sales_order',
                    fallback: 'Sales Order (optional)',
                }}
                placeholder={{
                    key: 'page.production_orders.form.select_sales_order',
                    fallback: 'No sales order',
                }}
            />
        </>
    );
}

function ProductionOrderFormInner({
    open,
    onOpenChange,
    entity,
}: Readonly<ProductionOrderFormDialogProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const [saving, setSaving] = useState(false);
    const [apiError, setApiError] = useState<string | null>(null);

    const isEdit = entity !== null;
    // Pengguna lintas cabang wajib memilih cabang; pengguna ber-cabang memakai cabangnya sendiri.
    const canPickBranch = can('view_all_branches');
    const schema = useMemo(
        () => createProductionOrderFormSchema(isEdit, canPickBranch),
        [isEdit, canPickBranch],
    );
    const form = useEntityForm<ProductionOrderFormData, ProductionOrderItem>({
        schema,
        getDefaults,
        entity,
    });

    const handleSave = async (values: ProductionOrderFormData) => {
        setSaving(true);
        setApiError(null);
        const payload = buildPayload(values, isEdit);

        try {
            await (entity
                ? axiosInstance.put(productionOrderPath(entity), payload)
                : axiosInstance.post(PRODUCTION_ORDER_API_ENDPOINT, payload));
            await queryClient.invalidateQueries({
                queryKey: PRODUCTION_ORDER_QUERY_KEY,
            });
            toast.success(
                t(
                    isEdit
                        ? 'page.production_orders.toast.updated'
                        : 'page.production_orders.toast.created',
                ),
            );
            onOpenChange(false);
        } catch (error: unknown) {
            setApiError(parseApiError(error).message);
            for (const [field, message] of Object.entries(
                mapFirstValidationErrors(error),
            )) {
                form.setError(field as keyof ProductionOrderFormData, {
                    message,
                });
            }
        } finally {
            setSaving(false);
        }
    };

    return (
        <EntityForm
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={t(
                isEdit
                    ? 'page.production_orders.form.edit_title'
                    : 'page.production_orders.form.add_title',
            )}
            submitLabel={t(isEdit ? 'common.update' : 'common.create')}
            isLoading={saving}
            onSubmit={handleSave}
            className="sm:max-w-[760px]"
        >
            {apiError ? (
                <Alert
                    variant="destructive"
                    role="alert"
                    data-testid="production-order-form-error"
                >
                    <AlertDescription>{apiError}</AlertDescription>
                </Alert>
            ) : null}

            <OrderFields entity={entity} canPickBranch={canPickBranch} />

            <div className="grid gap-3 sm:grid-cols-3">
                <InputField
                    name="quantity"
                    inputMode="decimal"
                    label={{
                        key: 'page.production_orders.column.quantity',
                        fallback: 'Quantity',
                    }}
                />
                <DatePickerField
                    name="planned_start_date"
                    label={{
                        key: 'page.production_orders.column.planned_start',
                        fallback: 'Planned Start',
                    }}
                />
                <DatePickerField
                    name="planned_end_date"
                    label={{
                        key: 'page.production_orders.form.planned_end',
                        fallback: 'Planned End',
                    }}
                />
            </div>
            <TextareaField
                name="notes"
                label={{
                    key: 'page.production_orders.form.notes',
                    fallback: 'Notes',
                }}
            />
        </EntityForm>
    );
}

/** Dialog tambah/ubah perintah produksi; dipasang ulang tiap dibuka agar state dan galat inline bersih. */
export const ProductionOrderFormDialog = memo<ProductionOrderFormDialogProps>(
    function ProductionOrderFormDialog(props) {
        return (
            <ProductionOrderFormInner
                key={props.open ? (props.entity?.ulid ?? 'create') : 'closed'}
                {...props}
            />
        );
    },
);

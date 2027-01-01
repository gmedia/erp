'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { memo, useMemo } from 'react';
import { useFieldArray, useForm, type Resolver } from 'react-hook-form';

import { BudgetCommitmentBanner } from '@/components/budgets/BudgetCommitmentBanner';
import { buildPurchaseOrderBudgetLines } from '@/components/budgets/budget-control-helpers';
import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import {
    EntityFormItemActionButtons,
    EntityFormItemActionsCell,
    EntityFormItemSectionHeader,
    StackedItemField,
} from '@/components/common/EntityFormItemTable';
import { InputField } from '@/components/common/InputField';
import {
    ItemTableHeader,
    type ItemTableColumn,
} from '@/components/common/ItemTableHeader';
import { NotesTextareaField } from '@/components/common/NotesTextareaField';
import SelectField from '@/components/common/SelectField';
import { TextareaField } from '@/components/common/TextareaField';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Table, TableBody, TableCell, TableRow } from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityFormItemDialog } from '@/hooks/useEntityFormItemDialog';
import { useResetFormOnDefaultValues } from '@/hooks/useResetFormOnDefaultValues';
import {
    type PurchaseOrder,
    type PurchaseOrderFormData,
} from '@/types/purchase-order';
import { toDateInputValue } from '@/utils/date-format';
import {
    formatItemReference,
    omitItemDisplayLabels,
} from '@/utils/entity-form-item';
import { FORMAT_LOCALE } from '@/utils/formatters';
import {
    formatCurrencyByRegionalSettings,
    formatNumberByRegionalSettings,
    getRegionalNumberFormatSettings,
} from '@/utils/number-format';
import { purchaseOrderFormSchema } from '@/utils/schemas';
import { PurchaseOrderItemFormDialog } from './PurchaseOrderItemFormDialog';

interface PurchaseOrderFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    purchaseOrder?: PurchaseOrder | null;
    item?: PurchaseOrder | null;
    entity?: PurchaseOrder | null;
    onSubmit: (data: PurchaseOrderFormData) => void;
    isLoading?: boolean;
}

const PURCHASE_ORDER_ITEM_COLUMNS: readonly ItemTableColumn[] = [
    { key: 'item_product', fallback: 'Product', className: 'w-[220px]' },
    { key: 'item_unit', fallback: 'Unit', className: 'w-[140px]' },
    { key: 'item_quantity', fallback: 'Qty', className: 'w-[120px]' },
    { key: 'item_unit_price', fallback: 'Unit Price', className: 'w-[140px]' },
    { key: 'item_discount', fallback: 'Disc %', className: 'w-[130px]' },
    { key: 'item_tax', fallback: 'Tax %', className: 'w-[130px]' },
    { key: 'item_notes', fallback: 'Notes' },
    {
        key: 'item_action',
        fallback: 'Action',
        className: 'w-[120px] text-right',
    },
];

const createEmptyPurchaseOrderItem =
    (): PurchaseOrderFormData['items'][number] => ({
        purchase_request_item_id: '',
        product_id: '',
        product_label: '',
        unit_id: '',
        unit_label: '',
        quantity: 1,
        unit_price: 0,
        discount_percent: 0,
        tax_percent: 0,
        tax_rule_id: '',
        tax_rule_label: '',
        notes: '',
    });

const getPurchaseOrderFormDefaults = (
    purchaseOrder?: PurchaseOrder | null,
): PurchaseOrderFormData => {
    if (!purchaseOrder) {
        return {
            po_number: '',
            supplier_id: '',
            warehouse_id: '',
            order_date: toDateInputValue(new Date()),
            expected_delivery_date: null,
            payment_terms: '',
            currency: getRegionalNumberFormatSettings().currency,
            status: 'draft',
            notes: '',
            shipping_address: '',
            items: [],
        };
    }

    return {
        po_number: purchaseOrder.po_number || '',
        supplier_id: purchaseOrder.supplier?.id
            ? String(purchaseOrder.supplier.id)
            : '',
        warehouse_id: purchaseOrder.warehouse?.id
            ? String(purchaseOrder.warehouse.id)
            : '',
        order_date: purchaseOrder.order_date
            ? toDateInputValue(purchaseOrder.order_date)
            : toDateInputValue(new Date()),
        expected_delivery_date: purchaseOrder.expected_delivery_date
            ? toDateInputValue(purchaseOrder.expected_delivery_date)
            : null,
        payment_terms: purchaseOrder.payment_terms || '',
        currency:
            purchaseOrder.currency ||
            getRegionalNumberFormatSettings().currency,
        status: purchaseOrder.status,
        notes: purchaseOrder.notes || '',
        shipping_address: purchaseOrder.shipping_address || '',
        items: (purchaseOrder.items || []).length
            ? (purchaseOrder.items || []).map((it) => ({
                  purchase_request_item_id: it.purchase_request_item_id
                      ? String(it.purchase_request_item_id)
                      : '',
                  product_id: it.product?.id ? String(it.product.id) : '',
                  product_label: it.product?.name || '',
                  unit_id: it.unit?.id ? String(it.unit.id) : '',
                  unit_label: it.unit?.name || '',
                  quantity: Number(it.quantity || 0),
                  unit_price: Number(it.unit_price || 0),
                  discount_percent: Number(it.discount_percent || 0),
                  tax_percent: Number(it.tax_percent || 0),
                  tax_rule_id: it.tax_rule_id ? String(it.tax_rule_id) : '',
                  tax_rule_label: it.tax_rule
                      ? `${it.tax_rule.code} - ${it.tax_rule.name}`
                      : '',
                  notes: it.notes || '',
              }))
            : [],
    };
};

export const PurchaseOrderForm = memo<PurchaseOrderFormProps>(
    function PurchaseOrderForm({
        open,
        onOpenChange,
        purchaseOrder,
        item,
        entity,
        onSubmit,
        isLoading = false,
    }) {
        const activePurchaseOrder = purchaseOrder || item || entity;
        // Header dan item terkunci sejak pending_approval/confirmed (sejalan dengan validasi backend).
        const isLocked = Boolean(
            activePurchaseOrder && activePurchaseOrder.status !== 'draft',
        );
        const { t } = useTranslation();
        const fl = (key: string, fallback: string) => {
            const translated = t(`form_fields.purchase_orders.${key}`);
            return translated === `form_fields.purchase_orders.${key}`
                ? fallback
                : translated;
        };
        const defaultValues = useMemo(
            () => getPurchaseOrderFormDefaults(activePurchaseOrder),
            [activePurchaseOrder],
        );

        const form = useForm<
            PurchaseOrderFormData,
            unknown,
            PurchaseOrderFormData
        >({
            resolver: zodResolver(purchaseOrderFormSchema) as Resolver<
                PurchaseOrderFormData,
                unknown,
                PurchaseOrderFormData
            >,
            defaultValues,
        });

        const { fields, append, remove, update } = useFieldArray({
            control: form.control,
            name: 'items',
        });
        const watchedItems = form.watch('items');
        const watchedOrderDate = form.watch('order_date');
        const selectedCurrency = form.watch('currency');
        const budgetCheckLines = useMemo(
            () => buildPurchaseOrderBudgetLines(watchedItems ?? []),
            [watchedItems],
        );
        const tr = (key: string, fallback: string) => {
            const translated = t(key);
            return translated === key ? fallback : translated;
        };
        const itemTotals = useMemo(() => {
            const rows = watchedItems ?? [];
            let subtotal = 0;
            let discount = 0;
            let tax = 0;

            for (const row of rows) {
                const base =
                    Number(row.quantity ?? 0) * Number(row.unit_price ?? 0);
                const rowDiscount =
                    base * (Number(row.discount_percent ?? 0) / 100);
                subtotal += base;
                discount += rowDiscount;
                tax +=
                    (base - rowDiscount) * (Number(row.tax_percent ?? 0) / 100);
            }

            return {
                subtotal,
                discount,
                tax,
                grandTotal: subtotal - discount + tax,
            };
        }, [watchedItems]);
        const formatAmount = (value: number) =>
            formatCurrencyByRegionalSettings(value, {
                locale: FORMAT_LOCALE,
                currency: selectedCurrency || undefined,
                minimumFractionDigits: 0,
                maximumFractionDigits: 2,
            });
        const emptyKey = 'common.no_items_added';
        const translatedEmpty = t(emptyKey);
        const emptyText =
            translatedEmpty === emptyKey
                ? 'No items added yet.'
                : translatedEmpty;
        const {
            isItemDialogOpen,
            item: selectedItem,
            handleCreateNewItem,
            handleEditItem,
            handleItemDialogOpenChange,
            handleSaveItem,
        } = useEntityFormItemDialog({
            items: watchedItems,
            appendItem: append,
            updateItem: update,
        });

        const handleSubmit = (data: PurchaseOrderFormData) => {
            onSubmit({
                ...data,
                items: data.items.map(omitItemDisplayLabels),
            });
        };

        useResetFormOnDefaultValues(form, defaultValues);

        return (
            <EntityForm<PurchaseOrderFormData>
                form={form}
                open={open}
                onOpenChange={onOpenChange}
                title={
                    activePurchaseOrder
                        ? fl('edit_title', 'Edit Purchase Order')
                        : fl('add_title', 'Add New Purchase Order')
                }
                onSubmit={handleSubmit}
                isLoading={isLoading}
                submitDisabled={isLocked}
                className="sm:max-w-[1100px]"
            >
                {isLocked && (
                    <Alert>
                        <AlertDescription>
                            {t('approval.form_locked')}
                        </AlertDescription>
                    </Alert>
                )}
                <BudgetCommitmentBanner
                    enabled={open && !isLocked}
                    date={watchedOrderDate}
                    excludePurchaseOrderId={activePurchaseOrder?.id ?? null}
                    lines={budgetCheckLines}
                />
                <fieldset disabled={isLocked} className="contents">
                    <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <InputField
                            name="po_number"
                            label={fl('po_number', 'PO Number')}
                            placeholder={fl(
                                'po_number_placeholder',
                                'Auto-generated if empty',
                            )}
                        />

                        <SelectField
                            name="status"
                            label={fl('status', 'Status')}
                            hint="purchasing.po_status"
                            options={[
                                {
                                    value: 'draft',
                                    label: fl('status_draft', 'Draft'),
                                },
                                {
                                    value: 'pending_approval',
                                    label: fl(
                                        'status_pending_approval',
                                        'Pending Approval',
                                    ),
                                },
                                ...(purchaseOrder?.status === 'confirmed'
                                    ? [
                                          {
                                              value: 'confirmed',
                                              label: fl(
                                                  'status_confirmed',
                                                  'Confirmed',
                                              ),
                                          },
                                      ]
                                    : []),
                                ...(purchaseOrder?.status === 'rejected'
                                    ? [
                                          {
                                              value: 'rejected',
                                              label: fl(
                                                  'status_rejected',
                                                  'Rejected',
                                              ),
                                          },
                                      ]
                                    : []),
                                {
                                    value: 'partially_received',
                                    label: fl(
                                        'status_partially_received',
                                        'Partially Received',
                                    ),
                                },
                                {
                                    value: 'fully_received',
                                    label: fl(
                                        'status_fully_received',
                                        'Fully Received',
                                    ),
                                },
                                {
                                    value: 'cancelled',
                                    label: fl('status_cancelled', 'Cancelled'),
                                },
                                {
                                    value: 'closed',
                                    label: fl('status_closed', 'Closed'),
                                },
                            ]}
                            placeholder={fl(
                                'status_placeholder',
                                'Select status',
                            )}
                        />

                        <AsyncSelectField
                            name="supplier_id"
                            label={fl('supplier', 'Supplier')}
                            url="/api/suppliers"
                            placeholder={fl(
                                'supplier_placeholder',
                                'Select supplier',
                            )}
                        />

                        <AsyncSelectField
                            name="warehouse_id"
                            label={fl('warehouse', 'Warehouse')}
                            url="/api/warehouses"
                            placeholder={fl(
                                'warehouse_placeholder',
                                'Select warehouse',
                            )}
                        />

                        <DatePickerField
                            name="order_date"
                            label={fl('order_date', 'Order Date')}
                        />
                        <DatePickerField
                            name="expected_delivery_date"
                            label={fl(
                                'expected_delivery_date',
                                'Expected Delivery Date',
                            )}
                        />

                        <InputField
                            name="payment_terms"
                            label={fl('payment_terms', 'Payment Terms')}
                            placeholder={fl(
                                'payment_terms_placeholder',
                                'Net 30',
                            )}
                        />

                        <div className="md:col-span-2">
                            <TextareaField
                                name="shipping_address"
                                label={fl(
                                    'shipping_address',
                                    'Shipping Address',
                                )}
                                placeholder={fl(
                                    'shipping_address_placeholder',
                                    'Shipping address',
                                )}
                                rows={2}
                            />
                        </div>

                        <NotesTextareaField
                            label={fl('notes', 'Notes')}
                            placeholder={fl('notes_placeholder', 'Notes')}
                        />
                    </div>

                    <div className="mt-2 space-y-3 border-t pt-4">
                        <EntityFormItemSectionHeader
                            onAddItem={handleCreateNewItem}
                            title={tr('column.items', 'Items')}
                        />

                        {fields.length === 0 ? (
                            <p
                                data-slot="purchase-order-items-empty"
                                className="rounded-md border px-3 py-6 text-center text-sm text-muted-foreground"
                            >
                                {emptyText}
                            </p>
                        ) : (
                            <>
                                <ul
                                    data-slot="purchase-order-items-stacked"
                                    className="space-y-2 sm:hidden"
                                >
                                    {fields.map((field, index) => {
                                        const purchaseOrderItem =
                                            watchedItems?.[index] ??
                                            createEmptyPurchaseOrderItem();
                                        const lineTotal =
                                            Number(
                                                purchaseOrderItem.quantity ?? 0,
                                            ) *
                                            Number(
                                                purchaseOrderItem.unit_price ??
                                                    0,
                                            ) *
                                            (1 -
                                                Number(
                                                    purchaseOrderItem.discount_percent ??
                                                        0,
                                                ) /
                                                    100) *
                                            (1 +
                                                Number(
                                                    purchaseOrderItem.tax_percent ??
                                                        0,
                                                ) /
                                                    100);

                                        return (
                                            <li
                                                key={field.id}
                                                data-slot="purchase-order-item-card"
                                                className="rounded-md border p-3"
                                            >
                                                <div className="flex items-start justify-between gap-3">
                                                    <div className="min-w-0 text-sm font-semibold break-words">
                                                        {formatItemReference(
                                                            purchaseOrderItem.product_label,
                                                            purchaseOrderItem.product_id,
                                                        )}
                                                    </div>
                                                    <div className="shrink-0 text-right text-sm font-medium">
                                                        {formatAmount(
                                                            lineTotal,
                                                        )}
                                                    </div>
                                                </div>
                                                <dl className="mt-2 space-y-1">
                                                    <StackedItemField
                                                        label={fl(
                                                            'item_product',
                                                            'Product',
                                                        )}
                                                    >
                                                        {formatItemReference(
                                                            purchaseOrderItem.product_label,
                                                            purchaseOrderItem.product_id,
                                                        )}
                                                    </StackedItemField>
                                                    <StackedItemField
                                                        label={fl(
                                                            'item_unit',
                                                            'Unit',
                                                        )}
                                                    >
                                                        {formatItemReference(
                                                            purchaseOrderItem.unit_label,
                                                            purchaseOrderItem.unit_id,
                                                        )}
                                                    </StackedItemField>
                                                    <StackedItemField
                                                        label={fl(
                                                            'item_quantity',
                                                            'Qty',
                                                        )}
                                                    >
                                                        {formatNumberByRegionalSettings(
                                                            purchaseOrderItem.quantity ??
                                                                0,
                                                            {
                                                                locale: FORMAT_LOCALE,
                                                                minimumFractionDigits: 0,
                                                                maximumFractionDigits: 2,
                                                            },
                                                        )}
                                                    </StackedItemField>
                                                    <StackedItemField
                                                        label={fl(
                                                            'item_unit_price',
                                                            'Unit Price',
                                                        )}
                                                    >
                                                        {formatAmount(
                                                            Number(
                                                                purchaseOrderItem.unit_price ??
                                                                    0,
                                                            ),
                                                        )}
                                                    </StackedItemField>
                                                    <StackedItemField
                                                        label={fl(
                                                            'item_discount',
                                                            'Disc %',
                                                        )}
                                                    >
                                                        {formatNumberByRegionalSettings(
                                                            purchaseOrderItem.discount_percent ??
                                                                0,
                                                            {
                                                                locale: FORMAT_LOCALE,
                                                                minimumFractionDigits: 0,
                                                                maximumFractionDigits: 2,
                                                            },
                                                        )}
                                                        %
                                                    </StackedItemField>
                                                    <StackedItemField
                                                        label={fl(
                                                            'item_tax',
                                                            'Tax %',
                                                        )}
                                                    >
                                                        {formatNumberByRegionalSettings(
                                                            purchaseOrderItem.tax_percent ??
                                                                0,
                                                            {
                                                                locale: FORMAT_LOCALE,
                                                                minimumFractionDigits: 0,
                                                                maximumFractionDigits: 2,
                                                            },
                                                        )}
                                                        %
                                                        {purchaseOrderItem.tax_rule_label
                                                            ? ` (${purchaseOrderItem.tax_rule_label})`
                                                            : ''}
                                                    </StackedItemField>
                                                    <StackedItemField
                                                        label={fl(
                                                            'item_notes',
                                                            'Notes',
                                                        )}
                                                    >
                                                        {purchaseOrderItem.notes ||
                                                            '-'}
                                                    </StackedItemField>
                                                </dl>
                                                <div className="mt-2 flex justify-end">
                                                    <EntityFormItemActionButtons
                                                        index={index}
                                                        onEdit={handleEditItem}
                                                        onRemove={remove}
                                                    />
                                                </div>
                                            </li>
                                        );
                                    })}
                                </ul>

                                <div
                                    data-slot="purchase-order-items-total"
                                    className="space-y-1 rounded-md border bg-muted/30 p-3 text-sm sm:hidden"
                                >
                                    <div className="flex items-center justify-between gap-3">
                                        <span className="text-muted-foreground">
                                            {tr('column.subtotal', 'Subtotal')}
                                        </span>
                                        <span>
                                            {formatAmount(itemTotals.subtotal)}
                                        </span>
                                    </div>
                                    <div className="flex items-center justify-between gap-3">
                                        <span className="text-muted-foreground">
                                            {tr(
                                                'column.discount_amount',
                                                'Discount Amount',
                                            )}
                                        </span>
                                        <span>
                                            {formatAmount(itemTotals.discount)}
                                        </span>
                                    </div>
                                    <div className="flex items-center justify-between gap-3">
                                        <span className="text-muted-foreground">
                                            {tr(
                                                'column.tax_amount',
                                                'Tax Amount',
                                            )}
                                        </span>
                                        <span>
                                            {formatAmount(itemTotals.tax)}
                                        </span>
                                    </div>
                                    <div className="flex items-center justify-between gap-3 font-semibold">
                                        <span>
                                            {tr(
                                                'column.grand_total',
                                                'Grand Total',
                                            )}
                                        </span>
                                        <span>
                                            {formatAmount(
                                                itemTotals.grandTotal,
                                            )}
                                        </span>
                                    </div>
                                </div>

                                <div className="hidden rounded-md border sm:block">
                                    <Table>
                                        <ItemTableHeader
                                            columns={
                                                PURCHASE_ORDER_ITEM_COLUMNS
                                            }
                                            translate={fl}
                                        />
                                        <TableBody>
                                            {fields.map((field, index) => {
                                                const purchaseOrderItem =
                                                    watchedItems?.[index] ??
                                                    createEmptyPurchaseOrderItem();

                                                return (
                                                    <TableRow key={field.id}>
                                                        <TableCell>
                                                            {formatItemReference(
                                                                purchaseOrderItem.product_label,
                                                                purchaseOrderItem.product_id,
                                                            )}
                                                        </TableCell>
                                                        <TableCell>
                                                            {formatItemReference(
                                                                purchaseOrderItem.unit_label,
                                                                purchaseOrderItem.unit_id,
                                                            )}
                                                        </TableCell>
                                                        <TableCell>
                                                            {formatNumberByRegionalSettings(
                                                                purchaseOrderItem.quantity ??
                                                                    0,
                                                                {
                                                                    locale: FORMAT_LOCALE,
                                                                    minimumFractionDigits: 0,
                                                                    maximumFractionDigits: 2,
                                                                },
                                                            )}
                                                        </TableCell>
                                                        <TableCell>
                                                            {formatCurrencyByRegionalSettings(
                                                                purchaseOrderItem.unit_price ??
                                                                    0,
                                                                {
                                                                    locale: FORMAT_LOCALE,
                                                                    currency:
                                                                        selectedCurrency ||
                                                                        undefined,
                                                                    minimumFractionDigits: 0,
                                                                    maximumFractionDigits: 2,
                                                                },
                                                            )}
                                                        </TableCell>
                                                        <TableCell>
                                                            {formatNumberByRegionalSettings(
                                                                purchaseOrderItem.discount_percent ??
                                                                    0,
                                                                {
                                                                    locale: FORMAT_LOCALE,
                                                                    minimumFractionDigits: 0,
                                                                    maximumFractionDigits: 2,
                                                                },
                                                            )}
                                                        </TableCell>
                                                        <TableCell>
                                                            <div>
                                                                {formatNumberByRegionalSettings(
                                                                    purchaseOrderItem.tax_percent ??
                                                                        0,
                                                                    {
                                                                        locale: FORMAT_LOCALE,
                                                                        minimumFractionDigits: 0,
                                                                        maximumFractionDigits: 2,
                                                                    },
                                                                )}
                                                            </div>
                                                            {purchaseOrderItem.tax_rule_label && (
                                                                <div className="text-xs text-muted-foreground">
                                                                    {
                                                                        purchaseOrderItem.tax_rule_label
                                                                    }
                                                                </div>
                                                            )}
                                                        </TableCell>
                                                        <TableCell>
                                                            {purchaseOrderItem.notes ||
                                                                '-'}
                                                        </TableCell>
                                                        <EntityFormItemActionsCell
                                                            index={index}
                                                            onEdit={
                                                                handleEditItem
                                                            }
                                                            onRemove={remove}
                                                        />
                                                    </TableRow>
                                                );
                                            })}
                                        </TableBody>
                                    </Table>
                                </div>
                            </>
                        )}
                    </div>
                </fieldset>

                <PurchaseOrderItemFormDialog
                    open={isItemDialogOpen}
                    onOpenChange={handleItemDialogOpenChange}
                    item={selectedItem}
                    onSave={handleSaveItem}
                />
            </EntityForm>
        );
    },
);

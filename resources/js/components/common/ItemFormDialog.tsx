'use client';

import { type ReactNode } from 'react';
import {
    type FieldValues,
    type Path,
    type PathValue,
    type UseFormReturn,
} from 'react-hook-form';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { TextareaField } from '@/components/common/TextareaField';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Form } from '@/components/ui/form';
import { useTranslation } from '@/contexts/i18n-context';
import { formatNumberByRegionalSettings } from '@/utils/number-format';

interface ItemFormDialogShellProps<TFormValues extends FieldValues> {
    readonly open: boolean;
    readonly onOpenChange: (open: boolean) => void;
    readonly item: TFormValues | null;
    readonly form: UseFormReturn<TFormValues>;
    readonly onSave: (data: TFormValues) => void;
    readonly itemDescription: string;
    readonly children: ReactNode;
    readonly titleLabel?: string;
    readonly actionLabel?: string;
}

interface ItemEntitySelectFieldProps<TFormValues extends FieldValues> {
    readonly form: UseFormReturn<TFormValues>;
    readonly open: boolean;
    readonly name: Path<TFormValues>;
    readonly labelName: Path<TFormValues>;
    readonly label: string;
    readonly url: string;
    readonly placeholder: string;
    readonly initialId?: string;
    readonly initialLabel?: string;
    readonly disabled?: boolean;
    readonly labelFn?: (item: ItemEntityOption) => string;
    readonly onSelect?: (item: ItemEntityOption) => void;
}

interface ItemEntityOption {
    name?: string;
    unit?: { id: number | string | null; name?: string | null } | null;
    conversion_factor?: string;
}

/**
 * Satuan yang ditawarkan setelah produk dipilih: `any` semua satuan, `product` satuan stok beserta satuan
 * tambahannya, `stock` hanya satuan stok (dokumen yang jumlahnya langsung masuk ke stok).
 */
type ItemUnitScope = 'any' | 'product' | 'stock';

interface ItemProductUnitFieldsProps<TFormValues extends FieldValues> {
    readonly form: UseFormReturn<TFormValues>;
    readonly open: boolean;
    readonly productInitialId?: string;
    readonly productInitialLabel?: string;
    readonly unitInitialId?: string;
    readonly unitInitialLabel?: string;
    readonly disabled?: boolean;
    readonly unitScope?: ItemUnitScope;
}

interface ItemNotesFieldProps {
    readonly name?: string;
    readonly label?: string;
    readonly placeholder?: string;
    readonly rows?: number;
}

function buildAsyncFieldKey(
    fieldName: string,
    initialId: string | undefined,
    open: boolean,
) {
    return `${fieldName}-${initialId || 'new'}-${open ? 'open' : 'closed'}`;
}

export function ItemFormDialogShell<TFormValues extends FieldValues>({
    open,
    onOpenChange,
    item,
    form,
    onSave,
    itemDescription,
    children,
    titleLabel = 'Item',
    actionLabel = 'Item',
}: Readonly<ItemFormDialogShellProps<TFormValues>>) {
    const { t } = useTranslation();
    const fl = (key: string, fallback: string) => {
        const translated = t(`item_dialog.${key}`);
        return translated === `item_dialog.${key}` ? fallback : translated;
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent mobileFullscreen className="sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>
                        {item
                            ? `${fl('edit', 'Edit')} ${titleLabel}`
                            : `${fl('add', 'Add')} ${titleLabel}`}
                    </DialogTitle>
                    <DialogDescription className="sr-only">
                        {item
                            ? `${fl('edit', 'Edit')} ${itemDescription}.`
                            : `${fl('add', 'Add')} ${itemDescription}.`}
                    </DialogDescription>
                </DialogHeader>

                <Form {...form}>
                    <form
                        onSubmit={(event) => {
                            event.stopPropagation();
                            void form.handleSubmit(onSave)(event);
                        }}
                        className="space-y-4"
                    >
                        {children}

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => onOpenChange(false)}
                            >
                                {fl('cancel', 'Cancel')}
                            </Button>
                            <Button type="submit">
                                {item
                                    ? `${fl('update', 'Update')} ${actionLabel}`
                                    : `${fl('save', 'Save')} ${actionLabel}`}
                            </Button>
                        </DialogFooter>
                    </form>
                </Form>
            </DialogContent>
        </Dialog>
    );
}

export function ItemProductSelectField<TFormValues extends FieldValues>({
    form,
    open,
    name,
    labelName,
    label,
    url,
    placeholder,
    initialId,
    initialLabel,
    disabled = false,
    labelFn,
    onSelect,
}: Readonly<ItemEntitySelectFieldProps<TFormValues>>) {
    return (
        <AsyncSelectField<ItemEntityOption>
            key={buildAsyncFieldKey(String(name), initialId, open)}
            name={String(name)}
            label={label}
            url={url}
            placeholder={placeholder}
            initialLabel={initialLabel}
            disabled={disabled}
            {...(labelFn ? { labelFn } : {})}
            onItemSelect={(item) => {
                form.setValue(
                    labelName,
                    (item?.name || '') as PathValue<
                        TFormValues,
                        typeof labelName
                    >,
                    {
                        shouldDirty: true,
                    },
                );
                onSelect?.(item);
            }}
        />
    );
}

export function ItemUnitSelectField<TFormValues extends FieldValues>(
    props: Readonly<ItemEntitySelectFieldProps<TFormValues>>,
) {
    return <ItemProductSelectField {...props} />;
}

const ITEM_ACCOUNT_URL = '/api/accounts?is_active=1&has_children=0';

interface ItemAccountOption {
    id: number | string;
    code: string;
    name: string;
}

interface ItemAccountSelectFieldProps<TFormValues extends FieldValues> {
    readonly form: UseFormReturn<TFormValues>;
    readonly open: boolean;
    readonly name: Path<TFormValues>;
    readonly labelName: Path<TFormValues>;
    readonly initialId?: string;
    readonly initialLabel?: string;
    readonly disabled?: boolean;
}

export function ItemAccountSelectField<TFormValues extends FieldValues>({
    form,
    open,
    name,
    labelName,
    initialId,
    initialLabel,
    disabled = false,
}: Readonly<ItemAccountSelectFieldProps<TFormValues>>) {
    const { t } = useTranslation();

    return (
        <AsyncSelectField<ItemAccountOption>
            key={buildAsyncFieldKey(String(name), initialId, open)}
            name={String(name)}
            label={t('itemForm.account')}
            url={ITEM_ACCOUNT_URL}
            placeholder={t('itemForm.account_placeholder')}
            labelFn={(account) => `${account.code} - ${account.name}`}
            valueFn={(account) => String(account.id)}
            initialLabel={initialLabel}
            disabled={disabled}
            onItemSelect={(account) => {
                form.setValue(
                    labelName,
                    (account?.name || '') as PathValue<
                        TFormValues,
                        typeof labelName
                    >,
                    { shouldDirty: true },
                );
            }}
        />
    );
}

export function ItemProductUnitFields<TFormValues extends FieldValues>({
    form,
    open,
    productInitialId,
    productInitialLabel,
    unitInitialId,
    unitInitialLabel,
    disabled = false,
    unitScope = 'any',
}: Readonly<ItemProductUnitFieldsProps<TFormValues>>) {
    const { t } = useTranslation();
    const productId = String(
        form.watch('product_id' as Path<TFormValues>) ?? '',
    );
    const scoped = unitScope !== 'any' && productId !== '';
    const productChanged = scoped && productId !== (productInitialId ?? '');

    const applyStockUnit = (product: ItemEntityOption) => {
        const values: Record<string, string> = {
            unit_id: String(product.unit?.id ?? ''),
            unit_label: product.unit?.name ?? '',
        };

        for (const [field, value] of Object.entries(values)) {
            form.setValue(
                field as Path<TFormValues>,
                value as PathValue<TFormValues, Path<TFormValues>>,
                { shouldDirty: true, shouldValidate: value !== '' },
            );
        }
    };

    return (
        <>
            <ItemProductSelectField
                form={form}
                open={open}
                name={'product_id' as Path<TFormValues>}
                labelName={'product_label' as Path<TFormValues>}
                label="Product"
                url="/api/products"
                placeholder="Select product"
                initialId={productInitialId}
                initialLabel={productInitialLabel}
                disabled={disabled}
                onSelect={unitScope === 'any' ? undefined : applyStockUnit}
            />
            <ItemUnitSelectField
                key={scoped ? `unit-of-product-${productId}` : 'unit'}
                form={form}
                open={open}
                name={'unit_id' as Path<TFormValues>}
                labelName={'unit_label' as Path<TFormValues>}
                label="Unit"
                url={
                    scoped
                        ? `/api/units?product_id=${productId}${unitScope === 'stock' ? '&stock_unit_only=1' : ''}`
                        : '/api/units'
                }
                placeholder="Select unit"
                initialId={unitInitialId}
                initialLabel={
                    productChanged
                        ? String(
                              form.getValues(
                                  'unit_label' as Path<TFormValues>,
                              ) ?? '',
                          )
                        : unitInitialLabel
                }
                disabled={disabled}
                labelFn={(unit) => {
                    const factor = Number(unit.conversion_factor ?? 1);

                    return factor === 1
                        ? (unit.name ?? '')
                        : t('products.unit_contents', {
                              unit: unit.name ?? '',
                              factor: formatNumberByRegionalSettings(factor, {
                                  minimumFractionDigits: 0,
                                  maximumFractionDigits: 4,
                              }),
                          });
                }}
            />
        </>
    );
}

export function ItemNotesField({
    name = 'notes',
    label = 'Notes',
    placeholder = 'Item notes',
    rows = 3,
}: Readonly<ItemNotesFieldProps>) {
    return (
        <TextareaField
            name={name}
            label={label}
            placeholder={placeholder}
            rows={rows}
        />
    );
}

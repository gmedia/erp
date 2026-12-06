'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import {
    FormControl,
    FormField,
    FormItem,
    FormLabel,
} from '@/components/ui/form';
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { toDateInputValue } from '@/utils/date-format';
import {
    productPriceFormSchema,
    type ProductPriceFormData,
} from '@/utils/schemas';
import { type ProductPrice } from './ProductPriceColumns';

interface ProductPriceFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: ProductPrice | null;
    onSubmit: (data: ProductPriceFormData) => void;
    isLoading?: boolean;
}

const getDefaults = (entity?: ProductPrice | null): ProductPriceFormData => ({
    product_id: entity?.product ? String(entity.product.id) : '',
    customer_category_id: entity?.customer_category
        ? String(entity.customer_category.id)
        : '',
    branch_id: entity?.branch ? String(entity.branch.id) : '',
    price: entity?.price ?? '',
    min_qty: entity?.min_qty ?? '1',
    priority: entity ? String(entity.priority) : '0',
    effective_from: entity
        ? toDateInputValue(entity.effective_from)
        : toDateInputValue(new Date()),
    effective_until: entity?.effective_until
        ? toDateInputValue(entity.effective_until)
        : null,
    is_tax_inclusive: entity?.is_tax_inclusive ?? false,
    is_active: entity?.is_active ?? true,
});

/**
 * Dialog harga produk V2. Mata uang dikunci IDR (read-only) pada Fase 1.
 */
export function ProductPriceFormDialog({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<ProductPriceFormDialogProps>) {
    const { t } = useTranslation();
    const tf = (key: string, fallback: string) => {
        const translated = t(`form_fields.product_prices.${key}`);
        return translated === `form_fields.product_prices.${key}`
            ? fallback
            : translated;
    };
    const form = useEntityForm<ProductPriceFormData, ProductPrice>({
        schema: productPriceFormSchema,
        getDefaults,
        entity,
    });

    return (
        <EntityForm
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={
                entity
                    ? tf('edit_title', 'Edit Product Price')
                    : tf('add_title', 'Add New Product Price')
            }
            onSubmit={onSubmit}
            isLoading={isLoading}
            className="sm:max-w-[640px]"
        >
            <AsyncSelectField
                name="product_id"
                label={{
                    key: 'form_fields.product_prices.product',
                    fallback: 'Product',
                }}
                url="/api/products"
                placeholder={{
                    key: 'form_fields.product_prices.product_placeholder',
                    fallback: 'Select product',
                }}
            />
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <AsyncSelectField
                    name="customer_category_id"
                    label={{
                        key: 'form_fields.product_prices.category',
                        fallback: 'Customer Category',
                    }}
                    url="/api/customer-categories"
                    placeholder={{
                        key: 'form_fields.product_prices.all_categories',
                        fallback: 'All categories',
                    }}
                />
                <AsyncSelectField
                    name="branch_id"
                    label={{
                        key: 'form_fields.product_prices.branch',
                        fallback: 'Branch',
                    }}
                    url="/api/branches"
                    placeholder={{
                        key: 'form_fields.product_prices.all_branches',
                        fallback: 'All branches',
                    }}
                />
            </div>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <InputField
                    name="price"
                    type="number"
                    label={{
                        key: 'form_fields.product_prices.price',
                        fallback: 'Price',
                    }}
                />
                <InputField
                    name="min_qty"
                    type="number"
                    label={{
                        key: 'form_fields.product_prices.min_qty',
                        fallback: 'Min. Quantity',
                    }}
                />
            </div>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <DatePickerField
                    name="effective_from"
                    label={{
                        key: 'form_fields.product_prices.effective_from',
                        fallback: 'Effective From',
                    }}
                />
                <DatePickerField
                    name="effective_until"
                    label={{
                        key: 'form_fields.product_prices.effective_until',
                        fallback: 'Effective Until',
                    }}
                />
            </div>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <InputField
                    name="priority"
                    type="number"
                    label={{
                        key: 'form_fields.product_prices.priority',
                        fallback: 'Priority',
                    }}
                />
                <div className="flex items-center rounded-md border p-3">
                    <span className="text-sm">
                        {tf('currency_locked', 'Currency: IDR (locked)')}
                    </span>
                </div>
            </div>
            <FormField
                name="is_tax_inclusive"
                render={({ field }) => (
                    <FormItem className="flex items-center justify-between gap-3 rounded-md border p-3">
                        <FormLabel>
                            {tf('is_tax_inclusive', 'Price includes tax')}
                        </FormLabel>
                        <FormControl>
                            <Switch
                                checked={field.value}
                                onCheckedChange={field.onChange}
                            />
                        </FormControl>
                    </FormItem>
                )}
            />
            <FormField
                name="is_active"
                render={({ field }) => (
                    <FormItem className="flex items-center justify-between gap-3 rounded-md border p-3">
                        <FormLabel>{tf('is_active', 'Active')}</FormLabel>
                        <FormControl>
                            <Switch
                                checked={field.value}
                                onCheckedChange={field.onChange}
                            />
                        </FormControl>
                    </FormItem>
                )}
            />
        </EntityForm>
    );
}

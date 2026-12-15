'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useMemo } from 'react';
import { useForm } from 'react-hook-form';
import * as z from 'zod';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { InputField } from '@/components/common/InputField';
import { SwitchField } from '@/components/common/SwitchField';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Form } from '@/components/ui/form';
import { useTranslation } from '@/contexts/i18n-context';

import {
    namedOptionValue,
    productOptionLabel,
    type MarketplaceProductMapping,
} from './marketplace-helpers';

const mappingFormSchema = z.object({
    product_id: z.string().min(1),
    external_product_id: z.string().trim().min(1).max(255),
    external_sku: z.string().max(255),
    is_active: z.boolean(),
});

export type MarketplaceProductMappingFormValues = z.infer<
    typeof mappingFormSchema
>;

function getDefaults(
    entity?: MarketplaceProductMapping | null,
): MarketplaceProductMappingFormValues {
    return {
        product_id: entity?.product_id ? String(entity.product_id) : '',
        external_product_id: entity?.external_product_id ?? '',
        external_sku: entity?.external_sku ?? '',
        is_active: entity?.is_active ?? true,
    };
}

export function toMarketplaceProductMappingPayload(
    values: MarketplaceProductMappingFormValues,
): Record<string, unknown> {
    return {
        product_id: Number(values.product_id),
        external_product_id: values.external_product_id.trim(),
        external_sku: values.external_sku.trim() || null,
        is_active: values.is_active,
    };
}

type MarketplaceProductMappingFormDialogProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: MarketplaceProductMapping | null;
    isLoading?: boolean;
    onSubmit: (values: MarketplaceProductMappingFormValues) => void;
};

export function MarketplaceProductMappingFormDialog({
    open,
    onOpenChange,
    entity,
    isLoading = false,
    onSubmit,
}: Readonly<MarketplaceProductMappingFormDialogProps>) {
    const { t } = useTranslation();
    const defaults = useMemo(() => getDefaults(entity), [entity]);
    const form = useForm<MarketplaceProductMappingFormValues>({
        resolver: zodResolver(mappingFormSchema),
        defaultValues: defaults,
    });

    useEffect(() => {
        if (open) {
            form.reset(defaults);
        }
    }, [defaults, form, open]);

    const isCreate = !entity;
    const initialProductLabel = entity?.product
        ? productOptionLabel({
              id: entity.product.id,
              name: entity.product.name,
              code: entity.product.code,
          })
        : undefined;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-[560px]">
                <DialogHeader>
                    <DialogTitle>
                        {isCreate
                            ? t(
                                  'page.marketplace_connections.mapping_add_title',
                              )
                            : t(
                                  'page.marketplace_connections.mapping_edit_title',
                              )}
                    </DialogTitle>
                </DialogHeader>
                <Form {...form}>
                    <form
                        className="grid gap-3 sm:grid-cols-2"
                        onSubmit={form.handleSubmit(onSubmit)}
                    >
                        <AsyncSelectField
                            name="product_id"
                            className="sm:col-span-2"
                            label={{
                                key: 'page.marketplace_connections.mapping_form_product',
                                fallback: 'Product',
                            }}
                            url="/api/products"
                            initialLabel={initialProductLabel}
                            labelFn={productOptionLabel}
                            valueFn={namedOptionValue}
                        />
                        <InputField
                            name="external_product_id"
                            label={{
                                key: 'page.marketplace_connections.mapping_form_external_product_id',
                                fallback: 'External Product ID',
                            }}
                        />
                        <InputField
                            name="external_sku"
                            label={{
                                key: 'page.marketplace_connections.mapping_form_external_sku',
                                fallback: 'External SKU',
                            }}
                        />
                        <SwitchField
                            name="is_active"
                            className="flex items-center justify-between gap-3 rounded-md border p-3 sm:col-span-2"
                            label={{
                                key: 'page.marketplace_connections.mapping_form_active',
                                fallback: 'Active',
                            }}
                        />
                        <DialogFooter className="sm:col-span-2">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => onOpenChange(false)}
                            >
                                {t('common.cancel')}
                            </Button>
                            <Button type="submit" disabled={isLoading}>
                                {t('common.save')}
                            </Button>
                        </DialogFooter>
                    </form>
                </Form>
            </DialogContent>
        </Dialog>
    );
}

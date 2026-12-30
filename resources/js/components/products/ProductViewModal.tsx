'use client';

import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { ViewField } from '@/components/common/ViewField';
import { ViewModalItemsTable } from '@/components/common/ViewModalItemsTable';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { ProductVariantButton } from '@/components/products/ProductVariantContext';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import { useProductDetail } from '@/hooks/useProductVariants';
import { Product } from '@/types/entity';
import { type ProductVariantCombination } from '@/types/product';
import { formatRupiah } from '@/utils/formatters';
import { memo } from 'react';

interface ProductViewModalProps {
    open: boolean;
    onClose: () => void;
    item: Product | null;
}

const combinationText = (combination: ProductVariantCombination) =>
    combination.map((row) => `${row.option}: ${row.value}`).join(', ');

export const ProductViewModal = memo<ProductViewModalProps>(
    function ProductViewModal({ open, onClose, item: listItem }) {
        const { t } = useTranslation();
        const { data: detail } = useProductDetail(open ? listItem : null);
        const item = detail ?? listItem;
        if (!item) return null;

        return (
            <ViewModalShell
                open={open}
                onClose={onClose}
                title="View Product/Service"
                description={t('common.view_details')}
                contentClassName="p-0 sm:max-w-[600px]"
                headerClassName="shrink-0 p-6 pb-2"
                footerClassName="shrink-0 p-6 pt-2"
                footer={<ProductVariantButton product={item} />}
            >
                <div className="min-h-0 flex-1 overflow-y-auto px-6">
                    <div className="grid grid-cols-1 gap-x-6 gap-y-4 py-4 md:grid-cols-2">
                        <div className="space-y-4 border-b pb-4 md:col-span-2">
                            <h3 className="text-sm font-semibold tracking-wider text-muted-foreground uppercase">
                                General Information
                            </h3>
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <ViewField label="Code" value={item.code} />
                                <ViewField label="Name" value={item.name} />
                                <div className="col-span-2">
                                    <ViewField
                                        label="Description"
                                        value={item.description}
                                    />
                                </div>
                                <ViewField
                                    label="Category"
                                    value={item.category.name}
                                />
                                <ViewField
                                    label="Unit"
                                    value={`${item.unit.name} (${item.unit.symbol || '-'})`}
                                />
                                {(item.unit_conversions?.length ?? 0) > 0 && (
                                    <ViewField
                                        label={t('products.unit_conversions')}
                                        value={item.unit_conversions
                                            ?.map(
                                                (row) =>
                                                    `1 ${row.unit_name} = ${Number(row.factor)} ${item.unit.name}`,
                                            )
                                            .join(', ')}
                                    />
                                )}
                                {(item.variant_combination?.length ?? 0) >
                                    0 && (
                                    <ViewField
                                        label={t(
                                            'products.variant_combination',
                                        )}
                                        value={combinationText(
                                            item.variant_combination ?? [],
                                        )}
                                    />
                                )}
                                <ViewField
                                    label="Branch"
                                    value={item.branch?.name || '-'}
                                />
                                <ViewField
                                    label="Type"
                                    value={
                                        <Badge variant="outline">
                                            {item.type}
                                        </Badge>
                                    }
                                />
                            </div>
                        </div>

                        {(item.variants?.length ?? 0) > 0 && (
                            <div
                                data-testid="product-variants"
                                className="border-b pb-4 md:col-span-2"
                            >
                                <ViewModalItemsTable
                                    title={t('products.variants')}
                                    items={item.variants}
                                    getRowKey={(variant) => variant.ulid}
                                    minWidthClassName="min-w-[420px]"
                                    columns={[
                                        {
                                            key: 'name',
                                            header: t('column.name'),
                                            render: (variant) => (
                                                <>
                                                    <div>{variant.name}</div>
                                                    <div className="text-xs font-normal text-muted-foreground">
                                                        {combinationText(
                                                            variant.combination,
                                                        )}
                                                    </div>
                                                </>
                                            ),
                                        },
                                        {
                                            key: 'code',
                                            header: t('column.code'),
                                            render: (variant) => variant.code,
                                        },
                                        {
                                            key: 'status',
                                            header: t('column.status'),
                                            render: (variant) => (
                                                <StatusBadgeLabel
                                                    status={variant.status}
                                                />
                                            ),
                                        },
                                    ]}
                                />
                            </div>
                        )}

                        <div className="space-y-4 border-b pb-4 md:col-span-2">
                            <h3 className="text-sm font-semibold tracking-wider text-muted-foreground uppercase">
                                Pricing
                            </h3>
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <ViewField
                                    label="Cost"
                                    value={formatRupiah(item.cost)}
                                />
                                <ViewField
                                    label="Selling Price"
                                    value={formatRupiah(item.selling_price)}
                                />
                            </div>
                        </div>

                        <div className="space-y-4 border-b pb-4 md:col-span-2">
                            <h3 className="text-sm font-semibold tracking-wider text-muted-foreground uppercase">
                                Configuration
                            </h3>
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <ViewField
                                    label="Billing Model"
                                    value={
                                        <Badge variant="secondary">
                                            {item.billing_model}
                                        </Badge>
                                    }
                                />
                            </div>
                        </div>

                        <div className="space-y-4 md:col-span-2">
                            <h3 className="text-sm font-semibold tracking-wider text-muted-foreground uppercase">
                                Status & Notes
                            </h3>
                            <ViewField
                                label="Status"
                                value={
                                    <Badge
                                        variant={
                                            item.status === 'active'
                                                ? 'default'
                                                : 'secondary'
                                        }
                                    >
                                        {item.status}
                                    </Badge>
                                }
                            />
                            <ViewField label="Notes" value={item.notes} />
                        </div>
                    </div>
                </div>
            </ViewModalShell>
        );
    },
);

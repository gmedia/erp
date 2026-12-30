'use client';

import { ProductVariantDialog } from '@/components/products/ProductVariantDialog';
import { Button } from '@/components/ui/button';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { type Product } from '@/types/product';
import { createContext, useContext, useState, type ReactNode } from 'react';

type OpenVariantDialog = (product: Product) => void;

const ProductVariantContext = createContext<OpenVariantDialog | null>(null);

/** Memasang satu dialog varian untuk menu baris dan modal detail di halaman Produk. */
export function ProductVariantProvider({
    children,
}: Readonly<{ children: ReactNode }>) {
    const [product, setProduct] = useState<Product | null>(null);

    return (
        <ProductVariantContext.Provider value={setProduct}>
            {children}
            {product && (
                <ProductVariantDialog
                    key={product.ulid}
                    product={product}
                    onClose={() => setProduct(null)}
                />
            )}
        </ProductVariantContext.Provider>
    );
}

/** `null` bila pengguna tidak boleh membuat varian (butuh izin tambah dan ubah produk). */
function useVariantAction(product: Product) {
    const openDialog = useContext(ProductVariantContext);
    const { can } = usePermissions();
    const { t } = useTranslation();

    if (!openDialog || !can('product.create') || !can('product.edit')) {
        return null;
    }

    return {
        label: t(
            product.variant_group
                ? 'products.variant_add'
                : 'products.variant_manage',
        ),
        open: () => openDialog(product),
    };
}

export function ProductVariantMenuItem({
    product,
}: Readonly<{ product: Product }>) {
    const action = useVariantAction(product);

    return action ? (
        <DropdownMenuItem onClick={action.open}>
            {action.label}
        </DropdownMenuItem>
    ) : null;
}

export function ProductVariantButton({
    product,
}: Readonly<{ product: Product }>) {
    const action = useVariantAction(product);

    return action ? (
        <Button type="button" variant="secondary" onClick={action.open}>
            {action.label}
        </Button>
    ) : null;
}

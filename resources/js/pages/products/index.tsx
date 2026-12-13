'use client';

import { createEntityCrudPage } from '@/components/common/EntityCrudPage';
import { productConfig } from '@/utils/entity-configs/product';

const ProductsPage = createEntityCrudPage(productConfig);

export default function Page() {
    return <ProductsPage />;
}

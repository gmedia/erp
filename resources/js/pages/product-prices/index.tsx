'use client';

import { createEntityCrudPage } from '@/components/common/EntityCrudPage';
import { productPriceConfig } from '@/utils/entity-configs/product-price';

export default createEntityCrudPage(productPriceConfig);

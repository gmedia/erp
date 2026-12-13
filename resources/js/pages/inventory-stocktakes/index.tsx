'use client';

import { createEntityCrudPage } from '@/components/common/EntityCrudPage';
import { inventoryStocktakeConfig } from '@/utils/entity-configs/inventory-stocktake';

export default createEntityCrudPage(inventoryStocktakeConfig);

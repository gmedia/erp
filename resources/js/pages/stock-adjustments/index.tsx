'use client';

import { createEntityCrudPage } from '@/components/common/EntityCrudPage';
import { stockAdjustmentConfig } from '@/utils/entity-configs/stock-adjustment';

export default createEntityCrudPage(stockAdjustmentConfig);

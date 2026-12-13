'use client';

import { createEntityCrudPage } from '@/components/common/EntityCrudPage';
import { purchaseOrderConfig } from '@/utils/entity-configs/purchase-order';

export default createEntityCrudPage(purchaseOrderConfig);

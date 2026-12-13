'use client';

import { createEntityCrudPage } from '@/components/common/EntityCrudPage';
import { salesOrderConfig } from '@/utils/entity-configs/sales-order';

export default createEntityCrudPage(salesOrderConfig);

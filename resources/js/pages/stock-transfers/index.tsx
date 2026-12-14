'use client';

import { createEntityCrudPage } from '@/components/common/EntityCrudPage';
import { stockTransferConfig } from '@/utils/entity-configs/stock-transfer';

export default createEntityCrudPage(stockTransferConfig);

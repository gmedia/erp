'use client';

import { createEntityCrudPage } from '@/components/common/EntityCrudPage';
import { apPaymentConfig } from '@/utils/entity-configs/ap-payment';

export default createEntityCrudPage(apPaymentConfig);

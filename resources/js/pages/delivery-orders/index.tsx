'use client';

import { createEntityCrudPage } from '@/components/common/EntityCrudPage';
import { deliveryOrderConfig } from '@/utils/entity-configs/delivery-order';

export default createEntityCrudPage(deliveryOrderConfig);

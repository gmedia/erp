'use client';

import { createEntityCrudPage } from '@/components/common/EntityCrudPage';
import { SupplierBillOcrToolbarButton } from '@/components/supplier-bills/SupplierBillOcrDialog';
import {
    SupplierBillMatchExceptionsAction,
    SupplierBillThreeWayMatchToolbar,
} from '@/components/supplier-bills/SupplierBillThreeWayMatchDialog';
import { type SupplierBill } from '@/types/supplier-bill';
import { supplierBillConfig } from '@/utils/entity-configs/supplier-bill';

const config = {
    ...supplierBillConfig,
    toolbarActions: (
        <div className="flex shrink-0 items-center gap-1.5">
            <SupplierBillOcrToolbarButton />
            <SupplierBillThreeWayMatchToolbar />
        </div>
    ),
    getExtraActionItems: (item: SupplierBill) => [
        <SupplierBillMatchExceptionsAction
            key="match-exceptions"
            bill={item}
        />,
    ],
};

export default createEntityCrudPage(config);

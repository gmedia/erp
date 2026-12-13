import { stockAdjustmentColumns } from '@/components/stock-adjustments/StockAdjustmentColumns';
import { createStockAdjustmentFilterFields } from '@/components/stock-adjustments/StockAdjustmentFilters';
import { StockAdjustmentForm } from '@/components/stock-adjustments/StockAdjustmentForm';
import { StockAdjustmentViewModal } from '@/components/stock-adjustments/StockAdjustmentViewModal';
import { type StockAdjustment } from '@/types/stock-adjustment';
import { createComplexEntityConfig } from './shared';

export const stockAdjustmentConfig = createComplexEntityConfig<StockAdjustment>(
    {
        entityName: 'Stock Adjustment',
        entityNameKey: 'crud_entity.stock_adjustment',
        entityNamePlural: 'Stock Adjustments',
        description:
            'Record stock corrections with approval and journal posting.',
        apiEndpoint: '/api/stock-adjustments',
        identifierKey: 'ulid',
        exportEndpoint: '/api/stock-adjustments/export',
        queryKey: ['stock-adjustments'],
        titleKey: 'page.stock_adjustments.title',
        descriptionKey: 'page.stock_adjustments.description',
        breadcrumbs: [
            {
                title: 'Stock Adjustments',
                titleKey: 'menu.stock_adjustment',
                href: '/stock-adjustments',
            },
        ],
        initialFilters: {
            search: '',
            warehouse_id: '',
            status: '',
            adjustment_type: '',
        },
        columns: stockAdjustmentColumns,
        filterFields: createStockAdjustmentFilterFields(),
        formComponent: StockAdjustmentForm,
        formType: 'complex',
        entityNameForSearch: 'stock adjustment',
        defaultSorting: [{ id: 'created_at', desc: true }],
        viewModalComponent: StockAdjustmentViewModal,
        getDeleteMessage: (adjustment: { adjustment_number?: string | null }) =>
            `This action cannot be undone. This will cancel stock adjustment ${adjustment.adjustment_number || ''}.`,
        permissionPrefix: 'stock_adjustment',
    },
);

import { stockTransferColumns } from '@/components/stock-transfers/StockTransferColumns';
import { createStockTransferFilterFields } from '@/components/stock-transfers/StockTransferFilters';
import { StockTransferForm } from '@/components/stock-transfers/StockTransferForm';
import { StockTransferViewModal } from '@/components/stock-transfers/StockTransferViewModal';
import { type StockTransfer } from '@/types/stock-transfer';
import { createComplexEntityConfig } from './shared';

export const stockTransferConfig = createComplexEntityConfig<StockTransfer>({
    entityName: 'Stock Transfer',
    entityNameKey: 'crud_entity.stock_transfer',
    entityNamePlural: 'Stock Transfers',
    description:
        'Move stock between warehouses with approval and receipt tracking.',
    apiEndpoint: '/api/stock-transfers',
    identifierKey: 'ulid',
    exportEndpoint: '/api/stock-transfers/export',
    queryKey: ['stock-transfers'],
    titleKey: 'page.stock_transfers.title',
    descriptionKey: 'page.stock_transfers.description',
    breadcrumbs: [
        {
            title: 'Stock Transfers',
            titleKey: 'menu.stock_transfer',
            href: '/stock-transfers',
        },
    ],
    initialFilters: {
        search: '',
        from_warehouse_id: '',
        to_warehouse_id: '',
        status: '',
    },
    columns: stockTransferColumns,
    filterFields: createStockTransferFilterFields(),
    formComponent: StockTransferForm,
    formType: 'complex',
    // Issue #360 keputusan 1: item tidak ada di respons list; Edit memuat detail dulu.
    loadDetailOnEdit: true,
    detailLoadErrorMessage:
        'Failed to load stock transfer details. Please try again.',
    entityNameForSearch: 'stock transfer',
    defaultSorting: [{ id: 'created_at', desc: true }],
    viewModalComponent: StockTransferViewModal,
    getDeleteMessage: (transfer: { transfer_number?: string | null }) =>
        `This action cannot be undone. This will cancel stock transfer ${transfer.transfer_number || ''}.`,
    permissionPrefix: 'stock_transfer',
});

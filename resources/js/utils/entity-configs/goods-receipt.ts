import { goodsReceiptColumns } from '@/components/goods-receipts/GoodsReceiptColumns';
import { createGoodsReceiptFilterFields } from '@/components/goods-receipts/GoodsReceiptFilters';
import { GoodsReceiptForm } from '@/components/goods-receipts/GoodsReceiptForm';
import { GoodsReceiptViewModal } from '@/components/goods-receipts/GoodsReceiptViewModal';
import { resolveDocumentOperation } from '@/lib/offline/operations';
import { type GoodsReceipt } from '@/types/goods-receipt';
import { createComplexEntityConfig } from './shared';

export const goodsReceiptConfig = createComplexEntityConfig<GoodsReceipt>({
    entityName: 'Goods Receipt',
    entityNameKey: 'crud_entity.goods_receipt',
    entityNamePlural: 'Goods Receipts',
    description: 'Record received goods and update warehouse stock.',
    apiEndpoint: '/api/goods-receipts',
    exportEndpoint: '/api/goods-receipts/export',
    queryKey: ['goods-receipts'],
    titleKey: 'page.goods_receipts.title',
    descriptionKey: 'page.goods_receipts.description',
    breadcrumbs: [
        {
            title: 'Goods Receipts',
            titleKey: 'menu.goods_receipt',
            href: '/goods-receipts',
        },
    ],
    initialFilters: {
        search: '',
        purchase_order_id: '',
        warehouse_id: '',
        status: '',
        received_by: '',
        receipt_date_from: '',
        receipt_date_to: '',
    },
    columns: goodsReceiptColumns,
    filterFields: createGoodsReceiptFilterFields(),
    formComponent: GoodsReceiptForm,
    formType: 'complex',
    entityNameForSearch: 'goods receipt',
    viewModalComponent: GoodsReceiptViewModal,
    getDeleteMessage: (goodsReceipt: { gr_number?: string | null }) =>
        `This action cannot be undone. This will delete goods receipt ${goodsReceipt.gr_number || ''}.`,
    permissionPrefix: 'goods_receipt',
    identifierKey: 'ulid',
    resolveOfflineOperation: (data, selectedItem) =>
        resolveDocumentOperation({
            entity: 'goodsReceipt',
            status: (data as { status?: string | null }).status,
            documentId: (selectedItem as { ulid?: string | null }).ulid ?? null,
        }),
});

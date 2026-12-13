import { inventoryStocktakeColumns } from '@/components/inventory-stocktakes/InventoryStocktakeColumns';
import { createInventoryStocktakeFilterFields } from '@/components/inventory-stocktakes/InventoryStocktakeFilters';
import { InventoryStocktakeForm } from '@/components/inventory-stocktakes/InventoryStocktakeForm';
import { InventoryStocktakeViewModal } from '@/components/inventory-stocktakes/InventoryStocktakeViewModal';
import { resolveDocumentOperation } from '@/lib/offline/operations';
import { type InventoryStocktake } from '@/types/inventory-stocktake';
import { createComplexEntityConfig } from './shared';

export const inventoryStocktakeConfig =
    createComplexEntityConfig<InventoryStocktake>({
        entityName: 'Inventory Stocktake',
        entityNameKey: 'crud_entity.inventory_stocktake',
        entityNamePlural: 'Inventory Stocktakes',
        description:
            'Physical counts of warehouse stock with variance results.',
        apiEndpoint: '/api/inventory-stocktakes',
        identifierKey: 'ulid',
        exportEndpoint: '/api/inventory-stocktakes/export',
        queryKey: ['inventory-stocktakes'],
        titleKey: 'page.inventory_stocktakes.title',
        descriptionKey: 'page.inventory_stocktakes.description',
        breadcrumbs: [
            {
                title: 'Inventory Stocktakes',
                titleKey: 'menu.inventory_stocktake',
                href: '/inventory-stocktakes',
            },
        ],
        initialFilters: {
            search: '',
            warehouse_id: '',
            product_category_id: '',
            status: '',
        },
        columns: inventoryStocktakeColumns,
        filterFields: createInventoryStocktakeFilterFields(),
        formComponent: InventoryStocktakeForm,
        formType: 'complex',
        entityNameForSearch: 'inventory stocktake',
        viewModalComponent: InventoryStocktakeViewModal,
        getDeleteMessage: (stocktake: { stocktake_number?: string | null }) =>
            `This action cannot be undone. This will cancel inventory stocktake ${stocktake.stocktake_number || ''}.`,
        permissionPrefix: 'inventory_stocktake',
        resolveOfflineOperation: (data, selectedItem) =>
            resolveDocumentOperation({
                entity: 'stocktake',
                status: (data as { status?: string | null }).status,
                documentId:
                    (selectedItem as { ulid?: string | null }).ulid ?? null,
            }),
    });

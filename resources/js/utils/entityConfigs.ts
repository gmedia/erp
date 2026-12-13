import { type FormComponentType } from '@/components/common/EntityCrudPage';
import {
    createSimpleEntityFilterFields,
    type FieldDescriptor,
} from '@/components/common/filters';
import { type TranslatableLabel } from '@/components/common/TranslatedText';
import { type FilterState } from '@/hooks/useCrudFilters';
import { type AssistantDraftType } from '@/lib/assistant-draft-prefill';
import {
    resolveDocumentOperation,
    type OfflineOperationKey,
} from '@/lib/offline/operations';
import { type BreadcrumbItem } from '@/types';
import { type Branch } from '@/types/branch';
import {
    type EntityWithId,
    type FiscalYear,
    type Pipeline,
    type Warehouse,
} from '@/types/entity';
import { type ColumnDef, type SortingState } from '@tanstack/react-table';
import * as React from 'react';

// Base configuration interface for all entities with improved typing
export interface BaseEntityConfig<
    T = unknown,
    FilterType extends FilterState = FilterState,
> {
    readonly entityName: string;
    readonly entityNameKey?: string;
    readonly entityNamePlural: string;
    /** Kalimat singkat tujuan halaman di bawah judul (W6-17). */
    readonly description?: string;
    readonly apiEndpoint: string;
    readonly exportEndpoint: string;
    readonly queryKey: readonly string[];
    readonly identifierKey?: string;
    readonly breadcrumbs: readonly BreadcrumbItem[];
    readonly getDeleteMessage: (item: T) => string;
    readonly initialFilters?: FilterType;
    /** Prefix permission modul (`department` -> `.create/.edit/.delete`). Kosong = tanpa gating. */
    readonly permissionPrefix?: string;
    /** Item menu tambahan per baris; dipakai desktop dan kartu mobile. */
    readonly getExtraActionItems?: (item: T) => React.ReactNode[];
}

// Configuration for entities with custom components and stricter typing
export interface CustomEntityConfig<
    T = Record<string, unknown>,
    FilterType extends FilterState = FilterState,
> extends BaseEntityConfig<T, FilterType> {
    // Column definitions for the data table
    readonly columns: ColumnDef<T>[];
    // Filter field descriptors
    readonly filterFields: readonly FieldDescriptor[];
    // Form component (can be a React component or import path)
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    readonly formComponent: React.ComponentType<any>;
    // Form type for proper prop mapping
    readonly formType: FormComponentType;
    // Optional entity name for search placeholder
    readonly entityNameForSearch?: string;
    // Optional view modal component for displaying item details
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    readonly viewModalComponent?: React.ComponentType<any>;
    // Kolom yang disembunyikan default (dapat diaktifkan lewat menu Columns)
    readonly defaultColumnVisibility?: Record<string, boolean>;
    // Urutan awal sama dengan default backend (indikator sort aktif di header)
    readonly defaultSorting?: SortingState;
    readonly draftPrefillType?: AssistantDraftType;
    // Opt-in: saat Edit, muat detail (GET /:id) sebelum form dibuka. Default off;
    // hanya entity yang item-nya tidak ada di respons list (mis. stock transfer).
    readonly loadDetailOnEdit?: boolean;
    readonly detailLoadErrorMessage?: string;
    readonly titleKey?: string;
    readonly descriptionKey?: string;
    readonly resolveOfflineOperation?: (
        data: unknown,
        selectedItem: T,
    ) => OfflineOperationKey | null;
}

// Union type for all entity configurations with improved typing
export type EntityConfig<
    T extends EntityWithId = EntityWithId,
    FilterType extends FilterState = FilterState,
> = CustomEntityConfig<T, FilterType>;

import { assetCategoryColumns } from '@/components/asset-categories/AssetCategoryColumns';
import { AssetCategoryForm } from '@/components/asset-categories/AssetCategoryForm';
import { AssetCategoryViewModal } from '@/components/asset-categories/AssetCategoryViewModal';
import { assetMaintenanceColumns } from '@/components/asset-maintenances/AssetMaintenanceColumns';
import { createAssetMaintenanceFilterFields } from '@/components/asset-maintenances/AssetMaintenanceFilters';
import { AssetMaintenanceForm } from '@/components/asset-maintenances/AssetMaintenanceForm';
import { AssetMaintenanceViewModal } from '@/components/asset-maintenances/AssetMaintenanceViewModal';
import { assetMovementColumns } from '@/components/asset-movements/AssetMovementColumns';
import { createAssetMovementFilterFields } from '@/components/asset-movements/AssetMovementFilters';
import { AssetMovementForm } from '@/components/asset-movements/AssetMovementForm';
import { AssetMovementViewModal } from '@/components/asset-movements/AssetMovementViewModal';
import { assetColumns } from '@/components/assets/AssetColumns';
import { createAssetFilterFields } from '@/components/assets/AssetFilters';
import { AssetForm } from '@/components/assets/AssetForm';
import { AssetViewModal } from '@/components/assets/AssetViewModal';
import { BranchForm } from '@/components/branches/BranchForm';
import { createSimpleEntityForm } from '@/components/common/EntityForm';
import { SimpleEntityViewModal } from '@/components/common/SimpleEntityViewModal';
import { customerColumns } from '@/components/customers/CustomerColumns';
import { createCustomerFilterFields } from '@/components/customers/CustomerFilters';
import { CustomerForm } from '@/components/customers/CustomerForm';
import { CustomerViewModal } from '@/components/customers/CustomerViewModal';
import {
    documentSequenceColumns,
    type DocumentSequence,
} from '@/components/document-sequences/DocumentSequenceColumns';
import { DocumentSequenceDialog } from '@/components/document-sequences/DocumentSequenceDialog';
import { createDocumentSequenceFilterFields } from '@/components/document-sequences/DocumentSequenceFilters';
import { employeeColumns } from '@/components/employees/EmployeeColumns';
import { createEmployeeFilterFields } from '@/components/employees/EmployeeFilters';
import { EmployeeForm } from '@/components/employees/EmployeeForm';
import { EmployeeViewModal } from '@/components/employees/EmployeeViewModal';
import { goodsReceiptColumns } from '@/components/goods-receipts/GoodsReceiptColumns';
import { createGoodsReceiptFilterFields } from '@/components/goods-receipts/GoodsReceiptFilters';
import { GoodsReceiptForm } from '@/components/goods-receipts/GoodsReceiptForm';
import { GoodsReceiptViewModal } from '@/components/goods-receipts/GoodsReceiptViewModal';
import { inventoryStocktakeColumns } from '@/components/inventory-stocktakes/InventoryStocktakeColumns';
import { createInventoryStocktakeFilterFields } from '@/components/inventory-stocktakes/InventoryStocktakeFilters';
import { InventoryStocktakeForm } from '@/components/inventory-stocktakes/InventoryStocktakeForm';
import { InventoryStocktakeViewModal } from '@/components/inventory-stocktakes/InventoryStocktakeViewModal';
import {
    productCategoryColumns,
    type ProductCategory,
} from '@/components/product-categories/ProductCategoryColumns';
import { ProductCategoryForm } from '@/components/product-categories/ProductCategoryForm';
import { ProductCategoryViewModal } from '@/components/product-categories/ProductCategoryViewModal';
import {
    productPriceColumns,
    type ProductPrice,
} from '@/components/product-prices/ProductPriceColumns';
import { createProductPriceFilterFields } from '@/components/product-prices/ProductPriceFilters';
import { ProductPriceFormDialog } from '@/components/product-prices/ProductPriceFormDialog';
import { productColumns } from '@/components/products/ProductColumns';
import { createProductFilterFields } from '@/components/products/ProductFilters';
import { ProductForm } from '@/components/products/ProductForm';
import { ProductViewModal } from '@/components/products/ProductViewModal';
import { purchaseOrderColumns } from '@/components/purchase-orders/PurchaseOrderColumns';
import { createPurchaseOrderFilterFields } from '@/components/purchase-orders/PurchaseOrderFilters';
import { PurchaseOrderForm } from '@/components/purchase-orders/PurchaseOrderForm';
import { PurchaseOrderViewModal } from '@/components/purchase-orders/PurchaseOrderViewModal';
import { purchaseRequestColumns } from '@/components/purchase-requests/PurchaseRequestColumns';
import { createPurchaseRequestFilterFields } from '@/components/purchase-requests/PurchaseRequestFilters';
import { PurchaseRequestForm } from '@/components/purchase-requests/PurchaseRequestForm';
import { PurchaseRequestViewModal } from '@/components/purchase-requests/PurchaseRequestViewModal';
import { stockAdjustmentColumns } from '@/components/stock-adjustments/StockAdjustmentColumns';
import { createStockAdjustmentFilterFields } from '@/components/stock-adjustments/StockAdjustmentFilters';
import { StockAdjustmentForm } from '@/components/stock-adjustments/StockAdjustmentForm';
import { StockAdjustmentViewModal } from '@/components/stock-adjustments/StockAdjustmentViewModal';
import { stockTransferColumns } from '@/components/stock-transfers/StockTransferColumns';
import { createStockTransferFilterFields } from '@/components/stock-transfers/StockTransferFilters';
import { StockTransferForm } from '@/components/stock-transfers/StockTransferForm';
import { StockTransferViewModal } from '@/components/stock-transfers/StockTransferViewModal';
import { supplierReturnColumns } from '@/components/supplier-returns/SupplierReturnColumns';
import { createSupplierReturnFilterFields } from '@/components/supplier-returns/SupplierReturnFilters';
import { SupplierReturnForm } from '@/components/supplier-returns/SupplierReturnForm';
import { SupplierReturnViewModal } from '@/components/supplier-returns/SupplierReturnViewModal';
import { supplierColumns } from '@/components/suppliers/SupplierColumns';
import { createSupplierFilterFields } from '@/components/suppliers/SupplierFilters';
import { SupplierForm } from '@/components/suppliers/SupplierForm';
import { SupplierViewModal } from '@/components/suppliers/SupplierViewModal';
import { unitColumns, type Unit } from '@/components/units/UnitColumns';
import { UnitForm } from '@/components/units/UnitForm';
import { UnitViewModal } from '@/components/units/UnitViewModal';
import { warehouseColumns } from '@/components/warehouses/WarehouseColumns';
import { createWarehouseFilterFields } from '@/components/warehouses/WarehouseFilters';
import { WarehouseForm } from '@/components/warehouses/WarehouseForm';
import { WarehouseViewModal } from '@/components/warehouses/WarehouseViewModal';
import { type Asset } from '@/types/asset';
import { type AssetCategory } from '@/types/asset-category';
import { type AssetMaintenance } from '@/types/asset-maintenance';
import { type GoodsReceipt } from '@/types/goods-receipt';
import { type InventoryStocktake } from '@/types/inventory-stocktake';
import { type PurchaseOrder } from '@/types/purchase-order';
import { type PurchaseRequest } from '@/types/purchase-request';
import { type StockAdjustment } from '@/types/stock-adjustment';
import { type StockTransfer } from '@/types/stock-transfer';
import { type SupplierReturn } from '@/types/supplier-return';
import { createSimpleEntityColumns } from '@/utils/columns';

// Helper function to create generic delete messages
const createGenericDeleteMessage =
    (entityName: string) => (item: { name?: string }) => {
        const normalizedName = entityName.toLowerCase();
        const subject = item.name || `this ${normalizedName}`;

        return `This action cannot be undone. This will permanently delete ${subject}'s ${normalizedName} record.`;
    };

// Configuration builder options
export interface SimpleEntityConfigOptions<T = unknown> {
    entityName: string;
    entityNameKey?: string;
    entityNamePlural: string;
    description?: string;
    apiBase: string;
    filterPlaceholder: TranslatableLabel;
    permissionPrefix?: string;
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    viewModalComponent?: React.ComponentType<any>;
    getDeleteMessage?: (item: T) => string;
    defaultSorting?: SortingState;
    titleKey?: string;
    descriptionKey?: string;
    formKey?: string;
    breadcrumbTitleKey?: string;
    identifierKey?: string;
}

export interface ComplexEntityConfigOptions<T = Record<string, unknown>> {
    entityName: string;
    entityNameKey?: string;
    entityNamePlural: string;
    description?: string;
    apiEndpoint: string;
    exportEndpoint: string;
    queryKey: string[];
    identifierKey?: string;
    breadcrumbs: BreadcrumbItem[];
    initialFilters: Record<string, string | number | undefined>;
    columns: ColumnDef<T>[];
    filterFields: FieldDescriptor[];
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    formComponent: React.ComponentType<any>;
    formType: FormComponentType;
    entityNameForSearch?: string;
    getDeleteMessage: (item: T) => string;
    /** Item menu tambahan per baris; dipakai desktop dan kartu mobile. */
    getExtraActionItems?: (item: T) => React.ReactNode[];
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    viewModalComponent?: React.ComponentType<any>;
    defaultColumnVisibility?: Record<string, boolean>;
    defaultSorting?: SortingState;
    draftPrefillType?: AssistantDraftType;
    loadDetailOnEdit?: boolean;
    detailLoadErrorMessage?: string;
    permissionPrefix?: string;
    titleKey?: string;
    descriptionKey?: string;
    resolveOfflineOperation?: (
        data: unknown,
        selectedItem: T,
    ) => OfflineOperationKey | null;
}

// Factory to create a bound SimpleEntityViewModal for a specific entity
function createSimpleEntityViewModal(entityName: string) {
    return function BoundSimpleEntityViewModal(
        props: React.ComponentProps<typeof SimpleEntityViewModal>,
    ) {
        return React.createElement(SimpleEntityViewModal, {
            ...props,
            entityName,
        });
    };
}

// Enhanced helper function to create simple entity configs with consistent structure
function createSimpleEntityConfig<
    T extends {
        id: number;
        name: string;
        created_at: string;
        updated_at: string;
    },
>(
    options: Omit<SimpleEntityConfigOptions, 'viewModalComponent'>,
): CustomEntityConfig<T> {
    const {
        entityName,
        entityNameKey,
        entityNamePlural,
        description,
        apiBase,
        filterPlaceholder,
        permissionPrefix,
        defaultSorting,
        titleKey,
        descriptionKey,
        formKey,
        breadcrumbTitleKey,
        identifierKey,
    } = options;

    return {
        entityName,
        entityNameKey,
        entityNamePlural,
        description,
        permissionPrefix,
        defaultSorting,
        titleKey,
        descriptionKey,
        apiEndpoint: `/api/${apiBase}`,
        exportEndpoint: `/api/${apiBase}/export`,
        queryKey: [apiBase],
        identifierKey,
        breadcrumbs: [
            {
                title: entityNamePlural,
                href: `/${apiBase}`,
                titleKey: breadcrumbTitleKey,
            },
        ],
        initialFilters: { search: '' },
        columns: createSimpleEntityColumns<T>(),
        filterFields: createSimpleEntityFilterFields(filterPlaceholder),
        formComponent: createSimpleEntityForm(formKey ?? apiBase),
        formType: 'simple',
        entityNameForSearch: entityName.toLowerCase(),
        getDeleteMessage: createGenericDeleteMessage(entityName),
        viewModalComponent: createSimpleEntityViewModal(entityName),
    };
}

// Factory function for complex entity configs
function createComplexEntityConfig<T = Record<string, unknown>>(
    options: ComplexEntityConfigOptions<T>,
): CustomEntityConfig<T> {
    return {
        entityName: options.entityName,
        entityNameKey: options.entityNameKey,
        entityNamePlural: options.entityNamePlural,
        description: options.description,
        apiEndpoint: options.apiEndpoint,
        exportEndpoint: options.exportEndpoint,
        queryKey: options.queryKey,
        identifierKey: options.identifierKey,
        breadcrumbs: options.breadcrumbs,
        initialFilters: options.initialFilters,
        columns: options.columns,
        filterFields: options.filterFields,
        formComponent: options.formComponent,
        formType: options.formType,
        entityNameForSearch: options.entityNameForSearch,
        getDeleteMessage: options.getDeleteMessage,
        getExtraActionItems: options.getExtraActionItems,
        viewModalComponent: options.viewModalComponent,
        defaultColumnVisibility: options.defaultColumnVisibility,
        defaultSorting: options.defaultSorting,
        draftPrefillType: options.draftPrefillType,
        loadDetailOnEdit: options.loadDetailOnEdit,
        detailLoadErrorMessage: options.detailLoadErrorMessage,
        permissionPrefix: options.permissionPrefix,
        titleKey: options.titleKey,
        descriptionKey: options.descriptionKey,
        resolveOfflineOperation: options.resolveOfflineOperation,
    };
}

// Predefined configurations for simple entities
export const departmentConfig = createSimpleEntityConfig({
    entityName: 'Department',
    entityNameKey: 'menu.department',
    entityNamePlural: 'Departments',
    description: 'Organizational units used to group employees and assets.',
    titleKey: 'page.departments.title',
    descriptionKey: 'page.departments.description',
    breadcrumbTitleKey: 'page.departments.title',
    apiBase: 'departments',
    filterPlaceholder: {
        key: 'page.departments.search_placeholder',
        fallback: 'Search departments...',
    },
    permissionPrefix: 'department',
    formKey: 'departments',
    identifierKey: 'ulid',
});

export const positionConfig = createSimpleEntityConfig({
    entityName: 'Position',
    entityNameKey: 'menu.position',
    entityNamePlural: 'Positions',
    description: 'Job titles assignable to employees.',
    titleKey: 'page.positions.title',
    descriptionKey: 'page.positions.description',
    apiBase: 'positions',
    filterPlaceholder: {
        key: 'page.positions.search_placeholder',
        fallback: 'Search positions...',
    },
    permissionPrefix: 'position',
    defaultSorting: [{ id: 'created_at', desc: true }],
    formKey: 'positions',
    identifierKey: 'ulid',
});

export const branchConfig = createComplexEntityConfig<Branch>({
    entityName: 'Branch',
    entityNameKey: 'menu.branch',
    entityNamePlural: 'Branches',
    description: 'Company branches used across transactions and reports.',
    titleKey: 'page.branches.title',
    descriptionKey: 'page.branches.description',
    apiEndpoint: '/api/branches',
    exportEndpoint: '/api/branches/export',
    queryKey: ['branches'],
    breadcrumbs: [
        {
            title: 'Branches',
            titleKey: 'page.branches.title',
            href: '/branches',
        },
    ],
    initialFilters: { search: '' },
    columns: createSimpleEntityColumns<Branch>(),
    filterFields: createSimpleEntityFilterFields({
        key: 'page.branches.search_placeholder',
        fallback: 'Search branches...',
    }),
    formComponent: BranchForm,
    formType: 'complex',
    entityNameForSearch: 'branch',
    permissionPrefix: 'branch',
    viewModalComponent: createSimpleEntityViewModal('Branch'),
    getDeleteMessage: createGenericDeleteMessage('Branch'),
    identifierKey: 'ulid',
});

export const warehouseConfig = createComplexEntityConfig<Warehouse>({
    entityName: 'Warehouse',
    entityNameKey: 'menu.warehouse',
    entityNamePlural: 'Warehouses',
    description: 'Storage locations that hold product stock.',
    apiEndpoint: '/api/warehouses',
    exportEndpoint: '/api/warehouses/export',
    queryKey: ['warehouses'],
    identifierKey: 'ulid',
    titleKey: 'page.warehouses.title',
    descriptionKey: 'page.warehouses.description',
    breadcrumbs: [
        {
            title: 'Warehouses',
            titleKey: 'page.warehouses.title',
            href: '/warehouses',
        },
    ],
    initialFilters: { search: '', branch_id: '' },
    columns: warehouseColumns,
    filterFields: createWarehouseFilterFields(),
    formComponent: WarehouseForm,
    formType: 'complex',
    entityNameForSearch: 'warehouse',
    permissionPrefix: 'warehouse',
    viewModalComponent: WarehouseViewModal,
    getDeleteMessage: (item: { name?: string; code?: string }) =>
        `This action cannot be undone. This will permanently delete warehouse ${item.code} (${item.name}).`,
});

// Configuration for complex entities (employees) - using factory for consistency
export const employeeConfig = createComplexEntityConfig({
    entityName: 'Employee',
    entityNameKey: 'menu.employee',
    entityNamePlural: 'Employees',
    description:
        'Staff records with employment, department, and position history.',
    titleKey: 'page.employees.title',
    descriptionKey: 'page.employees.description',
    apiEndpoint: '/api/employees',
    exportEndpoint: '/api/employees/export',
    queryKey: ['employees'],
    breadcrumbs: [
        {
            title: 'Employees',
            titleKey: 'page.employees.title',
            href: '/employees',
        },
    ],
    initialFilters: {
        search: '',
        department_id: '',
        position_id: '',
        branch_id: '',
    },
    columns: employeeColumns,
    filterFields: createEmployeeFilterFields(),
    formComponent: EmployeeForm,
    formType: 'complex',
    entityNameForSearch: 'employee',
    permissionPrefix: 'employee',
    viewModalComponent: EmployeeViewModal,
    getDeleteMessage: (employee: { name?: string }) =>
        `This action cannot be undone. This will permanently delete ${employee.name}'s employee record.`,
    identifierKey: 'ulid',
});

// Configuration for complex entities (customers) - using factory for consistency
export const customerConfig = createComplexEntityConfig({
    entityName: 'Customer',
    entityNameKey: 'menu.customer',
    entityNamePlural: 'Customers',
    description: 'Customer master data with billing and contact details.',
    titleKey: 'page.customers.title',
    descriptionKey: 'page.customers.description',
    apiEndpoint: '/api/customers',
    exportEndpoint: '/api/customers/export',
    queryKey: ['customers'],
    identifierKey: 'ulid',
    breadcrumbs: [
        {
            title: 'Customers',
            titleKey: 'page.customers.title',
            href: '/customers',
        },
    ],
    initialFilters: {
        search: '',
        branch_id: '',
        category_id: '',
        status: '',
    },
    columns: customerColumns,
    filterFields: createCustomerFilterFields(),
    formComponent: CustomerForm,
    formType: 'complex',
    entityNameForSearch: 'customer',
    permissionPrefix: 'customer',
    viewModalComponent: CustomerViewModal,
    getDeleteMessage: (customer: { name?: string }) =>
        `This action cannot be undone. This will permanently delete ${customer.name}'s customer record.`,
});

// Configuration for complexes entities (suppliers) - using factory for consistency
export const supplierConfig = createComplexEntityConfig({
    entityName: 'Supplier',
    entityNameKey: 'menu.supplier',
    entityNamePlural: 'Suppliers',
    description: 'Vendor master data used by purchasing and payables.',
    titleKey: 'page.suppliers.title',
    descriptionKey: 'page.suppliers.description',
    apiEndpoint: '/api/suppliers',
    exportEndpoint: '/api/suppliers/export',
    queryKey: ['suppliers'],
    identifierKey: 'ulid',
    breadcrumbs: [
        {
            title: 'Suppliers',
            titleKey: 'page.suppliers.title',
            href: '/suppliers',
        },
    ],
    initialFilters: {
        search: '',
        branch_id: '',
        category_id: '',
        status: '',
    },
    columns: supplierColumns,
    filterFields: createSupplierFilterFields(),
    formComponent: SupplierForm,
    formType: 'complex',
    entityNameForSearch: 'supplier',
    permissionPrefix: 'supplier',
    viewModalComponent: SupplierViewModal,
    getDeleteMessage: (supplier: { name?: string }) =>
        `This action cannot be undone. This will permanently delete ${supplier.name}'s supplier record.`,
});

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

export const purchaseRequestConfig = createComplexEntityConfig<PurchaseRequest>(
    {
        entityName: 'Purchase Request',
        entityNameKey: 'crud_entity.purchase_request',
        entityNamePlural: 'Purchase Requests',
        description:
            'Internal requests for goods before a purchase order is raised.',
        apiEndpoint: '/api/purchase-requests',
        exportEndpoint: '/api/purchase-requests/export',
        queryKey: ['purchase-requests'],
        draftPrefillType: 'purchase_request',
        titleKey: 'page.purchase_requests.title',
        descriptionKey: 'page.purchase_requests.description',
        breadcrumbs: [
            {
                title: 'Purchase Requests',
                titleKey: 'menu.purchase_request',
                href: '/purchase-requests',
            },
        ],
        initialFilters: {
            search: '',
            branch_id: '',
            department_id: '',
            requested_by: '',
            priority: '',
            status: '',
            request_date_from: '',
            request_date_to: '',
        },
        columns: purchaseRequestColumns,
        defaultColumnVisibility: {
            branch: false,
            department: false,
            requester: false,
            required_date: false,
        },
        filterFields: createPurchaseRequestFilterFields(),
        formComponent: PurchaseRequestForm,
        formType: 'complex',
        entityNameForSearch: 'purchase request',
        viewModalComponent: PurchaseRequestViewModal,
        getDeleteMessage: (purchaseRequest: { pr_number?: string | null }) =>
            `This action cannot be undone. This will cancel purchase request ${purchaseRequest.pr_number || ''}.`,
        permissionPrefix: 'purchase_request',
        identifierKey: 'ulid',
    },
);

export const purchaseOrderConfig = createComplexEntityConfig<PurchaseOrder>({
    entityName: 'Purchase Order',
    entityNameKey: 'crud_entity.purchase_order',
    entityNamePlural: 'Purchase Orders',
    description: 'Orders sent to suppliers with receipt and billing progress.',
    apiEndpoint: '/api/purchase-orders',
    exportEndpoint: '/api/purchase-orders/export',
    queryKey: ['purchase-orders'],
    titleKey: 'page.purchase_orders.title',
    descriptionKey: 'page.purchase_orders.description',
    breadcrumbs: [
        {
            title: 'Purchase Orders',
            titleKey: 'menu.purchase_order',
            href: '/purchase-orders',
        },
    ],
    initialFilters: {
        search: '',
        supplier_id: '',
        warehouse_id: '',
        status: '',
        currency: '',
        order_date_from: '',
        order_date_to: '',
    },
    columns: purchaseOrderColumns,
    defaultColumnVisibility: {
        warehouse: false,
        currency: false,
        expected_delivery_date: false,
    },
    filterFields: createPurchaseOrderFilterFields(),
    formComponent: PurchaseOrderForm,
    formType: 'complex',
    entityNameForSearch: 'purchase order',
    viewModalComponent: PurchaseOrderViewModal,
    getDeleteMessage: (purchaseOrder: { po_number?: string | null }) =>
        `This action cannot be undone. This will delete purchase order ${purchaseOrder.po_number || ''}.`,
    permissionPrefix: 'purchase_order',
    identifierKey: 'ulid',
});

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

export const supplierReturnConfig = createComplexEntityConfig<SupplierReturn>({
    entityName: 'Supplier Return',
    entityNameKey: 'crud_entity.supplier_return',
    entityNamePlural: 'Supplier Returns',
    description: 'Return received goods to suppliers with stock deduction.',
    apiEndpoint: '/api/supplier-returns',
    exportEndpoint: '/api/supplier-returns/export',
    queryKey: ['supplier-returns'],
    titleKey: 'page.supplier_returns.title',
    descriptionKey: 'page.supplier_returns.description',
    breadcrumbs: [
        {
            title: 'Supplier Returns',
            titleKey: 'menu.supplier_return',
            href: '/supplier-returns',
        },
    ],
    initialFilters: {
        search: '',
        purchase_order_id: '',
        goods_receipt_id: '',
        supplier_id: '',
        warehouse_id: '',
        reason: '',
        status: '',
        return_date_from: '',
        return_date_to: '',
    },
    columns: supplierReturnColumns,
    defaultColumnVisibility: {
        warehouse: false,
        gr_number: false,
        reason: false,
    },
    filterFields: createSupplierReturnFilterFields(),
    formComponent: SupplierReturnForm,
    formType: 'complex',
    entityNameForSearch: 'supplier return',
    viewModalComponent: SupplierReturnViewModal,
    getDeleteMessage: (supplierReturn: { return_number?: string | null }) =>
        `This action cannot be undone. This will delete supplier return ${supplierReturn.return_number || ''}.`,
    permissionPrefix: 'supplier_return',
    identifierKey: 'ulid',
});

export const supplierCategoryConfig = createSimpleEntityConfig({
    entityName: 'Supplier Category',
    entityNameKey: 'menu.supplier_category',
    entityNamePlural: 'Supplier Categories',
    description: 'Categories used to group suppliers.',
    titleKey: 'page.supplier_categories.title',
    descriptionKey: 'page.supplier_categories.description',
    apiBase: 'supplier-categories',
    filterPlaceholder: {
        key: 'page.supplier_categories.search_placeholder',
        fallback: 'Search supplier categories...',
    },
    permissionPrefix: 'supplier_category',
    formKey: 'supplier_categories',
    identifierKey: 'ulid',
});

export const customerCategoryConfig = createSimpleEntityConfig({
    entityName: 'Customer Category',
    entityNameKey: 'menu.customer_category',
    entityNamePlural: 'Customer Categories',
    description: 'Categories used to group customers.',
    titleKey: 'page.customer_categories.title',
    descriptionKey: 'page.customer_categories.description',
    apiBase: 'customer-categories',
    filterPlaceholder: {
        key: 'page.customer_categories.search_placeholder',
        fallback: 'Search customer categories...',
    },
    permissionPrefix: 'customer_category',
    formKey: 'customer_categories',
    identifierKey: 'ulid',
});

export const assetCategoryConfig = createComplexEntityConfig<AssetCategory>({
    entityName: 'Asset Category',
    entityNameKey: 'menu.asset_category',
    entityNamePlural: 'Asset Categories',
    description: 'Categories used to classify fixed assets.',
    titleKey: 'page.asset_categories.title',
    descriptionKey: 'page.asset_categories.description',
    apiEndpoint: '/api/asset-categories',
    exportEndpoint: '/api/asset-categories/export',
    queryKey: ['asset-categories'],
    identifierKey: 'ulid',
    breadcrumbs: [
        {
            title: 'Asset Categories',
            titleKey: 'page.asset_categories.title',
            href: '/asset-categories',
        },
    ],
    initialFilters: { search: '' },
    columns: assetCategoryColumns,
    filterFields: createSimpleEntityFilterFields({
        key: 'page.asset_categories.search_placeholder',
        fallback: 'Search asset categories...',
    }),
    formComponent: AssetCategoryForm,
    formType: 'complex',
    entityNameForSearch: 'asset category',
    permissionPrefix: 'asset_category',
    viewModalComponent: AssetCategoryViewModal,
    getDeleteMessage: createGenericDeleteMessage('Asset Category'),
});

export const productCategoryConfig = createComplexEntityConfig<ProductCategory>(
    {
        entityName: 'Product Category',
        entityNameKey: 'menu.product_category',
        entityNamePlural: 'Product Categories',
        description: 'Categories used to classify products and materials.',
        titleKey: 'page.product_categories.title',
        descriptionKey: 'page.product_categories.description',
        apiEndpoint: '/api/product-categories',
        exportEndpoint: '/api/product-categories/export',
        queryKey: ['product-categories'],
        identifierKey: 'ulid',
        breadcrumbs: [
            {
                title: 'Product Categories',
                titleKey: 'page.product_categories.title',
                href: '/product-categories',
            },
        ],
        initialFilters: { search: '' },
        columns: productCategoryColumns,
        filterFields: createSimpleEntityFilterFields({
            key: 'page.product_categories.search_placeholder',
            fallback: 'Search product categories...',
        }),
        formComponent: ProductCategoryForm,
        formType: 'complex',
        entityNameForSearch: 'product category',
        permissionPrefix: 'product_category',
        viewModalComponent: ProductCategoryViewModal,
        getDeleteMessage: createGenericDeleteMessage('Product Category'),
    },
);

export const unitConfig = createComplexEntityConfig<Unit>({
    entityName: 'Unit',
    entityNameKey: 'menu.unit',
    entityNamePlural: 'Units',
    description: 'Units of measure used by products and transactions.',
    titleKey: 'page.units.title',
    descriptionKey: 'page.units.description',
    apiEndpoint: '/api/units',
    exportEndpoint: '/api/units/export',
    queryKey: ['units'],
    identifierKey: 'ulid',
    breadcrumbs: [
        { title: 'Units', titleKey: 'page.units.title', href: '/units' },
    ],
    initialFilters: { search: '' },
    columns: unitColumns,
    filterFields: createSimpleEntityFilterFields({
        key: 'page.units.search_placeholder',
        fallback: 'Search units...',
    }),
    formComponent: UnitForm,
    formType: 'complex',
    entityNameForSearch: 'unit',
    permissionPrefix: 'unit',
    viewModalComponent: UnitViewModal,
    getDeleteMessage: createGenericDeleteMessage('Unit'),
});

export const productPriceConfig = createComplexEntityConfig<ProductPrice>({
    entityName: 'Product Price',
    entityNameKey: 'menu.product_price',
    entityNamePlural: 'Product Prices',
    description:
        'Price rules per product, customer category, branch, and minimum quantity.',
    apiEndpoint: '/api/product-prices',
    exportEndpoint: '',
    queryKey: ['product-prices'],
    identifierKey: 'ulid',
    titleKey: 'page.product_prices.title',
    descriptionKey: 'page.product_prices.description',
    breadcrumbs: [
        {
            title: 'Product Prices',
            titleKey: 'page.product_prices.title',
            href: '/product-prices',
        },
    ],
    initialFilters: { search: '' },
    columns: productPriceColumns,
    filterFields: createProductPriceFilterFields(),
    formComponent: ProductPriceFormDialog,
    formType: 'complex',
    entityNameForSearch: 'product price',
    permissionPrefix: 'product_price',
    getDeleteMessage: (item: ProductPrice) =>
        `This action cannot be undone. This will permanently delete the price of ${item.product?.name ?? 'this product'}.`,
});

export const documentSequenceConfig =
    createComplexEntityConfig<DocumentSequence>({
        entityName: 'Document Sequence',
        entityNameKey: 'menu.document_sequence',
        entityNamePlural: 'Document Sequences',
        description:
            'Numbering rules for generated document numbers, with a preview of the next number.',
        apiEndpoint: '/api/document-sequences',
        exportEndpoint: '',
        queryKey: ['document-sequences'],
        identifierKey: 'ulid',
        titleKey: 'page.document_sequences.title',
        descriptionKey: 'page.document_sequences.description',
        breadcrumbs: [
            {
                title: 'Document Sequences',
                titleKey: 'page.document_sequences.title',
                href: '/document-sequences',
            },
        ],
        initialFilters: { search: '' },
        columns: documentSequenceColumns,
        filterFields: createDocumentSequenceFilterFields(),
        formComponent: DocumentSequenceDialog,
        formType: 'complex',
        entityNameForSearch: 'document sequence',
        permissionPrefix: 'document_sequence',
        getDeleteMessage: (item: DocumentSequence) =>
            `This action cannot be undone. This will permanently delete the numbering rule for ${item.document_type}.`,
    });

export const productConfig = createComplexEntityConfig({
    entityName: 'Product',
    entityNameKey: 'menu.product',
    entityNamePlural: 'Products',
    description:
        'Products, materials, and services with pricing and stock settings.',
    apiEndpoint: '/api/products',
    exportEndpoint: '/api/products/export',
    queryKey: ['products'],
    identifierKey: 'ulid',
    titleKey: 'page.products.title',
    descriptionKey: 'page.products.description',
    breadcrumbs: [
        {
            title: 'Products',
            titleKey: 'page.products.title',
            href: '/products',
        },
    ],
    initialFilters: {
        search: '',
        product_category_id: '',
        unit_id: '',
        branch_id: '',
        type: '',
        status: '',
    },
    columns: productColumns,
    filterFields: createProductFilterFields(),
    formComponent: ProductForm,
    formType: 'complex',
    entityNameForSearch: 'product',
    permissionPrefix: 'product',
    viewModalComponent: ProductViewModal,
    getDeleteMessage: (product: { name?: string }) =>
        `This action cannot be undone. This will permanently delete ${product.name}'s product record.`,
});

import { fiscalYearColumns } from '@/components/fiscal-years/FiscalYearColumns';
import { createFiscalYearFilterFields } from '@/components/fiscal-years/FiscalYearFilters';
import { FiscalYearForm } from '@/components/fiscal-years/FiscalYearForm';
import { FiscalYearViewModal } from '@/components/fiscal-years/FiscalYearViewModal';

export const fiscalYearConfig = createComplexEntityConfig<FiscalYear>({
    entityName: 'Fiscal Year',
    entityNameKey: 'menu.fiscal_year',
    entityNamePlural: 'Fiscal Years',
    description:
        'Accounting periods that scope journals and financial reports.',
    apiEndpoint: '/api/fiscal-years',
    permissionPrefix: 'fiscal_year',
    exportEndpoint: '/api/fiscal-years/export',
    queryKey: ['fiscal-years'],
    identifierKey: 'ulid',
    titleKey: 'page.fiscal_years.title',
    descriptionKey: 'page.fiscal_years.description',
    breadcrumbs: [
        {
            title: 'Fiscal Years',
            titleKey: 'page.fiscal_years.title',
            href: '/fiscal-years',
        },
    ],
    initialFilters: { search: '', status: '' },
    columns: fiscalYearColumns,
    filterFields: createFiscalYearFilterFields(),
    formComponent: FiscalYearForm,
    formType: 'complex',
    entityNameForSearch: 'fiscal year',
    viewModalComponent: FiscalYearViewModal,
    getDeleteMessage: createGenericDeleteMessage('Fiscal Year'),
});

import { coaVersionColumns } from '@/components/coa-versions/CoaVersionColumns';
import { createCoaVersionFilterFields } from '@/components/coa-versions/CoaVersionFilters';
import { CoaVersionForm } from '@/components/coa-versions/CoaVersionForm';
import { CoaVersionViewModal } from '@/components/coa-versions/CoaVersionViewModal';
import { type CoaVersion } from '@/types/coa-version';

export const coaVersionConfig = createComplexEntityConfig<CoaVersion>({
    entityName: 'COA Version',
    entityNameKey: 'menu.coa_version',
    entityNamePlural: 'COA Versions',
    description: 'Chart of accounts versions per fiscal year.',
    apiEndpoint: '/api/coa-versions',
    permissionPrefix: 'coa_version',
    exportEndpoint: '/api/coa-versions/export',
    queryKey: ['coa-versions'],
    identifierKey: 'ulid',
    titleKey: 'page.coa_versions.title',
    descriptionKey: 'page.coa_versions.description',
    breadcrumbs: [
        {
            title: 'COA Versions',
            titleKey: 'page.coa_versions.title',
            href: '/coa-versions',
        },
    ],
    initialFilters: { search: '', status: '', fiscal_year_id: '' },
    columns: coaVersionColumns,
    filterFields: createCoaVersionFilterFields(),
    formComponent: CoaVersionForm,
    formType: 'complex',
    entityNameForSearch: 'coa version',
    viewModalComponent: CoaVersionViewModal,
    getDeleteMessage: createGenericDeleteMessage('COA Version'),
});

import { accountMappingColumns } from '@/components/account-mappings/AccountMappingColumns';
import { createAccountMappingFilterFields } from '@/components/account-mappings/AccountMappingFilters';
import { AccountMappingForm } from '@/components/account-mappings/AccountMappingForm';
import { AccountMappingViewModal } from '@/components/account-mappings/AccountMappingViewModal';
import { type AccountMapping } from '@/types/account-mapping';

export const accountMappingConfig = createComplexEntityConfig<AccountMapping>({
    entityName: 'Account Mapping',
    entityNameKey: 'crud_entity.account_mapping',
    entityNamePlural: 'Account Mappings',
    description:
        'Pemetaan akun antarversi COA (rename, merge, split) untuk migrasi saldo dan referensi.',
    apiEndpoint: '/api/account-mappings',
    permissionPrefix: 'account_mapping',
    exportEndpoint: '/api/account-mappings/export',
    queryKey: ['account-mappings'],
    identifierKey: 'ulid',
    titleKey: 'menu.account_mapping',
    descriptionKey: 'page.account_mappings.description',
    breadcrumbs: [
        {
            title: 'Account Mappings',
            titleKey: 'menu.account_mapping',
            href: '/account-mappings',
        },
    ],
    initialFilters: {
        search: '',
        type: '',
        source_coa_version_id: '',
        target_coa_version_id: '',
    },
    columns: accountMappingColumns,
    defaultColumnVisibility: {
        source_account_id: false,
        target_account_id: false,
        created_at: false,
    },
    filterFields: createAccountMappingFilterFields(),
    formComponent: AccountMappingForm,
    formType: 'complex',
    entityNameForSearch: 'account mapping',
    viewModalComponent: AccountMappingViewModal,
    getDeleteMessage: () =>
        'This action cannot be undone. This will permanently delete this account mapping.',
});

import { journalEntryColumns } from '@/components/journal-entries/JournalEntryColumns';
import { createJournalEntryFilterFields } from '@/components/journal-entries/JournalEntryFilters';
import { JournalEntryForm } from '@/components/journal-entries/JournalEntryForm';
import { JournalEntryViewModal } from '@/components/journal-entries/JournalEntryViewModal';
import { type JournalEntry } from '@/types/journal-entry';

export const journalEntryConfig = createComplexEntityConfig<JournalEntry>({
    entityName: 'Journal Entry',
    entityNameKey: 'menu.journal_entry',
    entityNamePlural: 'Journal Entries',
    description: 'Manual journal entries with debit and credit lines.',
    apiEndpoint: '/api/journal-entries',
    permissionPrefix: 'journal_entry',
    exportEndpoint: '/api/journal-entries/export',
    queryKey: ['journal-entries'],
    identifierKey: 'ulid',
    titleKey: 'page.journal_entries.title',
    descriptionKey: 'page.journal_entries.description',
    breadcrumbs: [
        {
            title: 'Journal Entries',
            titleKey: 'page.journal_entries.title',
            href: '/journal-entries',
        },
    ],
    initialFilters: { search: '', status: '', start_date: '', end_date: '' },
    columns: journalEntryColumns,
    filterFields: createJournalEntryFilterFields(),
    formComponent: JournalEntryForm,
    formType: 'complex',
    entityNameForSearch: 'journal entry',
    viewModalComponent: JournalEntryViewModal,
    defaultColumnVisibility: { reference: false, total_debit: false },
    getDeleteMessage: (item: JournalEntry) =>
        `This action cannot be undone. This will permanently delete Journal Entry ${item.entry_number}.`,
});

import { assetModelColumns } from '@/components/asset-models/AssetModelColumns';
import { createAssetModelFilterFields } from '@/components/asset-models/AssetModelFilters';
import { AssetModelForm } from '@/components/asset-models/AssetModelForm';
import { AssetModelViewModal } from '@/components/asset-models/AssetModelViewModal';
import { type AssetModel } from '@/types/asset-model';

export const assetModelConfig = createComplexEntityConfig<AssetModel>({
    entityName: 'Asset Model',
    entityNameKey: 'menu.asset_model',
    entityNamePlural: 'Asset Models',
    description: 'Manufacturer models used as templates for assets.',
    titleKey: 'page.asset_models.title',
    descriptionKey: 'page.asset_models.description',
    apiEndpoint: '/api/asset-models',
    exportEndpoint: '/api/asset-models/export',
    queryKey: ['asset-models'],
    identifierKey: 'ulid',
    breadcrumbs: [
        {
            title: 'Asset Models',
            titleKey: 'page.asset_models.title',
            href: '/asset-models',
        },
    ],
    initialFilters: { search: '', asset_category_id: '' },
    columns: assetModelColumns,
    filterFields: createAssetModelFilterFields(),
    formComponent: AssetModelForm,
    formType: 'complex',
    entityNameForSearch: 'asset model',
    viewModalComponent: AssetModelViewModal,
    getDeleteMessage: (item: { model_name?: string }) =>
        `This action cannot be undone. This will permanently delete ${item.model_name || 'this asset model'}.`,
    permissionPrefix: 'asset_model',
});

import { assetLocationColumns } from '@/components/asset-locations/AssetLocationColumns';
import { createAssetLocationFilterFields } from '@/components/asset-locations/AssetLocationFilters';
import { AssetLocationForm } from '@/components/asset-locations/AssetLocationForm';
import { AssetLocationViewModal } from '@/components/asset-locations/AssetLocationViewModal';
import { type AssetLocation } from '@/types/asset-location';

export const assetLocationConfig = createComplexEntityConfig<AssetLocation>({
    entityName: 'Asset Location',
    entityNameKey: 'menu.asset_location',
    entityNamePlural: 'Asset Locations',
    description: 'Physical locations within branches for asset placement.',
    titleKey: 'page.asset_locations.title',
    descriptionKey: 'page.asset_locations.description',
    apiEndpoint: '/api/asset-locations',
    exportEndpoint: '/api/asset-locations/export',
    queryKey: ['asset-locations'],
    identifierKey: 'ulid',
    breadcrumbs: [
        {
            title: 'Asset Locations',
            titleKey: 'page.asset_locations.title',
            href: '/asset-locations',
        },
    ],
    initialFilters: { search: '', branch_id: '', parent_id: '' },
    columns: assetLocationColumns,
    filterFields: createAssetLocationFilterFields(),
    formComponent: AssetLocationForm,
    formType: 'complex',
    entityNameForSearch: 'asset location',
    viewModalComponent: AssetLocationViewModal,
    getDeleteMessage: (item: { name?: string }) =>
        `This action cannot be undone. This will permanently delete ${item.name || 'this asset location'}.`,
    permissionPrefix: 'asset_location',
});

export const assetConfig = createComplexEntityConfig<Asset>({
    entityName: 'Asset',
    entityNameKey: 'menu.asset',
    entityNamePlural: 'Assets',
    description:
        'Fixed asset register with cost, depreciation, and assignment.',
    titleKey: 'page.assets.title',
    descriptionKey: 'page.assets.description',
    apiEndpoint: '/api/assets',
    exportEndpoint: '/api/assets/export',
    queryKey: ['assets'],
    identifierKey: 'ulid',
    breadcrumbs: [
        {
            title: 'Assets',
            titleKey: 'page.assets.title',
            href: '/assets',
        },
    ],
    initialFilters: {
        search: '',
        asset_category_id: '',
        asset_location_id: '',
        department_id: '',
        employee_id: '',
        supplier_id: '',
        branch_id: '',
        status: '',
        condition: '',
    },
    columns: assetColumns,
    filterFields: createAssetFilterFields(),
    formComponent: AssetForm,
    formType: 'complex',
    entityNameForSearch: 'asset',
    viewModalComponent: AssetViewModal,
    getDeleteMessage: (item: { name?: string; asset_code?: string }) =>
        `This action cannot be undone. This will permanently delete asset ${item.asset_code} (${item.name}).`,
    permissionPrefix: 'asset',
});

export const assetMovementConfig = createComplexEntityConfig({
    entityName: 'Asset Movement',
    entityNameKey: 'menu.asset_movement',
    entityNamePlural: 'Asset Movements',
    description: 'Transfer and assignment history of fixed assets.',
    titleKey: 'page.asset_movements.title',
    descriptionKey: 'page.asset_movements.description',
    apiEndpoint: '/api/asset-movements',
    exportEndpoint: '/api/asset-movements/export',
    queryKey: ['asset-movements'],
    identifierKey: 'ulid',
    breadcrumbs: [
        {
            title: 'Asset Movements',
            titleKey: 'page.asset_movements.title',
            href: '/asset-movements',
        },
    ],
    initialFilters: {
        search: '',
        asset_id: '',
        movement_type: '',
    },
    columns: assetMovementColumns,
    filterFields: createAssetMovementFilterFields(),
    formComponent: AssetMovementForm,
    formType: 'complex',
    entityNameForSearch: 'movement',
    viewModalComponent: AssetMovementViewModal,
    getDeleteMessage: () =>
        'This action cannot be undone. This will permanently delete this movement record.',
    permissionPrefix: 'asset_movement',
});

export const assetMaintenanceConfig =
    createComplexEntityConfig<AssetMaintenance>({
        entityName: 'Asset Maintenance',
        entityNameKey: 'menu.asset_maintenance',
        entityNamePlural: 'Asset Maintenances',
        description: 'Scheduled and performed maintenance for fixed assets.',
        titleKey: 'page.asset_maintenances.title',
        descriptionKey: 'page.asset_maintenances.description',
        apiEndpoint: '/api/asset-maintenances',
        exportEndpoint: '/api/asset-maintenances/export',
        queryKey: ['asset-maintenances'],
        identifierKey: 'ulid',
        breadcrumbs: [
            {
                title: 'Asset Maintenances',
                titleKey: 'page.asset_maintenances.title',
                href: '/asset-maintenances',
            },
        ],
        initialFilters: {
            search: '',
            asset_id: '',
            maintenance_type: '',
            status: '',
            supplier_id: '',
            scheduled_from: '',
            scheduled_to: '',
            performed_from: '',
            performed_to: '',
            cost_min: '',
            cost_max: '',
        },
        columns: assetMaintenanceColumns,
        filterFields: createAssetMaintenanceFilterFields(),
        formComponent: AssetMaintenanceForm,
        formType: 'complex',
        entityNameForSearch: 'maintenance',
        viewModalComponent: AssetMaintenanceViewModal,
        defaultColumnVisibility: {
            supplier: false,
            performed_at: false,
            maintenance_type: false,
        },
        getDeleteMessage: () =>
            'This action cannot be undone. This will permanently delete this maintenance record.',
        permissionPrefix: 'asset_maintenance',
    });

import { assetStocktakeColumns } from '@/components/asset-stocktakes/AssetStocktakeColumns';
import { createAssetStocktakeFilterFields } from '@/components/asset-stocktakes/AssetStocktakeFilters';
import { AssetStocktakeForm } from '@/components/asset-stocktakes/AssetStocktakeForm';
import { AssetStocktakeViewModal } from '@/components/asset-stocktakes/AssetStocktakeViewModal';
import { type AssetStocktake } from '@/types/asset-stocktake';

export const assetStocktakeConfig = createComplexEntityConfig<AssetStocktake>({
    entityName: 'Asset Stocktake',
    entityNameKey: 'menu.asset_stocktake',
    entityNamePlural: 'Asset Stocktakes',
    description: 'Physical verification of fixed assets per branch.',
    titleKey: 'page.asset_stocktakes.title',
    descriptionKey: 'page.asset_stocktakes.description',
    apiEndpoint: '/api/asset-stocktakes',
    exportEndpoint: '/api/asset-stocktakes/export',
    queryKey: ['asset-stocktakes'],
    identifierKey: 'ulid',
    breadcrumbs: [
        {
            title: 'Asset Stocktakes',
            titleKey: 'page.asset_stocktakes.title',
            href: '/asset-stocktakes',
        },
    ],
    initialFilters: {
        search: '',
        branch_id: '',
        status: '',
        planned_at_from: '',
        planned_at_to: '',
    },
    columns: assetStocktakeColumns,
    filterFields: createAssetStocktakeFilterFields(),
    formComponent: AssetStocktakeForm,
    formType: 'complex',
    entityNameForSearch: 'stocktake',
    viewModalComponent: AssetStocktakeViewModal,
    getDeleteMessage: (item: { reference?: string }) =>
        `This action cannot be undone. This will permanently delete stocktake ${item.reference}.`,
    permissionPrefix: 'asset_stocktake',
});

import { pipelineColumns } from '@/components/pipelines/PipelineColumns';
import { createPipelineFilterFields } from '@/components/pipelines/PipelineFilters';
import { PipelineForm } from '@/components/pipelines/PipelineForm';
import { PipelineViewModal } from '@/components/pipelines/PipelineViewModal';

export const pipelineConfig = createComplexEntityConfig<Pipeline>({
    entityName: 'Pipeline',
    entityNameKey: 'menu.pipeline',
    entityNamePlural: 'Pipelines',
    description: 'Workflow pipelines and the states entities move through.',
    titleKey: 'page.pipelines.title',
    descriptionKey: 'page.pipelines.description',
    apiEndpoint: '/api/pipelines',
    permissionPrefix: 'pipeline',
    exportEndpoint: '/api/pipelines/export',
    queryKey: ['pipelines'],
    identifierKey: 'ulid',
    breadcrumbs: [
        {
            title: 'Pipelines',
            titleKey: 'page.pipelines.title',
            href: '/pipelines',
        },
    ],
    initialFilters: { search: '', entity_type: '', is_active: '' },
    columns: pipelineColumns,
    filterFields: createPipelineFilterFields(),
    formComponent: PipelineForm,
    formType: 'complex',
    entityNameForSearch: 'pipeline',
    viewModalComponent: PipelineViewModal,
    getDeleteMessage: (item: { name?: string }) =>
        `This action cannot be undone. This will permanently delete the pipeline "${item.name}".`,
});

import { approvalFlowColumns } from '@/components/approval-flows/ApprovalFlowColumns';
import { createApprovalFlowFilterFields } from '@/components/approval-flows/ApprovalFlowFilters';
import { ApprovalFlowForm } from '@/components/approval-flows/ApprovalFlowForm';
import { ApprovalFlowViewModal } from '@/components/approval-flows/ApprovalFlowViewModal';

import { type ApprovalFlow } from '@/types/approval';

export const approvalFlowConfig = createComplexEntityConfig<ApprovalFlow>({
    entityName: 'Approval Flow',
    entityNameKey: 'menu.approval_flow',
    entityNamePlural: 'Approval Flows',
    description: 'Approval definitions with ordered steps and approvers.',
    titleKey: 'page.approval_flows.title',
    descriptionKey: 'page.approval_flows.description',
    apiEndpoint: '/api/approval-flows',
    permissionPrefix: 'approval_flow',
    exportEndpoint: '/api/approval-flows/export',
    queryKey: ['approval-flows'],
    identifierKey: 'ulid',
    breadcrumbs: [
        {
            title: 'Approval Flows',
            titleKey: 'page.approval_flows.title',
            href: '/approval-flows',
        },
    ],
    initialFilters: { search: '', approvable_type: '', is_active: '' },
    columns: approvalFlowColumns,
    filterFields: createApprovalFlowFilterFields(),
    formComponent: ApprovalFlowForm,
    formType: 'complex',
    entityNameForSearch: 'approval flow',
    viewModalComponent: ApprovalFlowViewModal,
    getDeleteMessage: (item: { name?: string }) =>
        `This action cannot be undone. This will permanently delete the approval flow "${item.name}".`,
});

import { apPaymentColumns } from '@/components/ap-payments/ApPaymentColumns';
import { createApPaymentFilterFields } from '@/components/ap-payments/ApPaymentFilters';
import { ApPaymentForm } from '@/components/ap-payments/ApPaymentForm';
import { ApPaymentViewModal } from '@/components/ap-payments/ApPaymentViewModal';
import { approvalDelegationColumns } from '@/components/approval-delegations/ApprovalDelegationColumns';
import { createApprovalDelegationFilterFields } from '@/components/approval-delegations/ApprovalDelegationFilters';
import { ApprovalDelegationForm } from '@/components/approval-delegations/ApprovalDelegationForm';
import { ApprovalDelegationViewModal } from '@/components/approval-delegations/ApprovalDelegationViewModal';
import { supplierBillColumns } from '@/components/supplier-bills/SupplierBillColumns';
import { createSupplierBillFilterFields } from '@/components/supplier-bills/SupplierBillFilters';
import { SupplierBillForm } from '@/components/supplier-bills/SupplierBillForm';
import { SupplierBillViewModal } from '@/components/supplier-bills/SupplierBillViewModal';

import { type ApPayment } from '@/types/ap-payment';
import { type ApprovalDelegation } from '@/types/approval-delegation';
import { type SupplierBill } from '@/types/supplier-bill';

export const supplierBillConfig = createComplexEntityConfig<SupplierBill>({
    entityName: 'Supplier Bill',
    entityNameKey: 'crud_entity.supplier_bill',
    entityNamePlural: 'Supplier Bills',
    description: 'Supplier invoices that create accounts payable.',
    apiEndpoint: '/api/supplier-bills',
    exportEndpoint: '/api/supplier-bills/export',
    queryKey: ['supplier-bills'],
    titleKey: 'menu.supplier_bill',
    descriptionKey: 'page.supplier_bills.description',
    breadcrumbs: [
        {
            title: 'Supplier Bills',
            titleKey: 'menu.supplier_bill',
            href: '/supplier-bills',
        },
    ],
    initialFilters: {
        search: '',
        supplier_id: '',
        branch_id: '',
        status: '',
        currency: '',
        bill_date_from: '',
        bill_date_to: '',
        due_date_from: '',
        due_date_to: '',
    },
    columns: supplierBillColumns,
    defaultColumnVisibility: {
        branch: false,
        currency: false,
        bill_date: false,
    },
    filterFields: createSupplierBillFilterFields(),
    formComponent: SupplierBillForm,
    formType: 'complex',
    entityNameForSearch: 'supplier bill',
    viewModalComponent: SupplierBillViewModal,
    getDeleteMessage: (bill: { bill_number?: string | null }) =>
        `This action cannot be undone. This will delete supplier bill ${bill.bill_number || ''}.`,
    permissionPrefix: 'supplier_bill',
    identifierKey: 'ulid',
});

export const apPaymentConfig = createComplexEntityConfig<ApPayment>({
    entityName: 'AP Payment',
    entityNameKey: 'crud_entity.ap_payment',
    entityNamePlural: 'AP Payments',
    description: 'Payments to suppliers allocated against outstanding bills.',
    apiEndpoint: '/api/ap-payments',
    exportEndpoint: '/api/ap-payments/export',
    queryKey: ['ap-payments'],
    loadDetailOnEdit: true,
    detailLoadErrorMessage:
        'Failed to load AP payment details. Please try again.',
    titleKey: 'menu.ap_payment',
    descriptionKey: 'page.ap_payments.description',
    breadcrumbs: [
        {
            title: 'AP Payments',
            titleKey: 'menu.ap_payment',
            href: '/ap-payments',
        },
    ],
    initialFilters: {
        search: '',
        supplier_id: '',
        branch_id: '',
        status: '',
        payment_method: '',
        currency: '',
        payment_date_from: '',
        payment_date_to: '',
    },
    columns: apPaymentColumns,
    defaultColumnVisibility: {
        branch: false,
        currency: false,
        payment_method: false,
        total_unallocated: false,
    },
    filterFields: createApPaymentFilterFields(),
    formComponent: ApPaymentForm,
    formType: 'complex',
    entityNameForSearch: 'AP payment',
    viewModalComponent: ApPaymentViewModal,
    getDeleteMessage: (payment: { payment_number?: string | null }) =>
        `This action cannot be undone. This will delete AP payment ${payment.payment_number || ''}.`,
    permissionPrefix: 'ap_payment',
    identifierKey: 'ulid',
});

export const approvalDelegationConfig =
    createComplexEntityConfig<ApprovalDelegation>({
        entityName: 'Approval Delegation',
        entityNameKey: 'menu.approval_delegation',
        entityNamePlural: 'Approval Delegations',
        description:
            'Delegations that let another user approve on your behalf for a period.',
        titleKey: 'page.approval_delegations.title',
        descriptionKey: 'page.approval_delegations.description',
        apiEndpoint: '/api/approval-delegations',
        permissionPrefix: 'approval_delegation',
        exportEndpoint: '/api/approval-delegations/export',
        queryKey: ['approval-delegations'],
        identifierKey: 'ulid',
        breadcrumbs: [
            {
                title: 'Approval Delegations',
                titleKey: 'page.approval_delegations.title',
                href: '/approval-delegations',
            },
        ],
        initialFilters: {
            search: '',
            delegator_user_id: '',
            delegate_user_id: '',
            is_active: '',
            start_date_from: '',
            start_date_to: '',
        },
        columns: approvalDelegationColumns,
        filterFields: createApprovalDelegationFilterFields(),
        formComponent: ApprovalDelegationForm,
        formType: 'complex',
        entityNameForSearch: 'approval delegation',
        viewModalComponent: ApprovalDelegationViewModal,
        getDeleteMessage: () =>
            `This action cannot be undone. This will permanently delete the selected approval delegation.`,
    });

import { deliveryOrderColumns } from '@/components/sales/DeliveryOrderColumns';
import { createDeliveryOrderFilterFields } from '@/components/sales/DeliveryOrderFilters';
import { DeliveryOrderFormDialog } from '@/components/sales/DeliveryOrderFormDialog';
import { DeliveryOrderViewModal } from '@/components/sales/DeliveryOrderViewModal';
import { salesOrderColumns } from '@/components/sales/SalesOrderColumns';
import { createSalesOrderFilterFields } from '@/components/sales/SalesOrderFilters';
import { SalesOrderFormDialog } from '@/components/sales/SalesOrderFormDialog';
import { SalesOrderViewModal } from '@/components/sales/SalesOrderViewModal';
import { salesQuotationColumns } from '@/components/sales/SalesQuotationColumns';
import { createSalesQuotationFilterFields } from '@/components/sales/SalesQuotationFilters';
import { SalesQuotationFormDialog } from '@/components/sales/SalesQuotationFormDialog';
import { SalesQuotationViewModal } from '@/components/sales/SalesQuotationViewModal';
import { salesReturnColumns } from '@/components/sales/SalesReturnColumns';
import { createSalesReturnFilterFields } from '@/components/sales/SalesReturnFilters';
import { SalesReturnFormDialog } from '@/components/sales/SalesReturnFormDialog';
import { SalesReturnViewModal } from '@/components/sales/SalesReturnViewModal';
import { type DeliveryOrder } from '@/types/delivery-order';
import { type SalesOrder } from '@/types/sales-order';
import { type SalesQuotation } from '@/types/sales-quotation';
import { type SalesReturn } from '@/types/sales-return';

// Import AR module components
import { customerInvoiceColumns } from '@/components/customer-invoices/CustomerInvoiceColumns';
import { createCustomerInvoiceFilterFields } from '@/components/customer-invoices/CustomerInvoiceFilters';
import { CustomerInvoiceForm } from '@/components/customer-invoices/CustomerInvoiceForm';
import { CustomerInvoicePayAction } from '@/components/customer-invoices/CustomerInvoicePayAction';
import { CustomerInvoiceViewModal } from '@/components/customer-invoices/CustomerInvoiceViewModal';
import { canPayInvoice } from '@/components/payments/PayInvoiceDialog';
import { type CustomerInvoice } from '@/types/customer-invoice';

import { arReceiptColumns } from '@/components/ar-receipts/ArReceiptColumns';
import { createArReceiptFilterFields } from '@/components/ar-receipts/ArReceiptFilters';
import { ArReceiptForm } from '@/components/ar-receipts/ArReceiptForm';
import { ArReceiptViewModal } from '@/components/ar-receipts/ArReceiptViewModal';
import { type ArReceipt } from '@/types/ar-receipt';

import { creditNoteColumns } from '@/components/credit-notes/CreditNoteColumns';
import { createCreditNoteFilterFields } from '@/components/credit-notes/CreditNoteFilters';
import { CreditNoteForm } from '@/components/credit-notes/CreditNoteForm';
import { CreditNoteViewModal } from '@/components/credit-notes/CreditNoteViewModal';
import { type CreditNote } from '@/types/credit-note';

export const customerInvoiceConfig = createComplexEntityConfig<CustomerInvoice>(
    {
        entityName: 'Customer Invoice',
        entityNameKey: 'crud_entity.customer_invoice',
        entityNamePlural: 'Customer Invoices',
        description: 'Customer invoices that create accounts receivable.',
        apiEndpoint: '/api/customer-invoices',
        exportEndpoint: '/api/customer-invoices/export',
        queryKey: ['customer-invoices'],
        identifierKey: 'ulid',
        titleKey: 'menu.customer_invoice',
        descriptionKey: 'page.customer_invoices.description',
        breadcrumbs: [
            {
                title: 'Customer Invoices',
                titleKey: 'menu.customer_invoice',
                href: '/customer-invoices',
            },
        ],
        initialFilters: {
            search: '',
            customer_id: '',
            branch_id: '',
            status: '',
            currency: '',
            invoice_date_from: '',
            invoice_date_to: '',
            due_date_from: '',
            due_date_to: '',
        },
        columns: customerInvoiceColumns,
        defaultColumnVisibility: {
            branch: false,
            currency: false,
            invoice_date: false,
        },
        filterFields: createCustomerInvoiceFilterFields(),
        formComponent: CustomerInvoiceForm,
        formType: 'complex',
        entityNameForSearch: 'customer invoice',
        viewModalComponent: CustomerInvoiceViewModal,
        // Menu `...` kartu mobile 1:1 dengan desktop: aksi bayar online ikut di sini (checklist 11f).
        // Guard `canPayInvoice` mencegah menu aksi kosong pada faktur lunas/draf/non-IDR.
        getExtraActionItems: (item: CustomerInvoice) =>
            canPayInvoice(item)
                ? [
                      React.createElement(CustomerInvoicePayAction, {
                          key: 'pay-online',
                          item,
                      }),
                  ]
                : [],
        getDeleteMessage: (item: { invoice_number?: string | null }) =>
            `This action cannot be undone. This will permanently delete invoice ${item.invoice_number}.`,
        permissionPrefix: 'customer_invoice',
    },
);

export const salesQuotationConfig = createComplexEntityConfig<SalesQuotation>({
    entityName: 'Sales Quotations',
    entityNameKey: 'menu.sales_quotation',
    entityNamePlural: 'Sales Quotations',
    description: 'Priced offers sent to customers before a sales order.',
    apiEndpoint: '/api/sales-quotations',
    exportEndpoint: '',
    queryKey: ['sales-quotations'],
    draftPrefillType: 'sales_quotation',
    identifierKey: 'ulid',
    loadDetailOnEdit: true,
    detailLoadErrorMessage:
        'Failed to load sales quotation details. Please try again.',
    titleKey: 'menu.sales_quotation',
    descriptionKey: 'page.sales_quotations.description',
    breadcrumbs: [
        {
            title: 'Sales Quotations',
            titleKey: 'menu.sales_quotation',
            href: '/sales-quotations',
        },
    ],
    initialFilters: {
        search: '',
        customer_id: '',
        branch_id: '',
        status: '',
    },
    columns: salesQuotationColumns,
    defaultColumnVisibility: {
        branch: false,
    },
    filterFields: createSalesQuotationFilterFields(),
    formComponent: SalesQuotationFormDialog,
    formType: 'complex',
    entityNameForSearch: 'sales quotation',
    viewModalComponent: SalesQuotationViewModal,
    getDeleteMessage: (item: { quotation_number?: string | null }) =>
        `This action cannot be undone. This will permanently delete quotation ${item.quotation_number}.`,
    permissionPrefix: 'sales_quotation',
});

export const salesOrderConfig = createComplexEntityConfig<SalesOrder>({
    entityName: 'Sales Orders',
    entityNameKey: 'menu.sales_order',
    entityNamePlural: 'Sales Orders',
    description:
        'Confirmed customer orders for goods and services, with milestone billing.',
    apiEndpoint: '/api/sales-orders',
    exportEndpoint: '',
    queryKey: ['sales-orders'],
    draftPrefillType: 'sales_order',
    identifierKey: 'ulid',
    loadDetailOnEdit: true,
    detailLoadErrorMessage:
        'Failed to load sales order details. Please try again.',
    titleKey: 'menu.sales_order',
    descriptionKey: 'page.sales_orders.description',
    breadcrumbs: [
        {
            title: 'Sales Orders',
            titleKey: 'menu.sales_order',
            href: '/sales-orders',
        },
    ],
    initialFilters: {
        search: '',
        customer_id: '',
        branch_id: '',
        status: '',
    },
    columns: salesOrderColumns,
    defaultColumnVisibility: {
        branch: false,
    },
    filterFields: createSalesOrderFilterFields(),
    formComponent: SalesOrderFormDialog,
    formType: 'complex',
    entityNameForSearch: 'sales order',
    viewModalComponent: SalesOrderViewModal,
    getDeleteMessage: (item: { order_number?: string | null }) =>
        `This action cannot be undone. This will permanently delete order ${item.order_number}.`,
    permissionPrefix: 'sales_order',
});

export const deliveryOrderConfig = createComplexEntityConfig<DeliveryOrder>({
    entityName: 'Delivery Orders',
    entityNameKey: 'menu.delivery_order',
    entityNamePlural: 'Delivery Orders',
    description:
        'Goods issued from a warehouse against a sales order, with COGS posting.',
    apiEndpoint: '/api/delivery-orders',
    exportEndpoint: '',
    queryKey: ['delivery-orders'],
    identifierKey: 'ulid',
    loadDetailOnEdit: true,
    detailLoadErrorMessage:
        'Failed to load delivery order details. Please try again.',
    titleKey: 'menu.delivery_order',
    descriptionKey: 'page.delivery_orders.description',
    breadcrumbs: [
        {
            title: 'Delivery Orders',
            titleKey: 'menu.delivery_order',
            href: '/delivery-orders',
        },
    ],
    initialFilters: {
        search: '',
        branch_id: '',
        status: '',
        customer_id: '',
    },
    columns: deliveryOrderColumns,
    defaultColumnVisibility: {
        branch: false,
    },
    filterFields: createDeliveryOrderFilterFields(),
    formComponent: DeliveryOrderFormDialog,
    formType: 'complex',
    entityNameForSearch: 'delivery order',
    viewModalComponent: DeliveryOrderViewModal,
    getDeleteMessage: (item: { delivery_number?: string | null }) =>
        `This action cannot be undone. This will permanently delete delivery order ${item.delivery_number}.`,
    permissionPrefix: 'delivery_order',
});

export const salesReturnConfig = createComplexEntityConfig<SalesReturn>({
    entityName: 'Sales Returns',
    entityNameKey: 'menu.sales_return',
    entityNamePlural: 'Sales Returns',
    description:
        'Customer returns against a delivery order, with stock, COGS, and credit note posting.',
    apiEndpoint: '/api/sales-returns',
    exportEndpoint: '',
    queryKey: ['sales-returns'],
    identifierKey: 'ulid',
    loadDetailOnEdit: true,
    detailLoadErrorMessage:
        'Failed to load sales return details. Please try again.',
    titleKey: 'menu.sales_return',
    descriptionKey: 'page.sales_returns.description',
    breadcrumbs: [
        {
            title: 'Sales Returns',
            titleKey: 'menu.sales_return',
            href: '/sales-returns',
        },
    ],
    initialFilters: {
        search: '',
        branch_id: '',
        status: '',
    },
    columns: salesReturnColumns,
    defaultColumnVisibility: {
        branch: false,
    },
    filterFields: createSalesReturnFilterFields(),
    formComponent: SalesReturnFormDialog,
    formType: 'complex',
    entityNameForSearch: 'sales return',
    viewModalComponent: SalesReturnViewModal,
    getDeleteMessage: (item: { return_number?: string | null }) =>
        `This action cannot be undone. This will permanently delete sales return ${item.return_number ?? ''}.`,
    permissionPrefix: 'sales_return',
});

export const arReceiptConfig = createComplexEntityConfig<ArReceipt>({
    entityName: 'AR Receipt',
    entityNameKey: 'crud_entity.ar_receipt',
    entityNamePlural: 'AR Receipts',
    description: 'Customer payments allocated against outstanding invoices.',
    apiEndpoint: '/api/ar-receipts',
    exportEndpoint: '/api/ar-receipts/export',
    queryKey: ['ar-receipts'],
    identifierKey: 'ulid',
    loadDetailOnEdit: true,
    detailLoadErrorMessage:
        'Failed to load AR receipt details. Please try again.',
    titleKey: 'menu.ar_receipt',
    descriptionKey: 'page.ar_receipts.description',
    breadcrumbs: [
        {
            title: 'AR Receipts',
            titleKey: 'menu.ar_receipt',
            href: '/ar-receipts',
        },
    ],
    initialFilters: {
        search: '',
        customer_id: '',
        branch_id: '',
        status: '',
        payment_method: '',
        currency: '',
        receipt_date_from: '',
        receipt_date_to: '',
    },
    columns: arReceiptColumns,
    defaultColumnVisibility: {
        branch: false,
        currency: false,
        payment_method: false,
        total_unallocated: false,
    },
    filterFields: createArReceiptFilterFields(),
    formComponent: ArReceiptForm,
    formType: 'complex',
    entityNameForSearch: 'ar receipt',
    viewModalComponent: ArReceiptViewModal,
    getDeleteMessage: (item: { receipt_number?: string | null }) =>
        `This action cannot be undone. This will permanently delete receipt ${item.receipt_number}.`,
    permissionPrefix: 'ar_receipt',
});

export const creditNoteConfig = createComplexEntityConfig<CreditNote>({
    entityName: 'Credit Note',
    entityNameKey: 'crud_entity.credit_note',
    entityNamePlural: 'Credit Notes',
    description: 'Credit notes that reduce customer invoice balances.',
    apiEndpoint: '/api/credit-notes',
    permissionPrefix: 'credit_note',
    exportEndpoint: '/api/credit-notes/export',
    queryKey: ['credit-notes'],
    identifierKey: 'ulid',
    titleKey: 'menu.credit_note',
    descriptionKey: 'page.credit_notes.description',
    breadcrumbs: [
        {
            title: 'Credit Notes',
            titleKey: 'menu.credit_note',
            href: '/credit-notes',
        },
    ],
    initialFilters: {
        search: '',
        customer_id: '',
        branch_id: '',
        reason: '',
        status: '',
        credit_note_date_from: '',
        credit_note_date_to: '',
    },
    columns: creditNoteColumns,
    defaultColumnVisibility: {
        reason: false,
    },
    filterFields: createCreditNoteFilterFields(),
    formComponent: CreditNoteForm,
    formType: 'complex',
    entityNameForSearch: 'credit note',
    viewModalComponent: CreditNoteViewModal,
    getDeleteMessage: (item: { credit_note_number?: string | null }) =>
        `This action cannot be undone. This will permanently delete credit note ${item.credit_note_number}.`,
});

import { budgetColumns } from '@/components/budgets/BudgetColumns';
import { createBudgetFilterFields } from '@/components/budgets/BudgetFilters';
import { BudgetForm } from '@/components/budgets/BudgetForm';
import { BudgetViewModal } from '@/components/budgets/BudgetViewModal';
import { recurringJournalColumns } from '@/components/recurring-journals/RecurringJournalColumns';
import { createRecurringJournalFilterFields } from '@/components/recurring-journals/RecurringJournalFilters';
import { RecurringJournalForm } from '@/components/recurring-journals/RecurringJournalForm';
import { RecurringJournalViewModal } from '@/components/recurring-journals/RecurringJournalViewModal';
import { type Budget } from '@/types/budget';
import { type RecurringJournal } from '@/types/recurring-journal';

export const recurringJournalConfig =
    createComplexEntityConfig<RecurringJournal>({
        entityName: 'Recurring Journal',
        entityNameKey: 'crud_entity.recurring_journal',
        entityNamePlural: 'Recurring Journals',
        description: 'Templates for journals that repeat on a schedule.',
        apiEndpoint: '/api/recurring-journals',
        permissionPrefix: 'recurring_journal',
        exportEndpoint: '/api/recurring-journals/export',
        queryKey: ['recurring-journals'],
        identifierKey: 'ulid',
        titleKey: 'menu.recurring_journal',
        descriptionKey: 'page.recurring_journals.description',
        breadcrumbs: [
            {
                title: 'Recurring Journals',
                titleKey: 'menu.recurring_journal',
                href: '/recurring-journals',
            },
        ],
        initialFilters: { search: '', frequency: '', is_active: '' },
        columns: recurringJournalColumns,
        defaultColumnVisibility: {
            created_at: false,
        },
        filterFields: createRecurringJournalFilterFields(),
        formComponent: RecurringJournalForm,
        formType: 'complex',
        entityNameForSearch: 'recurring journal',
        viewModalComponent: RecurringJournalViewModal,
        getDeleteMessage: (item: { name?: string }) =>
            `This action cannot be undone. This will permanently delete recurring journal ${item.name}.`,
    });

import { bankReconciliationColumns } from '@/components/bank-reconciliations/BankReconciliationColumns';
import { createBankReconciliationFilterFields } from '@/components/bank-reconciliations/BankReconciliationFilters';
import { BankReconciliationForm } from '@/components/bank-reconciliations/BankReconciliationForm';
import { BankReconciliationViewModal } from '@/components/bank-reconciliations/BankReconciliationViewModal';
import { type BankReconciliation } from '@/types/bank-reconciliation';

export const bankReconciliationConfig =
    createComplexEntityConfig<BankReconciliation>({
        entityName: 'Bank Reconciliation',
        entityNameKey: 'crud_entity.bank_reconciliation',
        entityNamePlural: 'Bank Reconciliations',
        description:
            'Match bank statement balances with the books for each account.',
        apiEndpoint: '/api/bank-reconciliations',
        permissionPrefix: 'bank_reconciliation',
        exportEndpoint: '/api/bank-reconciliations/export',
        queryKey: ['bank-reconciliations'],
        identifierKey: 'ulid',
        titleKey: 'menu.bank_reconciliation',
        descriptionKey: 'page.bank_reconciliations.description',
        breadcrumbs: [
            {
                title: 'Bank Reconciliations',
                titleKey: 'menu.bank_reconciliation',
                href: '/bank-reconciliations',
            },
        ],
        initialFilters: { search: '', status: '', account_id: '' },
        columns: bankReconciliationColumns,
        filterFields: createBankReconciliationFilterFields(),
        formComponent: BankReconciliationForm,
        formType: 'complex',
        entityNameForSearch: 'bank reconciliation',
        viewModalComponent: BankReconciliationViewModal,
        getDeleteMessage: () =>
            'This action cannot be undone. This will permanently delete this bank reconciliation.',
    });

import { periodClosingColumns } from '@/components/period-closings/PeriodClosingColumns';
import { createPeriodClosingFilterFields } from '@/components/period-closings/PeriodClosingFilters';
import { PeriodClosingForm } from '@/components/period-closings/PeriodClosingForm';
import { PeriodClosingViewModal } from '@/components/period-closings/PeriodClosingViewModal';
import { type PeriodClosing } from '@/types/period-closing';

export const periodClosingConfig = createComplexEntityConfig<PeriodClosing>({
    entityName: 'Period Closing',
    entityNameKey: 'crud_entity.period_closing',
    entityNamePlural: 'Period Closings',
    description: 'Close accounting periods and carry balances forward.',
    apiEndpoint: '/api/period-closings',
    permissionPrefix: 'period_closing',
    exportEndpoint: '/api/period-closings/export',
    queryKey: ['period-closings'],
    identifierKey: 'ulid',
    titleKey: 'menu.period_closing',
    descriptionKey: 'page.period_closings.description',
    breadcrumbs: [
        {
            title: 'Period Closings',
            titleKey: 'menu.period_closing',
            href: '/period-closings',
        },
    ],
    initialFilters: {
        search: '',
        status: '',
        closing_type: '',
        fiscal_year_id: '',
    },
    columns: periodClosingColumns,
    filterFields: createPeriodClosingFilterFields(),
    formComponent: PeriodClosingForm,
    formType: 'complex',
    entityNameForSearch: 'period closing',
    viewModalComponent: PeriodClosingViewModal,
    getDeleteMessage: () =>
        'This action cannot be undone. This will permanently delete this period closing.',
});

import { reportConfigurationColumns } from '@/components/report-configurations/ReportConfigurationColumns';
import { createReportConfigurationFilterFields } from '@/components/report-configurations/ReportConfigurationFilters';
import { ReportConfigurationForm } from '@/components/report-configurations/ReportConfigurationForm';
import { ReportConfigurationViewModal } from '@/components/report-configurations/ReportConfigurationViewModal';
import { type ReportConfiguration } from '@/types/report-configuration';

export const reportConfigurationConfig =
    createComplexEntityConfig<ReportConfiguration>({
        entityName: 'Report Configuration',
        entityNameKey: 'menu.report_configuration',
        entityNamePlural: 'Report Configurations',
        description:
            'Settings that define how each report is generated and displayed.',
        apiEndpoint: '/api/report-configurations',
        permissionPrefix: 'report_configuration',
        exportEndpoint: '/api/report-configurations/export',
        queryKey: ['report-configurations'],
        identifierKey: 'ulid',
        titleKey: 'page.report_configurations.title',
        descriptionKey: 'page.report_configurations.description',
        breadcrumbs: [
            {
                title: 'Report Configurations',
                titleKey: 'page.report_configurations.title',
                href: '/report-configurations',
            },
        ],
        initialFilters: { search: '', report_type: '', is_active: '' },
        columns: reportConfigurationColumns,
        filterFields: createReportConfigurationFilterFields(),
        formComponent: ReportConfigurationForm,
        formType: 'complex',
        entityNameForSearch: 'report configuration',
        viewModalComponent: ReportConfigurationViewModal,
        getDeleteMessage: (item: { name?: string }) =>
            `This action cannot be undone. This will permanently delete report configuration ${item.name}.`,
    });

export const budgetConfig = createComplexEntityConfig<Budget>({
    entityName: 'Budget',
    entityNameKey: 'crud_entity.budget',
    entityNamePlural: 'Budgets',
    description: 'Budget plans per account with period breakdown.',
    apiEndpoint: '/api/budgets',
    permissionPrefix: 'budget',
    exportEndpoint: '/api/budgets/export',
    queryKey: ['budgets'],
    identifierKey: 'ulid',
    titleKey: 'menu.budget',
    descriptionKey: 'page.budgets.description',
    breadcrumbs: [
        { title: 'Budgets', titleKey: 'menu.budget', href: '/budgets' },
    ],
    initialFilters: {
        search: '',
        status: '',
        fiscal_year_id: '',
        budget_type: '',
    },
    columns: budgetColumns,
    filterFields: createBudgetFilterFields(),
    formComponent: BudgetForm,
    formType: 'complex',
    entityNameForSearch: 'budget',
    viewModalComponent: BudgetViewModal,
    getDeleteMessage: (item: { name?: string }) =>
        `This action cannot be undone. This will permanently delete budget "${item.name}".`,
});

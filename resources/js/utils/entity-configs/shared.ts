import { createSimpleEntityForm } from '@/components/common/EntityForm';
import { createSimpleEntityFilterFields } from '@/components/common/filters';
import { SimpleEntityViewModal } from '@/components/common/SimpleEntityViewModal';
import { createSimpleEntityColumns } from '@/utils/columns';
import * as React from 'react';
import type {
    ComplexEntityConfigOptions,
    CustomEntityConfig,
    SimpleEntityConfigOptions,
} from './types';

export const createGenericDeleteMessage =
    (entityName: string) => (item: { name?: string }) => {
        const normalizedName = entityName.toLowerCase();
        const subject = item.name || `this ${normalizedName}`;

        return `This action cannot be undone. This will permanently delete ${subject}'s ${normalizedName} record.`;
    };

// Configuration builder options
export function createSimpleEntityViewModal(entityName: string) {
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
export function createSimpleEntityConfig<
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
export function createComplexEntityConfig<T = Record<string, unknown>>(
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

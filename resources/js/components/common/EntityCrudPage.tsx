'use client';

import { CrudPage } from '@/components/common/CrudPage';
import { DataTable } from '@/components/common/DataTableCore';
import { buildEntityCustomFieldColumns } from '@/components/custom-fields/buildEntityCustomFieldColumns';
import { useEntityCustomFieldDefinitions } from '@/components/custom-fields/useEntityCustomFieldDefinitions';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import {
    type AssistantDraftType,
    type DraftActionItem,
} from '@/lib/assistant-draft-prefill';
import type { CustomFieldEntity } from '@/types/custom-field';
import type { CustomEntityConfig } from '@/utils/entity-configs/types';
import type { ColumnDef, SortingState } from '@tanstack/react-table';
import React, { useMemo } from 'react';

// Form component types
export type FormComponentType = 'simple' | 'complex';

// Configuration interface for the CRUD page factory
export type EntityCrudConfig<T extends object = object> =
    CustomEntityConfig<T> & {
        toolbarActions?: React.ReactNode;
        /** Kolom yang disembunyikan default agar kolom kunci muat di 1440px. */
        defaultColumnVisibility?: Record<string, boolean>;
        defaultSorting?: SortingState;
        /** Item menu aksi tambahan per baris (di atas View/Edit/Delete). */
        getExtraActionItems?: (item: T) => React.ReactNode[];
        draftPrefillType?: AssistantDraftType;
    };

type DataTableProps = React.ComponentProps<typeof DataTable>;
type CustomFieldRow = { custom_fields?: Record<string, unknown> | null };

function createCustomFieldDataTable(entity: CustomFieldEntity) {
    return function CustomFieldDataTable(props: DataTableProps) {
        const { t } = useTranslation();
        const { definitions, isEnabled } =
            useEntityCustomFieldDefinitions(entity);
        const labels = {
            yes: t('form_fields.custom_fields.yes'),
            no: t('form_fields.custom_fields.no'),
        };

        const columns =
            isEnabled && definitions.length > 0
                ? insertBeforeActions(
                      props.columns,
                      buildEntityCustomFieldColumns<CustomFieldRow>(
                          definitions,
                          labels,
                      ) as ColumnDef<unknown>[],
                  )
                : props.columns;

        return <DataTable {...props} columns={columns} />;
    };
}

function insertBeforeActions<T>(
    columns: ColumnDef<T>[],
    extra: ColumnDef<T>[],
): ColumnDef<T>[] {
    const last = columns[columns.length - 1];
    if (last === undefined) {
        return [...extra];
    }

    return [...columns.slice(0, -1), ...extra, last];
}

type CrudFormProps<T extends object> = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    item?: T | null;
    onSubmit: (data: unknown) => void;
    isLoading: boolean;
    draftPrefill: DraftActionItem | null;
};

// Simplified form props mapper
function createFormPropsMapper<T extends object>(config: EntityCrudConfig<T>) {
    return (crudProps: CrudFormProps<T>) => {
        const baseProps = {
            open: crudProps.open,
            onOpenChange: crudProps.onOpenChange,
            onSubmit: crudProps.onSubmit,
            isLoading: crudProps.isLoading,
            ...(crudProps.draftPrefill !== null && {
                draftPrefill: crudProps.draftPrefill,
            }),
        };
        const itemWithName = crudProps.item as { name?: unknown } | null;

        if (config.formType === 'simple') {
            return {
                ...baseProps,
                entity:
                    itemWithName && typeof itemWithName.name === 'string'
                        ? { name: itemWithName.name }
                        : null,
                entityName: config.entityName,
            };
        } else {
            // For complex forms, use the entity name in lowercase as the prop key
            const entityKey = config.entityName.toLowerCase();
            return {
                ...baseProps,
                [entityKey]: crudProps.item,
                entity: crudProps.item,
                item: crudProps.item,
            };
        }
    };
}

/**
 * Creates a CRUD page component based on the provided entity configuration.
 *
 * This factory function creates a complete CRUD interface using the configuration
 * provided. The configuration includes all necessary components, columns, filters,
 * and form handling.
 *
 * @param config - The entity configuration containing all metadata and components
 * @returns A React component function that renders the complete CRUD page
 *
 * @example
 * ```tsx
 * // Simple entity (departments, positions)
 * export default createEntityCrudPage(departmentConfig);
 *
 * // Complex entity (employees)
 * export default createEntityCrudPage(employeeConfig);
 * ```
 */
export function createEntityCrudPage<T extends object>(
    config: EntityCrudConfig<T>,
): () => React.JSX.Element {
    // Validate input configuration
    if (!config) {
        throw new Error('Entity configuration is required');
    }

    if (!config.entityName || !config.apiEndpoint) {
        throw new Error(
            'Entity configuration must include entityName and apiEndpoint',
        );
    }

    if (!config.formType) {
        throw new Error('Entity configuration must include formType');
    }

    const customFieldDataTable = config.customFieldsEntity
        ? createCustomFieldDataTable(config.customFieldsEntity)
        : DataTable;

    // Create the page component using the configuration
    const EntityCrudPage = (): React.JSX.Element => {
        const { can } = usePermissions();
        const prefix = config.permissionPrefix;
        const canCreate = prefix ? can(`${prefix}.create`) : true;
        const canEdit = prefix ? can(`${prefix}.edit`) : true;
        const canDelete = prefix ? can(`${prefix}.delete`) : true;
        const actionAccess = useMemo(
            () => ({ canCreate, canEdit, canDelete }),
            [canCreate, canEdit, canDelete],
        );

        try {
            return (
                <CrudPage
                    config={{
                        entityName: config.entityName,
                        entityNameKey: config.entityNameKey,
                        entityNamePlural: config.entityNamePlural,
                        description: config.description,
                        titleKey: config.titleKey,
                        descriptionKey: config.descriptionKey,
                        actionAccess,
                        apiEndpoint: config.apiEndpoint,
                        queryKey: [...config.queryKey],
                        identifierKey: config.identifierKey,
                        breadcrumbs: [...config.breadcrumbs],
                        initialFilters: config.initialFilters,
                        loadDetailOnEdit: config.loadDetailOnEdit,
                        detailLoadErrorMessage: config.detailLoadErrorMessage,
                        draftPrefillType: config.draftPrefillType,

                        DataTableComponent: customFieldDataTable,
                        FormComponent: config.formComponent,

                        mapDataTableProps: (props) => ({
                            ...props,
                            columns: config.columns,
                            exportEndpoint: config.exportEndpoint,
                            filterFields: config.filterFields,
                            entityName: config.entityNameForSearch,
                            onView: props.onView,
                            extraToolbarActions: config.toolbarActions,
                            getExtraActionItems: config.getExtraActionItems,
                            defaultColumnVisibility:
                                config.defaultColumnVisibility,
                            defaultSorting: config.defaultSorting,
                        }),

                        mapFormProps: createFormPropsMapper(config),

                        ViewModalComponent: config.viewModalComponent,

                        getDeleteMessage: config.getDeleteMessage,
                    }}
                />
            );
        } catch (error) {
            console.error(
                `Error rendering CRUD page for ${config.entityName}:`,
                error,
            );
            throw error;
        }
    };

    // Add display name for better debugging
    EntityCrudPage.displayName = `${config.entityName}CrudPage`;

    return EntityCrudPage;
}

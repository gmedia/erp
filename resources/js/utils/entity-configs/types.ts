import type { FormComponentType } from '@/components/common/EntityCrudPage';
import type { FieldDescriptor } from '@/components/common/filters';
import type { TranslatableLabel } from '@/components/common/TranslatedText';
import type { FilterState } from '@/hooks/useCrudFilters';
import type { AssistantDraftType } from '@/lib/assistant-draft-prefill';
import type { OfflineOperationKey } from '@/lib/offline/operations';
import type { BreadcrumbItem } from '@/types';
import type { EntityWithId } from '@/types/entity';
import type { ColumnDef, SortingState } from '@tanstack/react-table';
import type * as React from 'react';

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

// Helper function to create generic delete messages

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

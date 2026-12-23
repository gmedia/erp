'use client';

import {
    CrudTabPanel,
    type CrudTabFormProps,
} from '@/components/common/CrudTabPanel';
import { type TranslatableLabel } from '@/components/common/TranslatedText';
import { type FilterState } from '@/hooks/useCrudFilters';
import { type TaxGroup, type TaxRule } from '@/types/tax';
import { type ColumnDef } from '@tanstack/react-table';

type TaxMasterItem = TaxGroup | TaxRule;

interface TaxMasterTabPanelProps<T extends TaxMasterItem, FormData> {
    columns: ColumnDef<T>[];
    apiEndpoint: string;
    queryKey: string[];
    entityName: string;
    toastEntityName: string;
    searchPlaceholder: TranslatableLabel;
    FormComponent: React.ComponentType<CrudTabFormProps<T, FormData>>;
    toolbarActions?: React.ReactNode;
    initialFilters?: FilterState;
    getDeleteMessage: (item: T) => string;
}

export function TaxMasterTabPanel<T extends TaxMasterItem, FormData>(
    props: Readonly<TaxMasterTabPanelProps<T, FormData>>,
) {
    return (
        <CrudTabPanel<T, FormData> permissionPrefix="tax_master" {...props} />
    );
}

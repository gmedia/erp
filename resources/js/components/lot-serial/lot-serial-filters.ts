import {
    createProductFilterField,
    createSelectFilterField,
    createTextFilterField,
    createWarehouseFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';

export interface LotSerialStatusOption {
    value: string;
    label: { key: string; fallback: string };
}

export function createLotSerialFilterFields(
    searchPlaceholder: { key: string; fallback: string },
    statusOptions?: LotSerialStatusOption[],
): FieldDescriptor[] {
    const fields: FieldDescriptor[] = [
        createTextFilterField(
            'search',
            { key: 'column.search', fallback: 'Search' },
            searchPlaceholder,
        ),
    ];

    if (statusOptions === undefined) {
        return fields;
    }

    return [
        ...fields,
        createProductFilterField(),
        createWarehouseFilterField(),
        createSelectFilterField(
            'status',
            { key: 'column.status', fallback: 'Status' },
            statusOptions,
            { key: 'filter.all_statuses', fallback: 'All statuses' },
        ),
    ];
}

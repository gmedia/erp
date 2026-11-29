import { cn } from '@/lib/utils';
import { type Key, type ReactNode } from 'react';

export interface ViewModalItemsTableColumn<TItem> {
    readonly key: string;
    readonly header: string;
    readonly align?: 'left' | 'right';
    readonly render: (item: TItem) => ReactNode;
}

interface ViewModalItemsTableProps<TItem> {
    readonly items: readonly TItem[] | null | undefined;
    readonly columns: readonly ViewModalItemsTableColumn<TItem>[];
    readonly minWidthClassName: string;
    readonly title?: string;
    readonly getRowKey?: (item: TItem, index: number) => Key;
}

function getHeaderClassName(align: 'left' | 'right' = 'left'): string {
    return align === 'right' ? 'p-2 text-right' : 'p-2 text-left';
}

function getCellClassName(align: 'left' | 'right' = 'left'): string {
    return align === 'right' ? 'p-2 text-right' : 'p-2';
}

export function ViewModalItemsTable<TItem>({
    items,
    columns,
    minWidthClassName,
    title = 'Items',
    getRowKey,
}: Readonly<ViewModalItemsTableProps<TItem>>) {
    const rows = items ?? [];
    const [titleColumn, ...detailColumns] = columns;

    return (
        <div className="space-y-2">
            <h4 className="text-sm font-semibold">{title}</h4>

            <ul
                data-slot="view-modal-items-stacked"
                className="space-y-2 sm:hidden"
            >
                {rows.map((item, index) => (
                    <li
                        key={getRowKey?.(item, index) ?? index}
                        className="rounded-md border p-3"
                    >
                        <div className="text-sm font-semibold break-words">
                            {titleColumn?.render(item) ?? '-'}
                        </div>
                        <dl className="mt-2 space-y-1">
                            {detailColumns.map((column) => (
                                <div
                                    key={column.key}
                                    className="flex items-start justify-between gap-3"
                                >
                                    <dt className="text-xs text-muted-foreground">
                                        {column.header}
                                    </dt>
                                    <dd
                                        className={cn(
                                            'text-sm text-right break-words',
                                            column.align === 'right' &&
                                                'font-medium',
                                        )}
                                    >
                                        {column.render(item)}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    </li>
                ))}
            </ul>

            <div
                data-slot="view-modal-items-table"
                className="hidden overflow-x-auto rounded-md border sm:block"
            >
                <table className={`w-full ${minWidthClassName} text-sm`}>
                    <thead>
                        <tr className="border-b">
                            {columns.map((column) => (
                                <th
                                    key={column.key}
                                    className={getHeaderClassName(column.align)}
                                >
                                    {column.header}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((item, index) => (
                            <tr
                                key={getRowKey?.(item, index) ?? index}
                                className="border-b last:border-b-0"
                            >
                                {columns.map((column) => (
                                    <td
                                        key={column.key}
                                        className={getCellClassName(
                                            column.align,
                                        )}
                                    >
                                        {column.render(item)}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
}

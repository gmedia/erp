'use client';

import { GenericActions } from '@/components/common/ActionsDropdown';
import { DataTablePagination } from '@/components/common/DataTablePagination';
import { DataTableToolbar } from '@/components/common/DataTableToolbar';
import { MobileCardList } from '@/components/common/MobileCardList';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import {
    Table,
    TableBody,
    TableCell,
    TableFooter,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { CustomTableMeta } from '@/utils/columns';
import {
    CellContext,
    ColumnDef,
    OnChangeFn,
    Row,
    RowSelectionState,
    SortingState,
    VisibilityState,
    flexRender,
    getCoreRowModel,
    getSortedRowModel,
    useReactTable,
} from '@tanstack/react-table';

import { useTranslation } from '@/contexts/i18n-context';
import { useIsMobile } from '@/hooks/use-mobile';
import { useExport } from '@/hooks/useExport';
import { cn } from '@/lib/utils';
import * as React from 'react';
import type { TranslatableLabel } from './TranslatedText';
import type { FieldDescriptor } from './filters';

// Tepi kiri kolom sticky: fade ke latar halaman agar kolom yang tertutup
// (scroll horizontal) memudar, bukan terpotong tajam di atas latar datar.
const STICKY_EDGE_SHADOW =
    'before:pointer-events-none before:absolute before:inset-y-0 before:-left-6 before:w-6 before:bg-linear-to-r before:from-transparent before:to-background';
// Sel body aksi wajib berlatar solid: `bg-inherit` mewarisi transparan dari
// <tr>, sehingga teks kolom lain tembus saat tabel di-scroll horizontal.
// `min-w-14` = offset `right-14` kolom total sticky: tanpa lebar minimum ini kolom aksi
// bisa lebih sempit dari offset dan kolom total menimpa header kolom sebelumnya.
type StickySurface = 'background' | 'card';

const STICKY_SURFACE_CLASS: Record<StickySurface, string> = {
    background: 'bg-background',
    card: 'bg-card',
};

const STICKY_ACTIONS_CELL = [
    'sticky right-0 z-20 min-w-14',
    'group-hover:bg-muted group-data-[state=selected]:bg-muted',
].join(' ');
const STICKY_ACTIONS_HEAD = 'sticky right-0 z-30 min-w-14';
const STICKY_GRAND_TOTAL_CELL = `lg:sticky lg:right-14 lg:z-10 min-w-28 bg-background whitespace-nowrap ${STICKY_EDGE_SHADOW}`;
const STICKY_GRAND_TOTAL_HEAD = `lg:sticky lg:right-14 lg:z-20 min-w-28 bg-background whitespace-nowrap ${STICKY_EDGE_SHADOW}`;
// Butir 4: kolom identitas (kolom data pertama setelah checkbox) menempel di
// kiri pada ponsel agar kode/nama baris tetap terlihat saat tabel digeser.
// Latar wajib opak supaya sel lain tidak tembus; bayangan kanan ditambahkan
// oleh <Table> hanya saat scrollLeft > 0 (lihat IDENTITY_EDGE_SHADOW).
const STICKY_IDENTITY_CELL = [
    'max-md:sticky max-md:left-0 max-md:z-20 max-md:bg-background',
    'max-md:group-hover:bg-muted max-md:group-data-[state=selected]:bg-muted',
].join(' ');
const STICKY_IDENTITY_HEAD = [
    'max-md:sticky max-md:left-0 max-md:z-40 max-md:bg-background',
].join(' ');

// Butir 6: sel teks sekunder di ponsel dibatasi dan dipotong rapi agar tidak
// melebarkan tabel. Hanya teks/tautan yang dipotong; badge dan angka dibiarkan.
const MOBILE_CELL_TRUNCATE = [
    'contents max-md:block max-md:max-w-[12rem] max-md:truncate',
    'max-md:[&>div]:max-w-full max-md:[&>div]:truncate',
    'max-md:[&>a]:max-w-full max-md:[&>a]:truncate',
].join(' ');

function isActionsColumn(columnId: string): boolean {
    return columnId === 'actions' || columnId === 'actions_custom';
}

function isSelectColumn(columnId: string): boolean {
    return columnId === 'select';
}

function isNumericColumn(columnDef: object): boolean {
    return (
        (columnDef as { meta?: { numeric?: boolean } }).meta?.numeric === true
    );
}

// Kolom angka (meta numeric / align right / createCurrencyColumn) otomatis
// dikecualikan dari truncate ponsel; pembungkus truncate menyelipkan <div> di
// depan sel dan merusak perataan angka di desktop. `mobileTruncate: false`
// tetap dihormati untuk pemakai lama.
function skipsMobileTruncate(columnDef: object): boolean {
    const meta = (
        columnDef as {
            meta?: {
                mobileTruncate?: boolean;
                numeric?: boolean;
                align?: 'left' | 'right';
            };
        }
    ).meta;

    return (
        meta?.mobileTruncate === false ||
        meta?.numeric === true ||
        meta?.align === 'right'
    );
}

function isIdentityColumnDef(columnDef: object): boolean {
    return (
        (columnDef as { meta?: { identity?: boolean } }).meta?.identity === true
    );
}

function isCompactColumn(columnDef: object): boolean {
    return (
        (columnDef as { meta?: { compact?: boolean } }).meta?.compact === true
    );
}

function stickyCellClass(
    columnId: string,
    hasGrandTotal: boolean,
    identityColumnId: string | undefined,
    stickySurface: StickySurface,
    isBeforeActions = false,
): string | false {
    if (isActionsColumn(columnId)) {
        return `${STICKY_ACTIONS_CELL} ${STICKY_SURFACE_CLASS[stickySurface]}`;
    }
    if (columnId === 'grand_total' && hasGrandTotal) {
        return STICKY_GRAND_TOTAL_CELL;
    }
    if (columnId === identityColumnId) {
        return STICKY_IDENTITY_CELL;
    }
    if (isBeforeActions) {
        return CELL_BEFORE_STICKY_ACTIONS;
    }

    return false;
}

// Ruang kanan = lebar kolom aksi sticky (size 56px), agar isi kolom terakhir
// tidak tertutup saat tabel di-scroll horizontal di mobile.
const CELL_BEFORE_STICKY_ACTIONS = 'max-md:pr-14';

function stickyColumnAttr(
    columnId: string,
    hasGrandTotal: boolean,
    identityColumnId: string | undefined,
): 'grand_total' | 'actions' | 'identity' | undefined {
    if (columnId === 'grand_total' && hasGrandTotal) {
        return 'grand_total';
    }
    if (isActionsColumn(columnId)) {
        return 'actions';
    }
    if (columnId === identityColumnId) {
        return 'identity';
    }
    return undefined;
}

function stickyHeadClass(
    columnId: string,
    hasGrandTotal: boolean,
    identityColumnId: string | undefined,
    stickySurface: StickySurface,
): string | false {
    if (isActionsColumn(columnId)) {
        return `${STICKY_ACTIONS_HEAD} ${STICKY_SURFACE_CLASS[stickySurface]}`;
    }
    if (columnId === 'grand_total' && hasGrandTotal) {
        return STICKY_GRAND_TOTAL_HEAD;
    }
    if (columnId === identityColumnId) {
        return STICKY_IDENTITY_HEAD;
    }

    return false;
}

// Helper function to safely extract placeholder from filter fields
function getPlaceholderFromFilterFields(
    filterFields: FieldDescriptor[],
    translate: (key: string) => string,
): string {
    if (filterFields.length === 0) return 'Search...';

    const firstField = filterFields[0];
    if (!firstField) return 'Search...';

    const component = firstField.component;

    if (React.isValidElement(component)) {
        const placeholder = (
            component.props as { placeholder?: TranslatableLabel }
        )?.placeholder;
        if (!placeholder) return 'Search...';
        if (typeof placeholder === 'string') return placeholder;
        const translated = translate(placeholder.key);
        return translated === placeholder.key
            ? placeholder.fallback
            : translated;
    }

    return 'Search...';
}

type ActionCellOptions<T> = {
    onView?: (item: T) => void;
    onEdit?: (item: T) => void;
    onDelete?: (item: T) => void;
    extraActionItems?: React.ReactNode[];
    getExtraActionItems?: (item: T) => React.ReactNode[];
    canEdit?: (item: T) => boolean;
    canDelete?: (item: T) => boolean;
};

/** Gabungkan item aksi statis dengan item aksi per-baris (mis. "Profil HR"). */
function mergeExtraActionItems<T>(
    item: T,
    staticItems?: React.ReactNode[],
    getItems?: (item: T) => React.ReactNode[],
): React.ReactNode[] | undefined {
    if (!getItems) {
        return staticItems;
    }
    return [...(staticItems ?? []), ...getItems(item)];
}

const ActionCellContext = React.createContext<ActionCellOptions<unknown>>({});

/**
 * Sel aksi baris. Identitas komponennya harus tetap: bila fungsi sel dibuat ulang
 * setiap render halaman, React memasang ulang sel itu dan menu yang sedang terbuka
 * tertutup sendiri (mis. saat query lain selesai). Opsi terbaru dibaca lewat context.
 */
function ActionsCell({ row, column }: CellContext<unknown, unknown>) {
    const options = React.useContext(ActionCellContext);
    const meta = column.columnDef.meta as CustomTableMeta<unknown> | undefined;
    const item = row.original;
    const onView = options.onView ?? meta?.onView;
    const onEdit = options.onEdit ?? meta?.onEdit;
    const onDelete = options.onDelete ?? meta?.onDelete;
    const canEdit = options.canEdit ?? meta?.canEdit;
    const canDelete = options.canDelete ?? meta?.canDelete;

    return (
        <GenericActions<unknown>
            item={item}
            onView={onView}
            onEdit={(canEdit?.(item) ?? true) ? onEdit : undefined}
            onDelete={(canDelete?.(item) ?? true) ? onDelete : undefined}
            extraItems={mergeExtraActionItems(
                item,
                options.extraActionItems,
                options.getExtraActionItems,
            )}
            viewUrl={meta?.viewPath ? meta.viewPath(item) : undefined}
        />
    );
}

export interface DataTableProps<T> {
    columns: ColumnDef<T>[];
    data: T[];
    pagination: {
        page: number;
        per_page: number;
        total: number;
        last_page: number;
        from: number;
        to: number;
    };
    onPageChange: (page: number) => void;
    onPageSizeChange: (per_page: number) => void;
    onSearchChange: (search: string) => void;
    isLoading?: boolean;
    filterValue?: string;
    filters?: Record<string, string | number | undefined>;
    onFilterChange: (
        filters: Record<string, string | number | undefined>,
    ) => void;
    onResetFilters: () => void;
    /** Endpoint ekspor. Tanpa ini tombol Ekspor disembunyikan. */
    exportEndpoint?: string;
    edgeFade?: boolean;
    /** Optional fields to render inside the filter modal */
    filterFields?: FieldDescriptor[];
    /** Optional callbacks for row actions */
    onAdd?: () => void;
    onEdit?: (item: T) => void;
    onDelete?: (item: T) => void;
    onView?: (item: T) => void;
    /** Optional per-row guard for Edit (desktop menu and mobile card); default: always allowed. */
    canEdit?: (item: T) => boolean;
    /** Optional per-row guard for Delete (desktop menu and mobile card); default: always allowed. */
    canDelete?: (item: T) => boolean;
    /** Optional extra items for the actions dropdown */
    extraActionItems?: React.ReactNode[];
    /** Optional per-row extra items for the actions dropdown */
    getExtraActionItems?: (item: T) => React.ReactNode[];
    /** Optional extra items for the toolbar */
    extraToolbarActions?: React.ReactNode;
    /** Optional entity name for default search placeholder */
    entityName?: string;
    searchPlaceholder?: string;
    /** Sembunyikan kotak pencarian toolbar (tabel referensi tanpa pencarian server). */
    hideSearch?: boolean;
    /** Sembunyikan seluruh toolbar bawaan (dipakai halaman dengan toolbar filter sendiri). */
    hideToolbar?: boolean;
    /** Ganti pesan kosong default (mis. prompt instruktif filter wajib). */
    emptyState?: React.ReactNode;
    /** Kolom yang disembunyikan secara default (dapat diaktifkan via Columns). */
    defaultColumnVisibility?: Record<string, boolean>;
    /** Urutan awal yang sama dengan default backend; menampilkan indikator sort aktif. */
    defaultSorting?: SortingState;
    controlsDisabled?: boolean;
    /** Baris ringkasan (mis. total) yang tampil tepat di bawah tabel, di atas pagination. */
    footer?: React.ReactNode;
    /** Ringkasan total khusus ponsel, tampil di bawah tabel tanpa mendorong baris. */
    mobileSummary?: React.ReactNode;
    summaryRow?: {
        label: React.ReactNode;
        values: Record<string, React.ReactNode>;
        labelColumnId?: string;
        /** Tampilkan hanya di ponsel agar desktop laporan lama tidak berubah. */
        mobileOnly?: boolean;
    };
    /**
     * Tata letak ponsel. `cards` (default) memakai kartu bila ada kolom
     * `mobile: 'title'`; `table` memaksa tabel dengan scroll lokal, dipakai
     * halaman laporan agar tetap berupa tabel di ponsel.
     */
    mobileLayout?: 'cards' | 'table';
    /** Batas baris detail kartu ponsel; default 3. */
    mobileDetailLimit?: number;
    /** Latar kolom aksi sticky; `card` untuk tabel di dalam panel `bg-card`. */
    stickySurface?: StickySurface;
    /** Kontrol seleksi baris dari luar; tanpa ini tabel memakai state internal. */
    rowSelection?: RowSelectionState;
    onRowSelectionChange?: OnChangeFn<RowSelectionState>;
    /** ID stabil per baris (mis. `${warehouse.id}:${product.id}`) agar seleksi tidak bergeser. */
    getRowId?: (originalRow: T, index: number) => string;
    /** Predikat baris yang boleh dipilih; default semua baris. */
    enableRowSelection?: boolean | ((row: Row<T>) => boolean);
}

/**
 * DataTable – a reusable data table component with built-in filtering, pagination, and actions.
 *
 * Features:
 * - Column definitions with custom renderers
 * - Built-in pagination and page size controls
 * - Search and advanced filtering
 * - Export functionality
 * - Row actions (add, edit, delete, view)
 * - Loading states and empty states
 */
export function DataTable<T>({
    columns,
    data,
    pagination,
    onPageChange,
    onPageSizeChange,
    onSearchChange,
    isLoading,
    filterValue = '',
    filters = {},
    onFilterChange,
    onResetFilters,
    exportEndpoint,
    filterFields = [],
    onAdd,
    onEdit,
    onDelete,
    onView,
    canEdit,
    canDelete,
    extraActionItems,
    getExtraActionItems,
    extraToolbarActions,
    entityName,
    searchPlaceholder,
    hideSearch,
    hideToolbar = false,
    emptyState,
    defaultColumnVisibility,
    defaultSorting,
    controlsDisabled = false,
    footer,
    mobileSummary,
    summaryRow,
    mobileLayout = 'cards',
    mobileDetailLimit,
    stickySurface = 'background',
    edgeFade = true,
    rowSelection: controlledRowSelection,
    onRowSelectionChange,
    getRowId,
    enableRowSelection = true,
}: Readonly<DataTableProps<T>>) {
    const { t } = useTranslation();
    const [sorting, setSorting] = React.useState<SortingState>(
        defaultSorting ?? [],
    );
    const [columnVisibility, setColumnVisibility] =
        React.useState<VisibilityState>(defaultColumnVisibility ?? {});
    const [internalRowSelection, setInternalRowSelection] =
        React.useState<RowSelectionState>({});
    const rowSelection = controlledRowSelection ?? internalRowSelection;
    const setRowSelection: OnChangeFn<RowSelectionState> =
        onRowSelectionChange ?? ((updater) => setInternalRowSelection(updater));
    const [searchValue, setSearchValue] = React.useState(filterValue);
    const [isFilterModalOpen, setIsFilterModalOpen] = React.useState(false);
    // Use the export hook
    const { exporting, exportData } = useExport({ endpoint: exportEndpoint });

    // Temporary filter state for the modal
    const [tempFilters, setTempFilters] = React.useState<
        Record<string, string>
    >(
        Object.fromEntries(
            Object.entries(filters)
                .filter(([, v]) => v !== undefined && v !== '')
                .map(([key, value]) => [key, String(value)]),
        ) as Record<string, string>,
    );

    // Add default search field if no filterFields provided and entityName is given
    const defaultFilterFields = React.useMemo(() => {
        if (filterFields.length === 0 && entityName && !hideSearch) {
            return [
                {
                    name: 'search',
                    label: 'Search',
                    component: (
                        <Input
                            placeholder={`Search ${entityName.toLowerCase()}s...`}
                        />
                    ),
                },
            ];
        }
        return filterFields;
    }, [filterFields, entityName, hideSearch]);

    // Remove unused handleSortingChange and use onSortingChange instead

    // Memoize export handler
    const handleExport = React.useCallback(() => {
        void exportData(
            Object.fromEntries(
                Object.entries(filters).map(([key, value]) => [
                    key,
                    value === undefined ? undefined : String(value),
                ]),
            ),
        );
    }, [exportData, filters]);

    // Sync temporary filters with external filters when they change or when the modal opens
    React.useEffect(() => {
        if (isFilterModalOpen) {
            setTempFilters(
                Object.fromEntries(
                    Object.entries(filters)
                        .filter(([, v]) => v !== undefined && v !== '')
                        .map(([key, value]) => [key, String(value)]),
                ) as Record<string, string>,
            );
        }
    }, [filters, isFilterModalOpen]);

    // Enhance columns with a generic actions column when callbacks are provided
    const hasInjectedActions = Boolean(
        onEdit || onDelete || onView || extraActionItems || getExtraActionItems,
    );
    const columnsWithActions = React.useMemo(
        () =>
            hasInjectedActions
                ? columns.map((col) =>
                      col.id === 'actions'
                          ? {
                                ...col,
                                cell: ActionsCell as ColumnDef<T>['cell'],
                            }
                          : col,
                  )
                : columns,
        [columns, hasInjectedActions],
    );
    const actionCellOptions = {
        onView,
        onEdit,
        onDelete,
        canEdit,
        canDelete,
        extraActionItems,
        getExtraActionItems,
    } as ActionCellOptions<unknown>;

    const hasStickyGrandTotal = React.useMemo(() => {
        const columnKey = (column: (typeof columnsWithActions)[number]) => {
            if ('id' in column && column.id) {
                return String(column.id);
            }
            if ('accessorKey' in column && column.accessorKey) {
                return String(column.accessorKey);
            }
            return '';
        };
        const keys = columnsWithActions.map(columnKey);
        const actionsIndex = Math.max(
            keys.lastIndexOf('actions'),
            keys.lastIndexOf('actions_custom'),
        );
        const grandTotalIndex = keys.indexOf('grand_total');

        return actionsIndex > 0 && grandTotalIndex === actionsIndex - 1;
    }, [columnsWithActions]);

    const table = useReactTable({
        data,
        columns: columnsWithActions,
        state: {
            sorting,
            columnVisibility,
            rowSelection,
        },
        onSortingChange: (updater) => {
            const nextSorting =
                typeof updater === 'function' ? updater(sorting) : updater;
            setSorting(nextSorting);

            if (nextSorting.length > 0) {
                onFilterChange({
                    ...filters,
                    sort_by: nextSorting[0]?.id,
                    sort_direction: nextSorting[0]?.desc ? 'desc' : 'asc',
                });
            } else {
                const newFilters = { ...filters };
                delete newFilters.sort_by;
                delete newFilters.sort_direction;
                onFilterChange(newFilters);
            }
        },
        onColumnVisibilityChange: setColumnVisibility,
        onRowSelectionChange: setRowSelection,
        enableRowSelection,
        getRowId,
        getCoreRowModel: getCoreRowModel(),
        getSortedRowModel: getSortedRowModel(),
        manualPagination: true,
        meta: {
            onView,
            onEdit,
            onDelete,
        },
    });

    React.useEffect(() => {
        setSearchValue(filterValue);
    }, [filterValue]);

    // Kolom identitas laporan dipilih lewat `meta.identity = true`; bila tidak
    // ada, kolom data pertama (setelah checkbox/aksi) menjadi identitas sticky
    // di ponsel. Kolom dapat memilih keluar lewat `meta.stickyLeft = false`.
    const visibleLeafColumns = table.getVisibleLeafColumns();
    const explicitIdentityColumn = visibleLeafColumns.find((leaf) =>
        isIdentityColumnDef(leaf.columnDef),
    );
    const firstDataColumn = visibleLeafColumns.find(
        (leaf) =>
            !isSelectColumn(leaf.id) &&
            !isActionsColumn(leaf.id) &&
            leaf.id !== 'grand_total',
    );
    let identityColumnId: string | undefined;
    if (explicitIdentityColumn) {
        identityColumnId = explicitIdentityColumn.id;
    } else if (firstDataColumn) {
        const meta = firstDataColumn.columnDef.meta as
            { stickyLeft?: boolean } | undefined;
        identityColumnId =
            meta?.stickyLeft === false ? undefined : firstDataColumn.id;
    }

    const isMobile = useIsMobile();
    const actionsColumn = columnsWithActions.find(
        (column) => column.id === 'actions',
    );
    const actionsMeta = actionsColumn?.meta as CustomTableMeta<T> | undefined;
    const viewPath = actionsMeta?.viewPath;
    const mobileOnEdit = onEdit ?? actionsMeta?.onEdit;
    const mobileOnDelete = onDelete ?? actionsMeta?.onDelete;
    const mobileOnView = onView ?? actionsMeta?.onView;
    const hasMobileTitle = table
        .getVisibleLeafColumns()
        .some(
            (column) =>
                (column.columnDef.meta as { mobile?: string } | undefined)
                    ?.mobile === 'title',
        );
    const useMobileCards =
        isMobile && hasMobileTitle && mobileLayout !== 'table';

    const handlePageChange = (page: number) => {
        onPageChange(page);
    };

    const handlePageSizeChange = (per_page: string) => {
        onPageSizeChange(Number(per_page));
    };

    const handleApplyFilters = () => {
        onFilterChange(tempFilters);
        setIsFilterModalOpen(false);
    };

    const loadingRows = [
        'loading-row-1',
        'loading-row-2',
        'loading-row-3',
        'loading-row-4',
        'loading-row-5',
    ];
    const visibleRows = table.getRowModel().rows;

    let tableContent: React.ReactNode;
    if (isLoading) {
        tableContent = loadingRows.map((rowKey) => (
            <TableRow key={rowKey}>
                {columnsWithActions.map((column) => {
                    let columnKey = 'loading-column';
                    if ('id' in column && column.id) {
                        columnKey = String(column.id);
                    } else if ('accessorKey' in column && column.accessorKey) {
                        columnKey = String(column.accessorKey);
                    } else if (typeof column.header === 'string') {
                        columnKey = column.header;
                    }
                    return (
                        <TableCell
                            key={`${rowKey}-${columnKey}`}
                            className={cn(
                                'border-border',
                                isCompactColumn(column) && 'px-1.5',
                                stickyCellClass(
                                    columnKey,
                                    hasStickyGrandTotal,
                                    identityColumnId,
                                    stickySurface,
                                ),
                            )}
                        >
                            <Skeleton className="h-4 w-full bg-muted" />
                        </TableCell>
                    );
                })}
            </TableRow>
        ));
    } else if (visibleRows.length > 0) {
        tableContent = visibleRows.map((row) => (
            <TableRow
                key={row.id}
                data-state={row.getIsSelected() && 'selected'}
                className="group hover:bg-muted/50"
            >
                {row.getVisibleCells().map((cell, index, cells) => {
                    const columnIsNumeric = isNumericColumn(
                        cell.column.columnDef,
                    );
                    const isIdentityColumn =
                        cell.column.id === identityColumnId;
                    // Butir 6: sel teks sekunder di ponsel dibatasi dan
                    // dipotong rapi agar tidak melebarkan tabel. Kolom angka,
                    // aksi, dan checkbox tetap apa adanya.
                    const wrapForMobile =
                        !isActionsColumn(cell.column.id) &&
                        !isSelectColumn(cell.column.id) &&
                        !columnIsNumeric &&
                        !skipsMobileTruncate(cell.column.columnDef);
                    const rawValue = wrapForMobile
                        ? cell.getValue()
                        : undefined;
                    const titleText =
                        typeof rawValue === 'string' ||
                        typeof rawValue === 'number'
                            ? String(rawValue)
                            : undefined;

                    return (
                        <TableCell
                            key={cell.id}
                            data-sticky-column={stickyColumnAttr(
                                cell.column.id,
                                hasStickyGrandTotal,
                                identityColumnId,
                            )}
                            className={cn(
                                'border-border px-2 py-1.5',
                                isCompactColumn(cell.column.columnDef) &&
                                    'px-1.5',
                                columnIsNumeric &&
                                    'pr-4 whitespace-nowrap max-md:min-w-[7.5rem]',
                                isSelectColumn(cell.column.id) &&
                                    'max-md:hidden',
                                stickyCellClass(
                                    cell.column.id,
                                    hasStickyGrandTotal,
                                    identityColumnId,
                                    stickySurface,
                                    isActionsColumn(
                                        cells[index + 1]?.column.id ?? '',
                                    ),
                                ),
                            )}
                        >
                            {wrapForMobile ? (
                                <div
                                    className={cn(
                                        MOBILE_CELL_TRUNCATE,
                                        isIdentityColumn &&
                                            'max-md:max-w-[calc(40vw-1rem)]',
                                    )}
                                    title={titleText}
                                >
                                    {flexRender(
                                        cell.column.columnDef.cell,
                                        cell.getContext(),
                                    )}
                                </div>
                            ) : (
                                flexRender(
                                    cell.column.columnDef.cell,
                                    cell.getContext(),
                                )
                            )}
                        </TableCell>
                    );
                })}
            </TableRow>
        ));
    } else {
        tableContent = (
            <TableRow>
                <TableCell
                    colSpan={columnsWithActions.length}
                    className="h-16 py-6 text-center text-sm text-muted-foreground"
                >
                    {emptyState ?? t('table.no_results')}
                </TableCell>
            </TableRow>
        );
    }

    return (
        <div className="w-full space-y-2 text-foreground max-md:space-y-1">
            {!hideToolbar && (
                <DataTableToolbar
                    searchValue={searchValue}
                    onSearchChange={setSearchValue}
                    onSearchSubmit={onSearchChange}
                    hideSearch={hideSearch}
                    searchPlaceholder={
                        searchPlaceholder ??
                        (defaultFilterFields && defaultFilterFields.length > 0
                            ? getPlaceholderFromFilterFields(
                                  defaultFilterFields,
                                  t,
                              )
                            : 'Search...')
                    }
                    filterFields={defaultFilterFields}
                    tempFilters={tempFilters}
                    onTempFiltersChange={setTempFilters}
                    onApplyFilters={handleApplyFilters}
                    onResetFilters={() => {
                        const cleaned = Object.fromEntries(
                            Object.entries(filters)
                                .filter(([, v]) => v !== undefined && v !== '')
                                .map(([key, value]) => [key, String(value)]),
                        ) as Record<string, string>;
                        setTempFilters(cleaned);
                    }}
                    onClearAllFilters={() => {
                        onResetFilters();
                        setTempFilters({});
                        setIsFilterModalOpen(false);
                    }}
                    isFilterModalOpen={isFilterModalOpen}
                    setIsFilterModalOpen={setIsFilterModalOpen}
                    onAdd={onAdd}
                    extraActions={extraToolbarActions}
                    onExport={handleExport}
                    exporting={exporting}
                    exportDisabled={controlsDisabled}
                    hideExport={!exportEndpoint}
                    table={table}
                    mobileSort={useMobileCards}
                />
            )}

            {Object.keys(rowSelection).length > 0 && (
                <div
                    className={cn(
                        'mb-2 flex items-center gap-3 rounded-md border border-border',
                        'bg-muted/40 px-3 py-2 text-sm max-md:hidden',
                    )}
                    data-testid="bulk-selection-bar"
                    aria-live="polite"
                >
                    <span className="font-medium text-foreground">
                        {Object.keys(rowSelection).length} selected
                    </span>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        className="h-8 px-2"
                        onClick={() => setRowSelection({})}
                    >
                        Clear selection
                    </Button>
                </div>
            )}

            {useMobileCards ? (
                <MobileCardList<T>
                    table={table}
                    isLoading={isLoading}
                    emptyState={emptyState}
                    onView={mobileOnView}
                    viewPath={viewPath}
                    detailLimit={mobileDetailLimit}
                    renderActions={(item) => (
                        <GenericActions<T>
                            item={item}
                            onView={mobileOnView}
                            onEdit={
                                ((canEdit ?? actionsMeta?.canEdit)?.(item) ??
                                true)
                                    ? mobileOnEdit
                                    : undefined
                            }
                            onDelete={
                                ((canDelete ?? actionsMeta?.canDelete)?.(
                                    item,
                                ) ?? true)
                                    ? mobileOnDelete
                                    : undefined
                            }
                            extraItems={mergeExtraActionItems(
                                item,
                                extraActionItems,
                                getExtraActionItems,
                            )}
                            viewUrl={viewPath ? viewPath(item) : undefined}
                        />
                    )}
                />
            ) : (
                // Satu-satunya kontainer scroll horizontal ada di <Table>.
                <Table
                    className="min-w-max max-md:w-auto"
                    edgeFade={edgeFade}
                    scrollClassName="max-md:max-h-[45dvh] max-md:overflow-y-auto"
                >
                    <TableHeader
                        className={cn(
                            '[&_th]:text-muted-foreground',
                            'max-md:[&_th]:sticky max-md:[&_th]:top-0 max-md:[&_th]:z-30',
                            'max-md:[&_th[data-sticky-column=identity]]:z-40',
                            'max-md:[&_th]:bg-background',
                            'max-md:[&_th]:shadow-[inset_0_-1px_0_var(--border)]',
                        )}
                    >
                        {table.getHeaderGroups().map((headerGroup) => (
                            <TableRow key={headerGroup.id}>
                                {headerGroup.headers.map(
                                    (header, index, headers) => {
                                        return (
                                            <TableHead
                                                key={header.id}
                                                data-sticky-column={stickyColumnAttr(
                                                    header.column.id,
                                                    hasStickyGrandTotal,
                                                    identityColumnId,
                                                )}
                                                className={cn(
                                                    'h-10 border-border px-2 py-0.5 text-sm font-medium select-none',
                                                    isCompactColumn(
                                                        header.column.columnDef,
                                                    ) && 'px-1.5',
                                                    'max-md:h-8 max-md:py-0.5',
                                                    isNumericColumn(
                                                        header.column.columnDef,
                                                    ) &&
                                                        'pr-4 whitespace-nowrap max-md:min-w-[7.5rem]',
                                                    isSelectColumn(
                                                        header.column.id,
                                                    ) && 'max-md:hidden',
                                                    stickyHeadClass(
                                                        header.column.id,
                                                        hasStickyGrandTotal,
                                                        identityColumnId,
                                                        stickySurface,
                                                    ),
                                                    isActionsColumn(
                                                        headers[index + 1]
                                                            ?.column.id ?? '',
                                                    ) &&
                                                        !(
                                                            header.column.id ===
                                                                'grand_total' &&
                                                            hasStickyGrandTotal
                                                        ) &&
                                                        CELL_BEFORE_STICKY_ACTIONS,
                                                )}
                                            >
                                                {header.isPlaceholder
                                                    ? null
                                                    : flexRender(
                                                          header.column
                                                              .columnDef.header,
                                                          header.getContext(),
                                                      )}
                                            </TableHead>
                                        );
                                    },
                                )}
                            </TableRow>
                        ))}
                    </TableHeader>
                    <ActionCellContext.Provider value={actionCellOptions}>
                        <TableBody>{tableContent}</TableBody>
                    </ActionCellContext.Provider>
                    {summaryRow ? (
                        <TableFooter
                            data-testid="report-summary"
                            className={cn(
                                summaryRow.mobileOnly &&
                                    'hidden max-md:table-footer-group',
                            )}
                        >
                            <TableRow className="border-t-2 border-border bg-muted/70 font-semibold">
                                {table.getVisibleLeafColumns().map((column) => {
                                    const labelColumnId =
                                        summaryRow.labelColumnId ??
                                        table.getVisibleLeafColumns()[0]?.id;
                                    const isLabel = column.id === labelColumnId;
                                    return (
                                        <TableCell
                                            key={column.id}
                                            data-testid={`report-total-cell-${column.id}`}
                                            className={cn(
                                                'border-border bg-muted/70 px-2 py-1.5 tabular-nums',
                                                !isLabel && 'text-right',
                                                !isLabel &&
                                                    isNumericColumn(
                                                        column.columnDef,
                                                    ) &&
                                                    'pr-4 whitespace-nowrap max-md:min-w-[7.5rem]',
                                            )}
                                        >
                                            {isLabel
                                                ? summaryRow.label
                                                : (summaryRow.values[
                                                      column.id
                                                  ] ?? null)}
                                        </TableCell>
                                    );
                                })}
                            </TableRow>
                        </TableFooter>
                    ) : null}
                </Table>
            )}

            {mobileSummary ? (
                <div className="pt-4 md:hidden">
                    <div
                        data-testid="report-summary-mobile"
                        className={[
                            'flex flex-wrap items-center gap-x-3 gap-y-1 rounded-md',
                            'border border-border bg-muted/40 px-2 py-1 text-xs',
                        ].join(' ')}
                    >
                        {mobileSummary}
                    </div>
                </div>
            ) : null}

            {footer ? <div className="mt-3">{footer}</div> : null}

            <div className="border-t border-border/50 pt-1">
                <DataTablePagination
                    pagination={pagination}
                    onPageChange={handlePageChange}
                    onPageSizeChange={(per_page: number) =>
                        handlePageSizeChange(per_page.toString())
                    }
                    disabled={controlsDisabled}
                />
            </div>
        </div>
    );
}

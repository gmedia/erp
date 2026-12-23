'use client';

import { Pencil, Plus, Trash2 } from 'lucide-react';
import { type ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import { TableCell, TableRow } from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { cn } from '@/lib/utils';

interface EntityFormItemSectionHeaderProps {
    readonly onAddItem: () => void;
    readonly title?: string;
    readonly addLabel?: string;
    readonly locked?: boolean;
}

interface EntityFormItemActionsCellProps {
    readonly index: number;
    readonly onEdit: (index: number) => void;
    readonly onRemove: (index: number) => void;
    readonly locked?: boolean;
    /** Baris tidak boleh dihapus, tetapi isinya masih bisa dibuka untuk diubah. */
    readonly removeLocked?: boolean;
}

interface EntityFormItemEmptyRowProps {
    readonly colSpan: number;
    readonly message?: string;
    readonly className?: string;
}

export function EntityFormItemSectionHeader({
    onAddItem,
    title = 'Items',
    addLabel,
    locked = false,
}: Readonly<EntityFormItemSectionHeaderProps>) {
    const { t } = useTranslation();
    const addItemKey = 'shell.add_item';
    const translatedAddItem = t(addItemKey);
    const defaultAddLabel =
        translatedAddItem === addItemKey ? 'Add Item' : translatedAddItem;

    return (
        <div className="flex items-center justify-between">
            <div className="text-sm font-semibold">{title}</div>
            <Button
                type="button"
                variant="outline"
                onClick={onAddItem}
                disabled={locked}
            >
                <Plus className="mr-2 h-4 w-4" />
                {addLabel ?? defaultAddLabel}
            </Button>
        </div>
    );
}

export function EntityFormItemActionButtons({
    index,
    onEdit,
    onRemove,
    locked = false,
    removeLocked = false,
}: Readonly<EntityFormItemActionsCellProps>) {
    return (
        <div className="flex items-center justify-end gap-1">
            <Button
                type="button"
                variant="ghost"
                size="icon"
                className="h-11 w-11 sm:h-9 sm:w-9"
                onClick={() => onEdit(index)}
                disabled={locked}
                title="Edit item"
                aria-label={`Edit item ${index + 1}`}
            >
                <Pencil className="h-4 w-4" />
            </Button>
            <Button
                type="button"
                variant="ghost"
                size="icon"
                className="h-11 w-11 sm:h-9 sm:w-9"
                onClick={() => onRemove(index)}
                disabled={locked || removeLocked}
                title="Remove item"
                aria-label={`Remove item ${index + 1}`}
            >
                <Trash2 className="h-4 w-4" />
            </Button>
        </div>
    );
}

export function EntityFormItemActionsCell(
    props: Readonly<EntityFormItemActionsCellProps>,
) {
    return (
        <TableCell className="text-right">
            <EntityFormItemActionButtons {...props} />
        </TableCell>
    );
}

export function StackedItemField({
    label,
    children,
    strong = false,
}: Readonly<{
    label: string;
    children: ReactNode;
    strong?: boolean;
}>) {
    return (
        <div className="flex items-start justify-between gap-3">
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd
                className={cn(
                    'text-right text-sm break-words',
                    strong && 'font-medium',
                )}
            >
                {children}
            </dd>
        </div>
    );
}

export function EntityFormItemEmptyRow({
    colSpan,
    message,
    className = 'py-6 text-center text-muted-foreground',
}: Readonly<EntityFormItemEmptyRowProps>) {
    const { t } = useTranslation();
    const key = 'common.no_items_added';
    const translated = t(key);
    const text =
        message ?? (translated === key ? 'No items added yet.' : translated);

    return (
        <TableRow>
            <TableCell colSpan={colSpan} className={className}>
                {text}
            </TableCell>
        </TableRow>
    );
}

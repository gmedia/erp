'use client';

import {
    EntityFormItemActionButtons,
    StackedItemField,
} from '@/components/common/EntityFormItemTable';
import { useTranslatableText } from '@/components/common/TranslatedText';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { formatItemReference } from '@/utils/entity-form-item';
import { FORMAT_LOCALE } from '@/utils/formatters';
import {
    formatCurrencyByRegionalSettings,
    formatNumberByRegionalSettings,
} from '@/utils/number-format';

export interface TransactionLineItem {
    id?: string;
    product_id?: string;
    product_label?: string;
    account_label?: string;
    description?: string;
    quantity: number;
    unit_price: number;
    discount_percent?: number;
    tax_percent?: number;
    tax_rule_label?: string;
}

const productDisplayLabel = (item: TransactionLineItem): string =>
    item.product_label || item.product_id
        ? formatItemReference(item.product_label, item.product_id)
        : 'No Product';

export interface TransactionLineColumn {
    key: string;
    label: string;
}

export interface TransactionLineItemsTableProps<T extends TransactionLineItem> {
    items: T[];
    includeDiscount?: boolean;
    currency?: string;
    onEdit: (index: number) => void;
    onRemove: (index: number) => void;
    emptyMessage?: string;
    locked?: boolean;
    removeLocked?: boolean;
}

function computeLineTotal(item: TransactionLineItem, includeDiscount: boolean) {
    const discountFactor = includeDiscount
        ? 1 - (item.discount_percent ?? 0) / 100
        : 1;
    return (
        item.quantity *
        item.unit_price *
        discountFactor *
        (1 + (item.tax_percent ?? 0) / 100)
    );
}

function formatQty(value: number) {
    return formatNumberByRegionalSettings(value, {
        locale: FORMAT_LOCALE,
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    });
}

function formatCurrency(value: number, currency?: string) {
    return formatCurrencyByRegionalSettings(value, {
        locale: FORMAT_LOCALE,
        currency: currency || undefined,
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    });
}

export function TransactionLineItemsTable<T extends TransactionLineItem>({
    items,
    includeDiscount = false,
    currency,
    onEdit,
    onRemove,
    emptyMessage,
    locked = false,
    removeLocked = false,
}: Readonly<TransactionLineItemsTableProps<T>>) {
    const { t } = useTranslation();
    const tr = (key: string, fallback: string) => {
        const translated = t(key);
        return translated === key ? fallback : translated;
    };
    const actionsLabel = useTranslatableText({
        key: 'common.actions',
        fallback: 'Actions',
    });

    if (items.length === 0) {
        const emptyKey = 'common.no_items_added_hint';
        const translatedEmpty = t(emptyKey);
        const emptyText =
            emptyMessage ??
            (translatedEmpty === emptyKey
                ? "No items added yet. Click 'Add Item' to start."
                : translatedEmpty);

        return (
            <p
                data-slot="transaction-line-items-empty"
                className="rounded-md border px-3 py-6 text-center text-sm text-muted-foreground"
            >
                {emptyText}
            </p>
        );
    }

    return (
        <>
            <ul
                data-slot="transaction-line-items-stacked"
                className="space-y-2 sm:hidden"
            >
                {items.map((field, index) => {
                    const lineTotal = computeLineTotal(field, includeDiscount);
                    return (
                        <li
                            key={field.id ?? index}
                            data-slot="transaction-line-item-card"
                            className="rounded-md border p-3"
                        >
                            <div className="flex items-start justify-between gap-3">
                                <div className="min-w-0">
                                    <div className="font-medium break-words">
                                        {productDisplayLabel(field)}
                                    </div>
                                    <div className="text-xs break-words text-muted-foreground">
                                        {field.account_label || 'No Account'}
                                    </div>
                                </div>
                                <div className="shrink-0 text-right font-medium">
                                    {formatCurrency(lineTotal, currency)}
                                </div>
                            </div>
                            <dl className="mt-2 space-y-1">
                                <StackedItemField
                                    label={tr(
                                        'column.description',
                                        'Description',
                                    )}
                                >
                                    {field.description || '-'}
                                </StackedItemField>
                                <StackedItemField
                                    label={tr('column.qty', 'Qty')}
                                >
                                    {formatQty(field.quantity)}
                                </StackedItemField>
                                <StackedItemField
                                    label={tr(
                                        'column.unit_price',
                                        'Unit Price',
                                    )}
                                >
                                    {formatCurrency(field.unit_price, currency)}
                                </StackedItemField>
                                {includeDiscount && (
                                    <StackedItemField
                                        label={tr(
                                            'column.discount_percent',
                                            'Discount %',
                                        )}
                                    >
                                        {formatQty(field.discount_percent ?? 0)}
                                        %
                                    </StackedItemField>
                                )}
                                <StackedItemField
                                    label={tr('column.tax_percent', 'Tax %')}
                                >
                                    <div>
                                        {formatQty(field.tax_percent ?? 0)}%
                                    </div>
                                    {field.tax_rule_label && (
                                        <div className="text-xs text-muted-foreground">
                                            {field.tax_rule_label}
                                        </div>
                                    )}
                                </StackedItemField>
                                <StackedItemField
                                    label={tr(
                                        'column.line_total',
                                        'Line Total',
                                    )}
                                    strong
                                >
                                    {formatCurrency(lineTotal, currency)}
                                </StackedItemField>
                            </dl>
                            <div className="mt-2 flex justify-end">
                                <EntityFormItemActionButtons
                                    index={index}
                                    onEdit={onEdit}
                                    onRemove={onRemove}
                                    locked={locked}
                                    removeLocked={removeLocked}
                                />
                            </div>
                        </li>
                    );
                })}
            </ul>

            <div className="hidden sm:block">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead className="w-12">#</TableHead>
                            <TableHead>
                                {tr(
                                    'column.product_account',
                                    'Product/Account',
                                )}
                            </TableHead>
                            <TableHead>
                                {tr('column.description', 'Description')}
                            </TableHead>
                            <TableHead className="text-right">
                                {tr('column.qty', 'Qty')}
                            </TableHead>
                            <TableHead className="text-right">
                                {tr('column.unit_price', 'Unit Price')}
                            </TableHead>
                            {includeDiscount && (
                                <TableHead className="text-right">
                                    {tr(
                                        'column.discount_percent',
                                        'Discount %',
                                    )}
                                </TableHead>
                            )}
                            <TableHead className="text-right">
                                {tr('column.tax_percent', 'Tax %')}
                            </TableHead>
                            <TableHead className="text-right">
                                {tr('column.line_total', 'Line Total')}
                            </TableHead>
                            <TableHead className="w-20">
                                {actionsLabel}
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {items.map((field, index) => {
                            const lineTotal = computeLineTotal(
                                field,
                                includeDiscount,
                            );
                            return (
                                <TableRow key={field.id ?? index}>
                                    <TableCell className="font-mono text-xs text-muted-foreground">
                                        {String(index + 1)}
                                    </TableCell>
                                    <TableCell>
                                        <div className="space-y-1">
                                            <div className="font-medium">
                                                {productDisplayLabel(field)}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                {field.account_label ||
                                                    'No Account'}
                                            </div>
                                        </div>
                                    </TableCell>
                                    <TableCell>
                                        {field.description || '-'}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        {formatQty(field.quantity)}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        {formatCurrency(
                                            field.unit_price,
                                            currency,
                                        )}
                                    </TableCell>
                                    {includeDiscount && (
                                        <TableCell className="text-right">
                                            {formatQty(
                                                field.discount_percent ?? 0,
                                            )}
                                            %
                                        </TableCell>
                                    )}
                                    <TableCell className="text-right">
                                        <div>
                                            {formatQty(field.tax_percent ?? 0)}%
                                        </div>
                                        {field.tax_rule_label && (
                                            <div className="text-xs text-muted-foreground">
                                                {field.tax_rule_label}
                                            </div>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right font-medium">
                                        {formatCurrency(lineTotal, currency)}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <EntityFormItemActionButtons
                                            index={index}
                                            onEdit={onEdit}
                                            onRemove={onRemove}
                                            locked={locked}
                                            removeLocked={removeLocked}
                                        />
                                    </TableCell>
                                </TableRow>
                            );
                        })}
                    </TableBody>
                </Table>
            </div>
        </>
    );
}

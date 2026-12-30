'use client';

import { ProductVariantOptionsEditor } from '@/components/products/ProductVariantOptionsEditor';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import { useDebounce } from '@/hooks/useDebounce';
import {
    useCreateProductVariants,
    useProductVariantPreview,
    type ProductVariantDraft,
    type ProductVariantRow,
} from '@/hooks/useProductVariants';
import { type Product, type ProductVariantOption } from '@/types/product';
import { parseApiError } from '@/utils/errorHandling';
import { useId, useMemo, useState } from 'react';

const PREVIEW_DELAY_MS = 400;

const rowKey = (values: string[]) => JSON.stringify(values);

type VariantRowProps = {
    row: ProductVariantRow;
    code: string;
    error?: string;
    isSelected: boolean;
    onSelect: (isSelected: boolean) => void;
    onCodeChange: (code: string) => void;
};

function VariantRow({
    row,
    code,
    error,
    isSelected,
    onSelect,
    onCodeChange,
}: Readonly<VariantRowProps>) {
    const { t } = useTranslation();
    const combination = row.values.join(' / ');
    const isExisting = row.product_ulid !== null;

    return (
        <li
            data-testid="product-variant-row"
            className="flex flex-wrap items-center gap-3 border-b py-2 last:border-b-0"
        >
            <Checkbox
                checked={isExisting || isSelected}
                disabled={isExisting}
                aria-label={t('products.variant_select', { combination })}
                onCheckedChange={(checked) => onSelect(checked === true)}
            />
            <div className="min-w-0 flex-1 basis-40">
                <div className="text-sm font-medium break-words">
                    {row.name}
                </div>
                <div className="text-xs text-muted-foreground">
                    {combination}
                </div>
            </div>
            {isExisting ? (
                <div className="flex min-w-0 items-center gap-2 text-sm">
                    <span className="truncate">{row.code}</span>
                    <Badge variant="secondary">
                        {t('products.variant_exists')}
                    </Badge>
                </div>
            ) : (
                <div className="w-full sm:w-56">
                    <Input
                        value={code}
                        maxLength={255}
                        disabled={!isSelected}
                        aria-label={t('products.variant_code_for', {
                            combination,
                        })}
                        aria-invalid={Boolean(error)}
                        onChange={(event) => onCodeChange(event.target.value)}
                    />
                    {error && (
                        <p className="mt-1 text-sm text-destructive-foreground">
                            {error}
                        </p>
                    )}
                </div>
            )}
        </li>
    );
}

type SourceCombinationProps = {
    options: ProductVariantOption[];
    values: string[];
    onChange: (values: string[]) => void;
};

function SourceCombination({
    options,
    values,
    onChange,
}: Readonly<SourceCombinationProps>) {
    const { t } = useTranslation();
    const id = useId();

    return (
        <div className="space-y-3 border-t pt-4">
            <h3 className="text-sm font-semibold">
                {t('products.variant_source_title')}
            </h3>
            <p className="text-sm text-muted-foreground">
                {t('products.variant_source_help')}
            </p>
            <div className="grid gap-3 sm:grid-cols-3">
                {options.map((option, index) => (
                    <div
                        key={`${options.length}-${index}`}
                        className="grid gap-2"
                    >
                        <Label htmlFor={`${id}-${index}`}>
                            {option.name ||
                                `${t('products.variant_option_name')} ${index + 1}`}
                        </Label>
                        <Select
                            value={values[index]}
                            disabled={option.values.length === 0}
                            onValueChange={(value) =>
                                onChange(
                                    options.map((_, position) =>
                                        position === index
                                            ? value
                                            : (values[position] ?? ''),
                                    ),
                                )
                            }
                        >
                            <SelectTrigger id={`${id}-${index}`}>
                                <SelectValue placeholder="-" />
                            </SelectTrigger>
                            <SelectContent>
                                {option.values.map((value) => (
                                    <SelectItem key={value} value={value}>
                                        {value}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                ))}
            </div>
        </div>
    );
}

type ProductVariantDialogProps = {
    product: Product;
    onClose: () => void;
};

export function ProductVariantDialog({
    product,
    onClose,
}: Readonly<ProductVariantDialogProps>) {
    const { t } = useTranslation();
    const baseNameId = useId();
    const group = product.variant_group;
    const [baseName, setBaseName] = useState(group?.name ?? product.name);
    const [options, setOptions] = useState<ProductVariantOption[]>(
        group?.options ?? [{ name: '', values: [] }],
    );
    const [source, setSource] = useState<string[]>([]);
    const [skipped, setSkipped] = useState<Record<string, boolean>>({});
    const [codes, setCodes] = useState<Record<string, string>>({});
    const [codeErrors, setCodeErrors] = useState<Record<string, string>>({});

    // Nilai yang sudah dihapus dari opsinya tidak lagi menjadi pilihan produk asal ('' = belum dipilih).
    const sourceValues = useMemo(
        () =>
            options.map(
                (option, index) =>
                    option.values.find((value) => value === source[index]) ??
                    '',
            ),
        [options, source],
    );
    const draft = useMemo<ProductVariantDraft | null>(() => {
        const isComplete =
            options.every(
                (option) =>
                    option.name.trim() !== '' && option.values.length > 0,
            ) &&
            (group || !sourceValues.includes(''));

        return isComplete
            ? {
                  base_name: baseName,
                  options,
                  ...(group ? {} : { source_values: sourceValues }),
              }
            : null;
    }, [baseName, group, options, sourceValues]);

    const debouncedDraft = useDebounce(draft, PREVIEW_DELAY_MS);
    const preview = useProductVariantPreview(product.ulid, debouncedDraft);
    const rows = draft === null || preview.isError ? [] : (preview.data ?? []);
    const selected = rows.filter(
        (row) => row.product_ulid === null && !skipped[rowKey(row.values)],
    );
    const isCurrent = draft === debouncedDraft && !preview.isFetching;

    const save = useCreateProductVariants(
        product.ulid,
        onClose,
        (errors, variants) =>
            setCodeErrors(
                Object.fromEntries(
                    variants.flatMap(({ values }, index) => {
                        const message = errors[`variants.${index}.code`];
                        return message ? [[rowKey(values), message]] : [];
                    }),
                ),
            ),
    );
    const canSave =
        draft !== null &&
        rows.length > 0 &&
        isCurrent &&
        !save.isPending &&
        (selected.length > 0 || Boolean(group));

    const handleSave = () => {
        if (draft === null) {
            return;
        }
        setCodeErrors({});
        save.mutate({
            ...draft,
            variants: selected.map((row) => ({
                values: row.values,
                code: codes[rowKey(row.values)] ?? row.code,
            })),
        });
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent
                mobileFullscreen
                closeLabel={t('common.close')}
                className="flex max-h-dvh flex-col gap-4 overflow-hidden sm:max-h-[90vh] sm:max-w-3xl"
            >
                <DialogHeader className="shrink-0 gap-1 pr-8">
                    <DialogTitle className="text-base leading-tight">
                        {t(
                            group
                                ? 'products.variant_add'
                                : 'products.variant_manage',
                        )}
                    </DialogTitle>
                    <DialogDescription className="text-xs">
                        {t('products.variant_help', { product: product.name })}
                    </DialogDescription>
                </DialogHeader>

                <div className="min-h-0 flex-1 space-y-4 overflow-y-auto px-1 py-1">
                    <div className="grid gap-2">
                        <Label htmlFor={baseNameId}>
                            {t('products.variant_base_name')}
                        </Label>
                        <Input
                            id={baseNameId}
                            value={baseName}
                            maxLength={255}
                            onChange={(event) =>
                                setBaseName(event.target.value)
                            }
                        />
                    </div>
                    <ProductVariantOptionsEditor
                        options={options}
                        onChange={setOptions}
                        isCountFixed={Boolean(group)}
                    />
                    {!group && (
                        <SourceCombination
                            options={options}
                            values={sourceValues}
                            onChange={setSource}
                        />
                    )}
                    <div className="space-y-2 border-t pt-4">
                        <h3 className="text-sm font-semibold">
                            {t('products.variant_preview')}
                        </h3>
                        {draft === null && (
                            <p className="text-sm text-muted-foreground">
                                {t('products.variant_preview_empty')}
                            </p>
                        )}
                        {draft !== null && preview.isError && (
                            <p
                                role="alert"
                                className="text-sm text-destructive-foreground"
                            >
                                {parseApiError(preview.error).message}
                            </p>
                        )}
                        <ul aria-busy={!isCurrent}>
                            {rows.map((row) => {
                                const key = rowKey(row.values);
                                return (
                                    <VariantRow
                                        key={key}
                                        row={row}
                                        code={codes[key] ?? row.code}
                                        error={codeErrors[key]}
                                        isSelected={!skipped[key]}
                                        onSelect={(isSelected) =>
                                            setSkipped((current) => ({
                                                ...current,
                                                [key]: !isSelected,
                                            }))
                                        }
                                        onCodeChange={(code) => {
                                            setCodes((current) => ({
                                                ...current,
                                                [key]: code,
                                            }));
                                            setCodeErrors((current) => ({
                                                ...current,
                                                [key]: '',
                                            }));
                                        }}
                                    />
                                );
                            })}
                        </ul>
                    </div>
                </div>

                <DialogFooter className="shrink-0 border-t pt-3">
                    <Button
                        type="button"
                        variant="outline"
                        disabled={save.isPending}
                        onClick={onClose}
                    >
                        {t('common.cancel')}
                    </Button>
                    <Button
                        type="button"
                        disabled={!canSave}
                        onClick={handleSave}
                    >
                        {save.isPending
                            ? t('common.saving')
                            : t('products.variant_submit', {
                                  count: String(selected.length),
                              })}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

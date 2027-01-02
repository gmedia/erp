'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { Button } from '@/components/ui/button';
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
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { toDateInputValue } from '@/utils/date-format';
import { Plus, Trash2 } from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';
import {
    APPLIES_TO_OPTIONS,
    DISCOUNT_TYPES,
    TARGET_TYPES,
    type AppliesTo,
    type DiscountType,
    type PromotionFormPayload,
    type SalesPromotion,
    type SalesPromotionTarget,
    type TargetType,
} from './types';

interface TargetRow {
    target_type: TargetType;
    target_id: number;
    target_name?: string | null;
}

interface FormState {
    code: string;
    name: string;
    description: string;
    discount_type: DiscountType;
    discount_value: string;
    max_discount_amount: string;
    min_subtotal: string;
    applies_to: AppliesTo;
    starts_at: string;
    ends_at: string;
    max_total_uses: string;
    max_uses_per_customer: string;
    is_stackable: boolean;
    priority: string;
    is_active: boolean;
    requires_coupon: boolean;
}

const DECIMAL_PATTERN = /^\d+(?:\.\d+)?$/;

function emptyForm(): FormState {
    return {
        code: '',
        name: '',
        description: '',
        discount_type: 'percent',
        discount_value: '10',
        max_discount_amount: '',
        min_subtotal: '0',
        applies_to: 'all',
        starts_at: '',
        ends_at: '',
        max_total_uses: '',
        max_uses_per_customer: '',
        is_stackable: false,
        priority: '0',
        is_active: true,
        requires_coupon: false,
    };
}

function formFromEntity(entity: SalesPromotion): FormState {
    return {
        code: entity.code,
        name: entity.name,
        description: entity.description ?? '',
        discount_type: entity.discount_type,
        discount_value: entity.discount_value,
        max_discount_amount: entity.max_discount_amount ?? '',
        min_subtotal: entity.min_subtotal ?? '0',
        applies_to: entity.applies_to,
        starts_at: entity.starts_at ? toDateInputValue(entity.starts_at) : '',
        ends_at: entity.ends_at ? toDateInputValue(entity.ends_at) : '',
        max_total_uses:
            entity.max_total_uses !== null ? String(entity.max_total_uses) : '',
        max_uses_per_customer:
            entity.max_uses_per_customer !== null
                ? String(entity.max_uses_per_customer)
                : '',
        is_stackable: entity.is_stackable,
        priority: String(entity.priority),
        is_active: entity.is_active,
        requires_coupon: entity.requires_coupon,
    };
}

function targetsFromEntity(
    targets: SalesPromotionTarget[] | null,
): TargetRow[] {
    return (targets ?? []).map((target) => ({
        target_type: target.target_type,
        target_id: target.target_id,
        target_name: target.target_name ?? null,
    }));
}

function nullableNumber(value: string): number | null {
    const trimmed = value.trim();

    if (trimmed === '') {
        return null;
    }

    const parsed = Number.parseInt(trimmed, 10);

    return Number.isFinite(parsed) ? parsed : null;
}

function nullableText(value: string): string | null {
    const trimmed = value.trim();

    return trimmed === '' ? null : trimmed;
}

interface SalesPromotionFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: SalesPromotion | null;
    isSaving?: boolean;
    onSubmit: (payload: PromotionFormPayload) => void;
}

export function SalesPromotionFormDialog({
    open,
    onOpenChange,
    entity = null,
    isSaving = false,
    onSubmit,
}: Readonly<SalesPromotionFormDialogProps>) {
    const { t } = useTranslation();
    const [form, setForm] = useState<FormState>(emptyForm);
    const [targets, setTargets] = useState<TargetRow[]>([]);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        if (!open) {
            return;
        }

        if (entity) {
            setForm(formFromEntity(entity));
            setTargets(targetsFromEntity(entity.targets));
        } else {
            setForm(emptyForm());
            setTargets([]);
        }

        setError(null);
    }, [open, entity]);

    function setField<K extends keyof FormState>(key: K, value: FormState[K]) {
        setForm((current) => ({ ...current, [key]: value }));
    }

    const updateTarget = (index: number, patch: Partial<TargetRow>) => {
        setTargets((current) =>
            current.map((target, targetIndex) =>
                targetIndex === index ? { ...target, ...patch } : target,
            ),
        );
    };

    const handleSubmit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (form.code.trim() === '' || form.name.trim() === '') {
            setError(t('sales_promotions.validation.required'));

            return;
        }

        if (!DECIMAL_PATTERN.test(form.discount_value.trim())) {
            setError(t('sales_promotions.validation.invalid_decimal'));

            return;
        }

        if (
            form.discount_type === 'percent' &&
            Number.parseFloat(form.discount_value) > 100
        ) {
            setError(t('sales_promotions.validation.percent_max'));

            return;
        }

        const validTargets = targets.filter((target) => target.target_id > 0);

        if (
            form.applies_to !== 'all' &&
            !validTargets.some(
                (target) => target.target_type === form.applies_to,
            )
        ) {
            setError(t('sales_promotions.form.target_required'));

            return;
        }

        setError(null);

        const payload: PromotionFormPayload = {
            code: form.code.trim(),
            name: form.name.trim(),
            description: nullableText(form.description),
            discount_type: form.discount_type,
            discount_value: form.discount_value.trim(),
            max_discount_amount: nullableText(form.max_discount_amount),
            min_subtotal: nullableText(form.min_subtotal) ?? '0',
            applies_to: form.applies_to,
            starts_at: nullableText(form.starts_at),
            ends_at: nullableText(form.ends_at),
            max_total_uses: nullableNumber(form.max_total_uses),
            max_uses_per_customer: nullableNumber(form.max_uses_per_customer),
            is_stackable: form.is_stackable,
            priority: Number.parseInt(form.priority || '0', 10) || 0,
            is_active: form.is_active,
            requires_coupon: form.requires_coupon,
            targets: validTargets.map((target) => ({
                target_type: target.target_type,
                target_id: target.target_id,
            })),
        };

        onSubmit(payload);
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                mobileFullscreen
                className="flex max-h-[calc(100dvh-4rem)] flex-col overflow-hidden p-0 sm:max-w-2xl lg:max-h-[90vh]"
            >
                <div className="shrink-0 px-4 pt-4 pb-2">
                    <DialogHeader>
                        <DialogTitle>
                            {entity
                                ? t('sales_promotions.form.edit_title')
                                : t('sales_promotions.form.create_title')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('sales_promotions.description')}
                        </DialogDescription>
                    </DialogHeader>
                </div>

                <form
                    onSubmit={handleSubmit}
                    className="flex min-h-0 flex-1 flex-col"
                >
                    <div className="min-h-0 flex-1 overflow-y-auto px-4 pb-4">
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="space-y-1">
                                <Label htmlFor="promo-code">
                                    {t('sales_promotions.form.code')}
                                </Label>
                                <Input
                                    id="promo-code"
                                    value={form.code}
                                    onChange={(event) =>
                                        setField('code', event.target.value)
                                    }
                                    required
                                    maxLength={60}
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="promo-name">
                                    {t('sales_promotions.form.name')}
                                </Label>
                                <Input
                                    id="promo-name"
                                    value={form.name}
                                    onChange={(event) =>
                                        setField('name', event.target.value)
                                    }
                                    required
                                    maxLength={180}
                                />
                            </div>
                            <div className="space-y-1 sm:col-span-2">
                                <Label htmlFor="promo-description">
                                    {t('sales_promotions.form.description')}
                                </Label>
                                <Textarea
                                    id="promo-description"
                                    value={form.description}
                                    onChange={(event) =>
                                        setField(
                                            'description',
                                            event.target.value,
                                        )
                                    }
                                    rows={2}
                                />
                            </div>
                            <div className="space-y-1">
                                <Label>
                                    {t('sales_promotions.form.discount_type')}
                                </Label>
                                <Select
                                    value={form.discount_type}
                                    onValueChange={(value) =>
                                        setField(
                                            'discount_type',
                                            value as DiscountType,
                                        )
                                    }
                                >
                                    <SelectTrigger>
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {DISCOUNT_TYPES.map((type) => (
                                            <SelectItem key={type} value={type}>
                                                {t(
                                                    `sales_promotions.type.${type}`,
                                                )}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="promo-discount-value">
                                    {t('sales_promotions.form.discount_value')}
                                </Label>
                                <Input
                                    id="promo-discount-value"
                                    inputMode="decimal"
                                    value={form.discount_value}
                                    onChange={(event) =>
                                        setField(
                                            'discount_value',
                                            event.target.value,
                                        )
                                    }
                                    required
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="promo-max-discount">
                                    {t(
                                        'sales_promotions.form.max_discount_amount',
                                    )}
                                </Label>
                                <Input
                                    id="promo-max-discount"
                                    inputMode="decimal"
                                    value={form.max_discount_amount}
                                    onChange={(event) =>
                                        setField(
                                            'max_discount_amount',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="promo-min-subtotal">
                                    {t('sales_promotions.form.min_subtotal')}
                                </Label>
                                <Input
                                    id="promo-min-subtotal"
                                    inputMode="decimal"
                                    value={form.min_subtotal}
                                    onChange={(event) =>
                                        setField(
                                            'min_subtotal',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label>
                                    {t('sales_promotions.form.applies_to')}
                                </Label>
                                <Select
                                    value={form.applies_to}
                                    onValueChange={(value) =>
                                        setField(
                                            'applies_to',
                                            value as AppliesTo,
                                        )
                                    }
                                >
                                    <SelectTrigger>
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {APPLIES_TO_OPTIONS.map((option) => (
                                            <SelectItem
                                                key={option}
                                                value={option}
                                            >
                                                {t(
                                                    `sales_promotions.applies.${option}`,
                                                )}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="promo-priority">
                                    {t('sales_promotions.form.priority')}
                                </Label>
                                <Input
                                    id="promo-priority"
                                    type="number"
                                    value={form.priority}
                                    onChange={(event) =>
                                        setField('priority', event.target.value)
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="promo-starts-at">
                                    {t('sales_promotions.form.starts_at')}
                                </Label>
                                <Input
                                    id="promo-starts-at"
                                    type="date"
                                    value={form.starts_at}
                                    onChange={(event) =>
                                        setField(
                                            'starts_at',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="promo-ends-at">
                                    {t('sales_promotions.form.ends_at')}
                                </Label>
                                <Input
                                    id="promo-ends-at"
                                    type="date"
                                    value={form.ends_at}
                                    onChange={(event) =>
                                        setField('ends_at', event.target.value)
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="promo-max-total-uses">
                                    {t('sales_promotions.form.max_total_uses')}
                                </Label>
                                <Input
                                    id="promo-max-total-uses"
                                    type="number"
                                    min={1}
                                    value={form.max_total_uses}
                                    onChange={(event) =>
                                        setField(
                                            'max_total_uses',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="promo-max-per-customer">
                                    {t(
                                        'sales_promotions.form.max_uses_per_customer',
                                    )}
                                </Label>
                                <Input
                                    id="promo-max-per-customer"
                                    type="number"
                                    min={1}
                                    value={form.max_uses_per_customer}
                                    onChange={(event) =>
                                        setField(
                                            'max_uses_per_customer',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="flex items-center justify-between gap-3 rounded-md bg-secondary px-3 py-2">
                                <Label htmlFor="promo-stackable">
                                    {t('sales_promotions.form.is_stackable')}
                                </Label>
                                <Switch
                                    id="promo-stackable"
                                    checked={form.is_stackable}
                                    onCheckedChange={(checked) =>
                                        setField('is_stackable', checked)
                                    }
                                />
                            </div>
                            <div className="flex items-center justify-between gap-3 rounded-md bg-secondary px-3 py-2">
                                <Label htmlFor="promo-requires-coupon">
                                    {t('sales_promotions.form.requires_coupon')}
                                </Label>
                                <Switch
                                    id="promo-requires-coupon"
                                    checked={form.requires_coupon}
                                    onCheckedChange={(checked) =>
                                        setField('requires_coupon', checked)
                                    }
                                />
                            </div>
                            <div className="flex items-center justify-between gap-3 rounded-md bg-secondary px-3 py-2 sm:col-span-2">
                                <Label htmlFor="promo-active">
                                    {t('sales_promotions.form.is_active')}
                                </Label>
                                <Switch
                                    id="promo-active"
                                    checked={form.is_active}
                                    onCheckedChange={(checked) =>
                                        setField('is_active', checked)
                                    }
                                />
                            </div>
                        </div>

                        <div className="mt-4 space-y-2">
                            <div className="flex items-center justify-between">
                                <Label>
                                    {t('sales_promotions.form.targets')}
                                </Label>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    size="sm"
                                    onClick={() =>
                                        setTargets((current) => [
                                            ...current,
                                            {
                                                target_type: 'product',
                                                target_id: 0,
                                                target_name: null,
                                            },
                                        ])
                                    }
                                >
                                    <Plus className="size-3.5" />
                                    {t('sales_promotions.action.add_target')}
                                </Button>
                            </div>
                            {targets.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    {t('sales_promotions.form.no_targets')}
                                </p>
                            ) : (
                                <div className="space-y-2">
                                    {targets.map((target, index) => (
                                        <div
                                            key={`${index}-${target.target_type}-${target.target_id}`}
                                            className="flex flex-col gap-2 rounded-md bg-secondary p-2 sm:flex-row sm:items-end"
                                        >
                                            <div className="w-full space-y-1 sm:w-40">
                                                <Label className="text-xs">
                                                    {t(
                                                        'sales_promotions.form.target_type',
                                                    )}
                                                </Label>
                                                <Select
                                                    value={target.target_type}
                                                    onValueChange={(value) =>
                                                        updateTarget(index, {
                                                            target_type:
                                                                value as TargetType,
                                                            target_id: 0,
                                                            target_name: null,
                                                        })
                                                    }
                                                >
                                                    <SelectTrigger>
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {TARGET_TYPES.map(
                                                            (type) => (
                                                                <SelectItem
                                                                    key={type}
                                                                    value={type}
                                                                >
                                                                    {t(
                                                                        `sales_promotions.form.target_${type}`,
                                                                    )}
                                                                </SelectItem>
                                                            ),
                                                        )}
                                                    </SelectContent>
                                                </Select>
                                            </div>
                                            <div className="min-w-0 flex-1 space-y-1">
                                                <Label className="text-xs">
                                                    {t(
                                                        'sales_promotions.form.targets',
                                                    )}
                                                </Label>
                                                <AsyncSelect<{
                                                    id: number;
                                                    name: string;
                                                }>
                                                    label={t(
                                                        'sales_promotions.form.targets',
                                                    )}
                                                    value={
                                                        target.target_id > 0
                                                            ? String(
                                                                  target.target_id,
                                                              )
                                                            : undefined
                                                    }
                                                    onValueChange={(value) =>
                                                        updateTarget(index, {
                                                            target_id:
                                                                Number.parseInt(
                                                                    value,
                                                                    10,
                                                                ) || 0,
                                                        })
                                                    }
                                                    onItemSelect={(item) =>
                                                        updateTarget(index, {
                                                            target_name:
                                                                item.name,
                                                        })
                                                    }
                                                    initialLabel={
                                                        target.target_name ??
                                                        undefined
                                                    }
                                                    url={
                                                        target.target_type ===
                                                        'category'
                                                            ? '/api/product-categories'
                                                            : '/api/products'
                                                    }
                                                    placeholder={t(
                                                        target.target_type ===
                                                            'category'
                                                            ? 'sales_promotions.form.select_category'
                                                            : 'sales_promotions.form.select_product',
                                                    )}
                                                />
                                            </div>
                                            <Button
                                                type="button"
                                                variant="destructive-soft"
                                                size="icon"
                                                aria-label={t(
                                                    'sales_promotions.action.remove',
                                                )}
                                                onClick={() =>
                                                    setTargets((current) =>
                                                        current.filter(
                                                            (
                                                                _item,
                                                                targetIndex,
                                                            ) =>
                                                                targetIndex !==
                                                                index,
                                                        ),
                                                    )
                                                }
                                            >
                                                <Trash2 className="size-3.5" />
                                            </Button>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>

                        {error ? (
                            <p
                                role="alert"
                                className="mt-3 text-sm text-destructive-foreground"
                            >
                                {error}
                            </p>
                        ) : null}
                    </div>

                    <DialogFooter className="shrink-0 border-t px-4 py-3">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                            disabled={isSaving}
                        >
                            {t('sales_promotions.action.cancel')}
                        </Button>
                        <Button type="submit" disabled={isSaving}>
                            {isSaving
                                ? t('sales_promotions.action.saving')
                                : t('sales_promotions.action.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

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
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { todayInputValue, ui } from './blanket-agreements-types';

interface ItemDraft {
    product_id: string;
    unit_id: string;
    description: string;
    agreed_unit_price: string;
    contracted_qty: string;
    notes: string;
}

interface ProductOption {
    id: number;
    name: string;
    code?: string | null;
    unit?: { id: number; name: string } | null;
}

interface UnitOption {
    id: number;
    name: string;
}

interface CreateBlanketAgreementDialogProps {
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => Promise<void> | void;
}

const DATE_ONLY = /^\d{4}-\d{2}-\d{2}$/;
const DECIMAL = /^\d+(?:\.\d{1,4})?$/;

function emptyItem(): ItemDraft {
    return {
        product_id: '',
        unit_id: '',
        description: '',
        agreed_unit_price: '',
        contracted_qty: '',
        notes: '',
    };
}

function validDecimal(value: string, allowZero: boolean): boolean {
    const trimmed = value.trim();

    if (!DECIMAL.test(trimmed)) {
        return false;
    }

    const numeric = Number.parseFloat(trimmed);

    return Number.isFinite(numeric) && (allowZero ? numeric >= 0 : numeric > 0);
}

export function CreateBlanketAgreementDialog({
    isSaving,
    onClose,
    onSubmit,
}: Readonly<CreateBlanketAgreementDialogProps>) {
    const { t } = useTranslation();
    const today = todayInputValue();
    const [supplierId, setSupplierId] = useState('');
    const [branchId, setBranchId] = useState('');
    const [number, setNumber] = useState('');
    const [title, setTitle] = useState('');
    const [currencyCode, setCurrencyCode] = useState('IDR');
    const [startDate, setStartDate] = useState(today);
    const [endDate, setEndDate] = useState(today);
    const [maxAmount, setMaxAmount] = useState('');
    const [terms, setTerms] = useState('');
    const [notes, setNotes] = useState('');
    const [items, setItems] = useState<ItemDraft[]>([emptyItem()]);

    const updateItem = (index: number, patch: Partial<ItemDraft>) => {
        setItems((current) =>
            current.map((item, itemIndex) =>
                itemIndex === index ? { ...item, ...patch } : item,
            ),
        );
    };

    const removeItem = (index: number) => {
        setItems((current) =>
            current.filter((_, itemIndex) => itemIndex !== index),
        );
    };

    const handleSubmit = async () => {
        if (!supplierId || title.trim() === '') {
            toast.error(ui(t, 'create.invalid'));
            return;
        }

        if (
            !DATE_ONLY.test(startDate) ||
            !DATE_ONLY.test(endDate) ||
            endDate < startDate
        ) {
            toast.error(ui(t, 'create.invalid'));
            return;
        }

        if (maxAmount.trim() !== '' && !validDecimal(maxAmount, true)) {
            toast.error(ui(t, 'create.invalid'));
            return;
        }

        if (items.length === 0) {
            toast.error(ui(t, 'create.invalid'));
            return;
        }

        for (const item of items) {
            if (
                !item.product_id ||
                !item.unit_id ||
                item.description.trim() === '' ||
                !validDecimal(item.agreed_unit_price, false) ||
                !validDecimal(item.contracted_qty, false)
            ) {
                toast.error(ui(t, 'create.invalid'));
                return;
            }
        }

        try {
            await onSubmit({
                supplier_id: Number(supplierId),
                branch_id: branchId ? Number(branchId) : null,
                number: number.trim() === '' ? null : number.trim(),
                title: title.trim(),
                currency_code: currencyCode,
                start_date: startDate,
                end_date: endDate,
                max_amount: maxAmount.trim() === '' ? null : maxAmount.trim(),
                terms: terms.trim() === '' ? null : terms.trim(),
                notes: notes.trim() === '' ? null : notes.trim(),
                items: items.map((item) => ({
                    product_id: Number(item.product_id),
                    unit_id: Number(item.unit_id),
                    description: item.description.trim(),
                    agreed_unit_price: item.agreed_unit_price.trim(),
                    contracted_qty: item.contracted_qty.trim(),
                    notes: item.notes.trim() === '' ? null : item.notes.trim(),
                })),
            });
        } catch {
            // Error toast ditangani pemanggil; dialog tetap terbuka agar isian tidak hilang.
        }
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent
                mobileFullscreen
                className="max-h-[90vh] overflow-y-auto sm:max-w-3xl"
                data-testid="blanket-agreement-create-dialog"
            >
                <DialogHeader>
                    <DialogTitle>{ui(t, 'create.title')}</DialogTitle>
                    <DialogDescription>
                        {ui(t, 'create.description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-5">
                    <section className="space-y-3">
                        <h3 className="text-sm font-medium text-foreground">
                            {ui(t, 'create.section_header')}
                        </h3>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label>{ui(t, 'create.supplier')}</Label>
                                <AsyncSelect
                                    url="/api/suppliers"
                                    value={supplierId}
                                    onValueChange={setSupplierId}
                                    label={ui(t, 'create.supplier')}
                                    placeholder={ui(
                                        t,
                                        'create.supplier_placeholder',
                                    )}
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label>{ui(t, 'create.branch')}</Label>
                                <AsyncSelect
                                    url="/api/branches"
                                    value={branchId}
                                    onValueChange={setBranchId}
                                    label={ui(t, 'create.branch')}
                                    placeholder={ui(
                                        t,
                                        'create.branch_placeholder',
                                    )}
                                    leadingOption={{
                                        value: '',
                                        label: ui(
                                            t,
                                            'create.branch_placeholder',
                                        ),
                                    }}
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="bpa-number">
                                    {ui(t, 'create.number')}
                                </Label>
                                <Input
                                    id="bpa-number"
                                    value={number}
                                    onChange={(event) =>
                                        setNumber(event.target.value)
                                    }
                                    placeholder={ui(
                                        t,
                                        'create.number_placeholder',
                                    )}
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="bpa-title">
                                    {ui(t, 'create.title_field')}
                                </Label>
                                <Input
                                    id="bpa-title"
                                    value={title}
                                    onChange={(event) =>
                                        setTitle(event.target.value)
                                    }
                                    placeholder={ui(
                                        t,
                                        'create.title_placeholder',
                                    )}
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label>{ui(t, 'create.currency')}</Label>
                                <Select
                                    value={currencyCode}
                                    onValueChange={setCurrencyCode}
                                >
                                    <SelectTrigger>
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {['IDR', 'USD', 'EUR'].map((code) => (
                                            <SelectItem key={code} value={code}>
                                                {code}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="bpa-max-amount">
                                    {ui(t, 'create.max_amount')}
                                </Label>
                                <Input
                                    id="bpa-max-amount"
                                    inputMode="decimal"
                                    value={maxAmount}
                                    onChange={(event) =>
                                        setMaxAmount(event.target.value)
                                    }
                                    placeholder="0"
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="bpa-start-date">
                                    {ui(t, 'create.start_date')}
                                </Label>
                                <Input
                                    id="bpa-start-date"
                                    type="date"
                                    value={startDate}
                                    onChange={(event) =>
                                        setStartDate(event.target.value)
                                    }
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="bpa-end-date">
                                    {ui(t, 'create.end_date')}
                                </Label>
                                <Input
                                    id="bpa-end-date"
                                    type="date"
                                    value={endDate}
                                    onChange={(event) =>
                                        setEndDate(event.target.value)
                                    }
                                />
                            </div>
                        </div>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label htmlFor="bpa-terms">
                                    {ui(t, 'create.terms')}
                                </Label>
                                <Textarea
                                    id="bpa-terms"
                                    rows={2}
                                    value={terms}
                                    onChange={(event) =>
                                        setTerms(event.target.value)
                                    }
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="bpa-notes">
                                    {ui(t, 'create.notes')}
                                </Label>
                                <Textarea
                                    id="bpa-notes"
                                    rows={2}
                                    value={notes}
                                    onChange={(event) =>
                                        setNotes(event.target.value)
                                    }
                                />
                            </div>
                        </div>
                    </section>

                    <section className="space-y-3">
                        <div className="flex items-center justify-between gap-2">
                            <h3 className="text-sm font-medium text-foreground">
                                {ui(t, 'create.section_items')}
                            </h3>
                            <Button
                                type="button"
                                variant="secondary"
                                size="sm"
                                onClick={() =>
                                    setItems((current) => [
                                        ...current,
                                        emptyItem(),
                                    ])
                                }
                            >
                                <Plus className="size-3.5" />
                                {ui(t, 'create.add_item')}
                            </Button>
                        </div>

                        {items.length === 0 ? (
                            <p className="rounded-lg border border-dashed border-border p-4 text-center text-sm text-muted-foreground">
                                {ui(t, 'create.items_empty')}
                            </p>
                        ) : null}

                        <div className="space-y-3">
                            {items.map((item, index) => (
                                <div
                                    key={index}
                                    className="space-y-3 rounded-lg border border-border bg-card p-3"
                                    data-testid="blanket-agreement-item-row"
                                >
                                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                        <div className="space-y-1.5">
                                            <Label>
                                                {ui(t, 'create.product')}
                                            </Label>
                                            <AsyncSelect<ProductOption>
                                                url="/api/products"
                                                value={item.product_id}
                                                onValueChange={(value) =>
                                                    updateItem(index, {
                                                        product_id: value,
                                                    })
                                                }
                                                onItemSelect={(product) => {
                                                    updateItem(index, {
                                                        product_id: String(
                                                            product.id,
                                                        ),
                                                        unit_id: product.unit
                                                            ? String(
                                                                  product.unit
                                                                      .id,
                                                              )
                                                            : item.unit_id,
                                                        description:
                                                            item.description.trim() ===
                                                            ''
                                                                ? product.name
                                                                : item.description,
                                                    });
                                                }}
                                                labelFn={(product) =>
                                                    product.code
                                                        ? `${product.code} - ${product.name}`
                                                        : product.name
                                                }
                                                label={ui(t, 'create.product')}
                                                placeholder={ui(
                                                    t,
                                                    'create.product_placeholder',
                                                )}
                                            />
                                        </div>
                                        <div className="space-y-1.5">
                                            <Label>
                                                {ui(t, 'create.unit')}
                                            </Label>
                                            <AsyncSelect<UnitOption>
                                                url="/api/units"
                                                value={item.unit_id}
                                                onValueChange={(value) =>
                                                    updateItem(index, {
                                                        unit_id: value,
                                                    })
                                                }
                                                labelFn={(unit) => unit.name}
                                                label={ui(t, 'create.unit')}
                                                placeholder={ui(
                                                    t,
                                                    'create.unit_placeholder',
                                                )}
                                            />
                                        </div>
                                        <div className="space-y-1.5">
                                            <Label>
                                                {ui(
                                                    t,
                                                    'create.item_description',
                                                )}
                                            </Label>
                                            <Input
                                                value={item.description}
                                                onChange={(event) =>
                                                    updateItem(index, {
                                                        description:
                                                            event.target.value,
                                                    })
                                                }
                                            />
                                        </div>
                                        <div className="space-y-1.5">
                                            <Label>
                                                {ui(
                                                    t,
                                                    'create.agreed_unit_price',
                                                )}
                                            </Label>
                                            <Input
                                                inputMode="decimal"
                                                value={item.agreed_unit_price}
                                                onChange={(event) =>
                                                    updateItem(index, {
                                                        agreed_unit_price:
                                                            event.target.value,
                                                    })
                                                }
                                                placeholder="0"
                                            />
                                        </div>
                                        <div className="space-y-1.5">
                                            <Label>
                                                {ui(t, 'create.contracted_qty')}
                                            </Label>
                                            <Input
                                                inputMode="decimal"
                                                value={item.contracted_qty}
                                                onChange={(event) =>
                                                    updateItem(index, {
                                                        contracted_qty:
                                                            event.target.value,
                                                    })
                                                }
                                                placeholder="0"
                                            />
                                        </div>
                                        <div className="space-y-1.5">
                                            <Label>
                                                {ui(t, 'create.item_notes')}
                                            </Label>
                                            <Input
                                                value={item.notes}
                                                onChange={(event) =>
                                                    updateItem(index, {
                                                        notes: event.target
                                                            .value,
                                                    })
                                                }
                                            />
                                        </div>
                                    </div>
                                    <div className="flex justify-end">
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            onClick={() => removeItem(index)}
                                            className="text-destructive-foreground"
                                        >
                                            <Trash2 className="size-3.5" />
                                            {ui(t, 'create.remove_item')}
                                        </Button>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </section>
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={onClose}
                        disabled={isSaving}
                    >
                        {ui(t, 'create.cancel')}
                    </Button>
                    <Button
                        type="button"
                        onClick={() => void handleSubmit()}
                        disabled={isSaving}
                        data-testid="blanket-agreement-create-submit"
                    >
                        {ui(
                            t,
                            isSaving ? 'create.submitting' : 'create.submit',
                        )}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

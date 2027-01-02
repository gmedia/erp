'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { formatTaxRuleLabel } from '@/components/common/TaxRuleSelectField';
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
import {
    RECURRING_DOCUMENT_FREQUENCIES,
    RECURRING_DOCUMENT_MODES,
    RECURRING_DOCUMENT_TYPES,
    documentTypeLabel,
    frequencyLabel,
    modeLabel,
    todayInputValue,
    ui,
    type RecurringDocument,
    type RecurringDocumentFrequency,
    type RecurringDocumentMode,
    type RecurringDocumentType,
} from './types';

interface LineDraft {
    product_id: string;
    account_id: string;
    unit_id: string;
    description: string;
    quantity: string;
    unit_price: string;
    discount_percent: string;
    tax_rule_id: string;
    tax_percent: string;
    notes: string;
}

interface BranchOption {
    id: number;
    name: string;
}

interface PartnerOption {
    id: number;
    name: string;
}

interface ProductOption {
    id: number;
    code?: string | null;
    name: string;
    unit?: { id: number; name: string } | null;
}

interface AccountOption {
    id: number;
    code: string;
    name: string;
}

interface UnitOption {
    id: number;
    name: string;
    symbol?: string | null;
}

interface TaxRuleOption {
    id: number;
    code: string;
    name: string;
    rate_percent: string;
    dpp_multiplier: string;
}

interface RecurringDocumentFormDialogProps {
    entity?: RecurringDocument | null;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => Promise<void> | void;
}

const DATE_ONLY = /^\d{4}-\d{2}-\d{2}$/;
const DECIMAL = /^\d+(?:\.\d{1,4})?$/;
const INTEGER = /^\d+$/;

function emptyLine(): LineDraft {
    return {
        product_id: '',
        account_id: '',
        unit_id: '',
        description: '',
        quantity: '1',
        unit_price: '0',
        discount_percent: '0',
        tax_rule_id: '',
        tax_percent: '0',
        notes: '',
    };
}

function initialLines(entity?: RecurringDocument | null): LineDraft[] {
    if (!entity || entity.lines.length === 0) {
        return [emptyLine()];
    }

    return entity.lines.map((line) => ({
        product_id: line.product_id ? String(line.product_id) : '',
        account_id: line.account_id ? String(line.account_id) : '',
        unit_id: line.unit_id ? String(line.unit_id) : '',
        description: line.description ?? '',
        quantity: line.quantity ?? '1',
        unit_price: line.unit_price ?? '0',
        discount_percent: line.discount_percent ?? '0',
        tax_rule_id: line.tax_rule_id ? String(line.tax_rule_id) : '',
        tax_percent: line.tax_percent ?? '0',
        notes: line.notes ?? '',
    }));
}

function validDecimal(value: string, allowZero: boolean): boolean {
    const trimmed = value.trim();

    if (!DECIMAL.test(trimmed)) {
        return false;
    }

    const numeric = Number.parseFloat(trimmed);

    return Number.isFinite(numeric) && (allowZero ? numeric >= 0 : numeric > 0);
}

function dateOnly(value: string): string {
    return value.slice(0, 10);
}

export function RecurringDocumentFormDialog({
    entity,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<RecurringDocumentFormDialogProps>) {
    const { t } = useTranslation();
    const isEditing = Boolean(entity);
    const [documentType, setDocumentType] = useState<RecurringDocumentType>(
        entity?.document_type ?? 'customer_invoice',
    );
    const [code, setCode] = useState(entity?.code ?? '');
    const [name, setName] = useState(entity?.name ?? '');
    const [branchId, setBranchId] = useState(
        entity?.branch_id ? String(entity.branch_id) : '',
    );
    const [customerId, setCustomerId] = useState(
        entity?.customer_id ? String(entity.customer_id) : '',
    );
    const [supplierId, setSupplierId] = useState(
        entity?.supplier_id ? String(entity.supplier_id) : '',
    );
    const [currency, setCurrency] = useState(entity?.currency ?? 'IDR');
    const [exchangeRate, setExchangeRate] = useState(
        entity?.exchange_rate ?? '',
    );
    const [paymentTermDays, setPaymentTermDays] = useState(
        String(entity?.payment_term_days ?? 30),
    );
    const [frequency, setFrequency] = useState<RecurringDocumentFrequency>(
        entity?.frequency ?? 'monthly',
    );
    const [intervalCount, setIntervalCount] = useState(
        String(entity?.interval_count ?? 1),
    );
    const [startDate, setStartDate] = useState(
        entity?.start_date ? dateOnly(entity.start_date) : todayInputValue(),
    );
    const [nextRunDate, setNextRunDate] = useState(
        entity?.next_run_date
            ? dateOnly(entity.next_run_date)
            : todayInputValue(),
    );
    const [endDate, setEndDate] = useState(
        entity?.end_date ? dateOnly(entity.end_date) : '',
    );
    const [maxOccurrences, setMaxOccurrences] = useState(
        entity?.max_occurrences !== null &&
            entity?.max_occurrences !== undefined
            ? String(entity.max_occurrences)
            : '',
    );
    const [generationMode, setGenerationMode] = useState<RecurringDocumentMode>(
        entity?.generation_mode ?? 'draft',
    );
    const [notes, setNotes] = useState(entity?.notes ?? '');
    const [lines, setLines] = useState<LineDraft[]>(() => initialLines(entity));

    const taxRuleUrl =
        documentType === 'customer_invoice'
            ? '/api/tax-rules?owned=1&is_active=1&is_withholding=0&exclude_tax_type=ppn_input&is_u6_approved=1'
            : '/api/tax-rules?owned=1&is_active=1&is_withholding=0&exclude_tax_type=ppn_output';

    const updateLine = (index: number, patch: Partial<LineDraft>) => {
        setLines((current) =>
            current.map((line, lineIndex) =>
                lineIndex === index ? { ...line, ...patch } : line,
            ),
        );
    };

    const removeLine = (index: number) => {
        setLines((current) =>
            current.filter((_, lineIndex) => lineIndex !== index),
        );
    };

    const handleTypeChange = (nextType: string) => {
        const typed = nextType as RecurringDocumentType;
        setDocumentType(typed);
        setCustomerId('');
        setSupplierId('');
        setLines((current) =>
            current.map((line) => ({ ...line, tax_rule_id: '' })),
        );
    };

    const handleSubmit = async () => {
        if (
            !branchId ||
            name.trim() === '' ||
            !DATE_ONLY.test(startDate) ||
            !DATE_ONLY.test(nextRunDate) ||
            (endDate !== '' &&
                (!DATE_ONLY.test(endDate) || endDate < startDate)) ||
            !INTEGER.test(paymentTermDays.trim()) ||
            !INTEGER.test(intervalCount.trim()) ||
            Number.parseInt(intervalCount, 10) < 1
        ) {
            toast.error(ui(t, 'form.invalid'));
            return;
        }

        if (documentType === 'customer_invoice' ? !customerId : !supplierId) {
            toast.error(ui(t, 'form.invalid'));
            return;
        }

        if (exchangeRate.trim() !== '' && !validDecimal(exchangeRate, false)) {
            toast.error(ui(t, 'form.invalid'));
            return;
        }

        if (
            maxOccurrences.trim() !== '' &&
            (!INTEGER.test(maxOccurrences.trim()) ||
                Number.parseInt(maxOccurrences, 10) < 1)
        ) {
            toast.error(ui(t, 'form.invalid'));
            return;
        }

        if (lines.length === 0) {
            toast.error(ui(t, 'form.invalid'));
            return;
        }

        for (const line of lines) {
            if (
                !line.account_id ||
                line.description.trim() === '' ||
                !validDecimal(line.quantity, false) ||
                !validDecimal(line.unit_price, true) ||
                (line.discount_percent.trim() !== '' &&
                    !validDecimal(line.discount_percent, true)) ||
                (line.tax_percent.trim() !== '' &&
                    !validDecimal(line.tax_percent, true))
            ) {
                toast.error(ui(t, 'form.invalid'));
                return;
            }
        }

        try {
            await onSubmit({
                document_type: documentType,
                code: code.trim() === '' ? null : code.trim(),
                name: name.trim(),
                branch_id: Number(branchId),
                customer_id:
                    documentType === 'customer_invoice'
                        ? Number(customerId)
                        : null,
                supplier_id:
                    documentType === 'supplier_bill'
                        ? Number(supplierId)
                        : null,
                currency,
                exchange_rate:
                    exchangeRate.trim() === '' ? null : exchangeRate.trim(),
                payment_term_days: Number.parseInt(paymentTermDays, 10),
                frequency,
                interval_count: Number.parseInt(intervalCount, 10),
                start_date: startDate,
                end_date: endDate === '' ? null : endDate,
                next_run_date: nextRunDate,
                max_occurrences:
                    maxOccurrences.trim() === ''
                        ? null
                        : Number.parseInt(maxOccurrences, 10),
                generation_mode: generationMode,
                notes: notes.trim() === '' ? null : notes.trim(),
                lines: lines.map((line) => ({
                    product_id:
                        line.product_id === '' ? null : Number(line.product_id),
                    account_id: Number(line.account_id),
                    unit_id: line.unit_id === '' ? null : Number(line.unit_id),
                    description: line.description.trim(),
                    quantity: line.quantity.trim(),
                    unit_price: line.unit_price.trim(),
                    discount_percent:
                        line.discount_percent.trim() === ''
                            ? '0'
                            : line.discount_percent.trim(),
                    tax_rule_id:
                        line.tax_rule_id === ''
                            ? null
                            : Number(line.tax_rule_id),
                    tax_percent:
                        line.tax_percent.trim() === ''
                            ? '0'
                            : line.tax_percent.trim(),
                    notes: line.notes.trim() === '' ? null : line.notes.trim(),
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
                className="max-h-[90vh] overflow-y-auto sm:max-w-4xl"
                data-testid="recurring-document-form-dialog"
            >
                <DialogHeader>
                    <DialogTitle>
                        {ui(
                            t,
                            isEditing ? 'form.edit_title' : 'form.create_title',
                        )}
                    </DialogTitle>
                    <DialogDescription>
                        {ui(t, 'form.description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-5">
                    <section className="space-y-3">
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label>{ui(t, 'form.document_type')}</Label>
                                <Select
                                    value={documentType}
                                    onValueChange={handleTypeChange}
                                    disabled={isEditing}
                                >
                                    <SelectTrigger>
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {RECURRING_DOCUMENT_TYPES.map(
                                            (type) => (
                                                <SelectItem
                                                    key={type}
                                                    value={type}
                                                >
                                                    {documentTypeLabel(t, type)}
                                                </SelectItem>
                                            ),
                                        )}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="rd-code">
                                    {ui(t, 'form.code')}
                                </Label>
                                <Input
                                    id="rd-code"
                                    value={code}
                                    onChange={(event) =>
                                        setCode(event.target.value)
                                    }
                                    placeholder={ui(t, 'form.code_placeholder')}
                                />
                            </div>
                            <div className="space-y-1.5 sm:col-span-2">
                                <Label htmlFor="rd-name">
                                    {ui(t, 'form.name')}
                                </Label>
                                <Input
                                    id="rd-name"
                                    value={name}
                                    onChange={(event) =>
                                        setName(event.target.value)
                                    }
                                    placeholder={ui(t, 'form.name_placeholder')}
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label>{ui(t, 'form.branch')}</Label>
                                <AsyncSelect<BranchOption>
                                    url="/api/branches"
                                    value={branchId}
                                    onValueChange={setBranchId}
                                    label={ui(t, 'form.branch')}
                                    placeholder={ui(
                                        t,
                                        'form.branch_placeholder',
                                    )}
                                    initialLabel={entity?.branch?.name}
                                    labelFn={(branch) => branch.name}
                                />
                            </div>
                            {documentType === 'customer_invoice' ? (
                                <div className="space-y-1.5">
                                    <Label>{ui(t, 'form.customer')}</Label>
                                    <AsyncSelect<PartnerOption>
                                        url="/api/customers"
                                        value={customerId}
                                        onValueChange={setCustomerId}
                                        label={ui(t, 'form.customer')}
                                        placeholder={ui(
                                            t,
                                            'form.customer_placeholder',
                                        )}
                                        initialLabel={entity?.customer?.name}
                                        labelFn={(customer) => customer.name}
                                    />
                                </div>
                            ) : (
                                <div className="space-y-1.5">
                                    <Label>{ui(t, 'form.supplier')}</Label>
                                    <AsyncSelect<PartnerOption>
                                        url="/api/suppliers"
                                        value={supplierId}
                                        onValueChange={setSupplierId}
                                        label={ui(t, 'form.supplier')}
                                        placeholder={ui(
                                            t,
                                            'form.supplier_placeholder',
                                        )}
                                        initialLabel={entity?.supplier?.name}
                                        labelFn={(supplier) => supplier.name}
                                    />
                                </div>
                            )}
                            <div className="space-y-1.5">
                                <Label>{ui(t, 'form.currency')}</Label>
                                <Select
                                    value={currency}
                                    onValueChange={setCurrency}
                                >
                                    <SelectTrigger>
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {['IDR', 'USD', 'EUR'].map(
                                            (codeOption) => (
                                                <SelectItem
                                                    key={codeOption}
                                                    value={codeOption}
                                                >
                                                    {codeOption}
                                                </SelectItem>
                                            ),
                                        )}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="rd-exchange-rate">
                                    {ui(t, 'form.exchange_rate')}
                                </Label>
                                <Input
                                    id="rd-exchange-rate"
                                    inputMode="decimal"
                                    value={exchangeRate}
                                    onChange={(event) =>
                                        setExchangeRate(event.target.value)
                                    }
                                    placeholder="1.000000"
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="rd-payment-term">
                                    {ui(t, 'form.payment_term_days')}
                                </Label>
                                <Input
                                    id="rd-payment-term"
                                    inputMode="numeric"
                                    value={paymentTermDays}
                                    onChange={(event) =>
                                        setPaymentTermDays(event.target.value)
                                    }
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label>{ui(t, 'form.frequency')}</Label>
                                <Select
                                    value={frequency}
                                    onValueChange={(value) =>
                                        setFrequency(
                                            value as RecurringDocumentFrequency,
                                        )
                                    }
                                >
                                    <SelectTrigger>
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {RECURRING_DOCUMENT_FREQUENCIES.map(
                                            (item) => (
                                                <SelectItem
                                                    key={item}
                                                    value={item}
                                                >
                                                    {frequencyLabel(t, item)}
                                                </SelectItem>
                                            ),
                                        )}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="rd-interval">
                                    {ui(t, 'form.interval_count')}
                                </Label>
                                <Input
                                    id="rd-interval"
                                    inputMode="numeric"
                                    value={intervalCount}
                                    onChange={(event) =>
                                        setIntervalCount(event.target.value)
                                    }
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="rd-start-date">
                                    {ui(t, 'form.start_date')}
                                </Label>
                                <Input
                                    id="rd-start-date"
                                    type="date"
                                    value={startDate}
                                    onChange={(event) =>
                                        setStartDate(event.target.value)
                                    }
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="rd-next-run-date">
                                    {ui(t, 'form.next_run_date')}
                                </Label>
                                <Input
                                    id="rd-next-run-date"
                                    type="date"
                                    value={nextRunDate}
                                    onChange={(event) =>
                                        setNextRunDate(event.target.value)
                                    }
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="rd-end-date">
                                    {ui(t, 'form.end_date')}
                                </Label>
                                <Input
                                    id="rd-end-date"
                                    type="date"
                                    value={endDate}
                                    onChange={(event) =>
                                        setEndDate(event.target.value)
                                    }
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="rd-max-occurrences">
                                    {ui(t, 'form.max_occurrences')}
                                </Label>
                                <Input
                                    id="rd-max-occurrences"
                                    inputMode="numeric"
                                    value={maxOccurrences}
                                    onChange={(event) =>
                                        setMaxOccurrences(event.target.value)
                                    }
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label>{ui(t, 'form.generation_mode')}</Label>
                                <Select
                                    value={generationMode}
                                    onValueChange={(value) =>
                                        setGenerationMode(
                                            value as RecurringDocumentMode,
                                        )
                                    }
                                >
                                    <SelectTrigger>
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {RECURRING_DOCUMENT_MODES.map(
                                            (mode) => (
                                                <SelectItem
                                                    key={mode}
                                                    value={mode}
                                                >
                                                    {modeLabel(t, mode)}
                                                </SelectItem>
                                            ),
                                        )}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="space-y-1.5 sm:col-span-2">
                                <Label htmlFor="rd-notes">
                                    {ui(t, 'form.notes')}
                                </Label>
                                <Textarea
                                    id="rd-notes"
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
                                {ui(t, 'form.section_lines')}
                            </h3>
                            <Button
                                type="button"
                                variant="secondary"
                                size="sm"
                                onClick={() =>
                                    setLines((current) => [
                                        ...current,
                                        emptyLine(),
                                    ])
                                }
                            >
                                <Plus className="size-3.5" />
                                {ui(t, 'form.add_line')}
                            </Button>
                        </div>

                        {lines.length === 0 ? (
                            <p className="rounded-lg border border-dashed border-border p-4 text-center text-sm text-muted-foreground">
                                {ui(t, 'form.lines_empty')}
                            </p>
                        ) : null}

                        <div className="space-y-3">
                            {lines.map((line, index) => {
                                const entityLine = entity?.lines[index];
                                const initialProductLabel = entityLine?.product
                                    ? entityLine.product.code
                                        ? `${entityLine.product.code} - ${entityLine.product.name}`
                                        : entityLine.product.name
                                    : undefined;
                                const initialAccountLabel = entityLine?.account
                                    ? `${entityLine.account.code} ${entityLine.account.name}`
                                    : undefined;
                                const initialTaxRuleLabel = entityLine?.tax_rule
                                    ? formatTaxRuleLabel(entityLine.tax_rule)
                                    : undefined;

                                return (
                                    <div
                                        key={index}
                                        className="space-y-3 rounded-lg border border-border bg-card p-3"
                                        data-testid="recurring-document-line-row"
                                    >
                                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                            <div className="space-y-1.5">
                                                <Label>
                                                    {ui(t, 'form.line_product')}
                                                </Label>
                                                <AsyncSelect<ProductOption>
                                                    url="/api/products"
                                                    value={line.product_id}
                                                    onValueChange={(value) =>
                                                        updateLine(index, {
                                                            product_id: value,
                                                        })
                                                    }
                                                    onItemSelect={(product) => {
                                                        updateLine(index, {
                                                            product_id: String(
                                                                product.id,
                                                            ),
                                                            unit_id:
                                                                product.unit
                                                                    ? String(
                                                                          product
                                                                              .unit
                                                                              .id,
                                                                      )
                                                                    : line.unit_id,
                                                            description:
                                                                line.description.trim() ===
                                                                ''
                                                                    ? product.name
                                                                    : line.description,
                                                        });
                                                    }}
                                                    label={ui(
                                                        t,
                                                        'form.line_product',
                                                    )}
                                                    placeholder={ui(
                                                        t,
                                                        'form.line_product_placeholder',
                                                    )}
                                                    initialLabel={
                                                        initialProductLabel
                                                    }
                                                    leadingOption={{
                                                        value: '',
                                                        label: ui(
                                                            t,
                                                            'misc.none',
                                                        ),
                                                    }}
                                                    labelFn={(product) =>
                                                        product.code
                                                            ? `${product.code} - ${product.name}`
                                                            : product.name
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1.5">
                                                <Label>
                                                    {ui(t, 'form.line_account')}
                                                </Label>
                                                <AsyncSelect<AccountOption>
                                                    url="/api/accounts?is_active=1&has_children=0"
                                                    value={line.account_id}
                                                    onValueChange={(value) =>
                                                        updateLine(index, {
                                                            account_id: value,
                                                        })
                                                    }
                                                    label={ui(
                                                        t,
                                                        'form.line_account',
                                                    )}
                                                    placeholder={ui(
                                                        t,
                                                        'form.line_account_placeholder',
                                                    )}
                                                    initialLabel={
                                                        initialAccountLabel
                                                    }
                                                    labelFn={(account) =>
                                                        `${account.code} ${account.name}`
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1.5">
                                                <Label>
                                                    {ui(t, 'form.line_unit')}
                                                </Label>
                                                <AsyncSelect<UnitOption>
                                                    url="/api/units"
                                                    value={line.unit_id}
                                                    onValueChange={(value) =>
                                                        updateLine(index, {
                                                            unit_id: value,
                                                        })
                                                    }
                                                    label={ui(
                                                        t,
                                                        'form.line_unit',
                                                    )}
                                                    placeholder={ui(
                                                        t,
                                                        'form.line_unit_placeholder',
                                                    )}
                                                    initialLabel={
                                                        entityLine?.unit?.name
                                                    }
                                                    leadingOption={{
                                                        value: '',
                                                        label: ui(
                                                            t,
                                                            'misc.none',
                                                        ),
                                                    }}
                                                    labelFn={(unit) =>
                                                        unit.name
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1.5">
                                                <Label>
                                                    {ui(
                                                        t,
                                                        'form.line_description',
                                                    )}
                                                </Label>
                                                <Input
                                                    value={line.description}
                                                    onChange={(event) =>
                                                        updateLine(index, {
                                                            description:
                                                                event.target
                                                                    .value,
                                                        })
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1.5">
                                                <Label>
                                                    {ui(
                                                        t,
                                                        'form.line_quantity',
                                                    )}
                                                </Label>
                                                <Input
                                                    inputMode="decimal"
                                                    value={line.quantity}
                                                    onChange={(event) =>
                                                        updateLine(index, {
                                                            quantity:
                                                                event.target
                                                                    .value,
                                                        })
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1.5">
                                                <Label>
                                                    {ui(
                                                        t,
                                                        'form.line_unit_price',
                                                    )}
                                                </Label>
                                                <Input
                                                    inputMode="decimal"
                                                    value={line.unit_price}
                                                    onChange={(event) =>
                                                        updateLine(index, {
                                                            unit_price:
                                                                event.target
                                                                    .value,
                                                        })
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1.5">
                                                <Label>
                                                    {ui(
                                                        t,
                                                        'form.line_discount_percent',
                                                    )}
                                                </Label>
                                                <Input
                                                    inputMode="decimal"
                                                    value={
                                                        line.discount_percent
                                                    }
                                                    onChange={(event) =>
                                                        updateLine(index, {
                                                            discount_percent:
                                                                event.target
                                                                    .value,
                                                        })
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1.5">
                                                <Label>
                                                    {ui(
                                                        t,
                                                        'form.line_tax_rule',
                                                    )}
                                                </Label>
                                                <AsyncSelect<TaxRuleOption>
                                                    url={taxRuleUrl}
                                                    value={line.tax_rule_id}
                                                    onValueChange={(value) =>
                                                        updateLine(index, {
                                                            tax_rule_id: value,
                                                        })
                                                    }
                                                    onItemSelect={(rule) => {
                                                        updateLine(index, {
                                                            tax_rule_id: String(
                                                                rule.id,
                                                            ),
                                                            tax_percent:
                                                                rule.rate_percent,
                                                        });
                                                    }}
                                                    label={ui(
                                                        t,
                                                        'form.line_tax_rule',
                                                    )}
                                                    placeholder={ui(
                                                        t,
                                                        'form.line_tax_rule_placeholder',
                                                    )}
                                                    initialLabel={
                                                        initialTaxRuleLabel
                                                    }
                                                    leadingOption={{
                                                        value: '',
                                                        label: ui(
                                                            t,
                                                            'form.line_tax_rule_placeholder',
                                                        ),
                                                    }}
                                                    labelFn={(rule) =>
                                                        formatTaxRuleLabel(rule)
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1.5">
                                                <Label>
                                                    {ui(
                                                        t,
                                                        'form.line_tax_percent',
                                                    )}
                                                </Label>
                                                <Input
                                                    inputMode="decimal"
                                                    value={line.tax_percent}
                                                    onChange={(event) =>
                                                        updateLine(index, {
                                                            tax_percent:
                                                                event.target
                                                                    .value,
                                                        })
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1.5">
                                                <Label>
                                                    {ui(t, 'form.line_notes')}
                                                </Label>
                                                <Input
                                                    value={line.notes}
                                                    onChange={(event) =>
                                                        updateLine(index, {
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
                                                onClick={() =>
                                                    removeLine(index)
                                                }
                                                className="text-destructive-foreground"
                                            >
                                                <Trash2 className="size-3.5" />
                                                {ui(t, 'form.remove_line')}
                                            </Button>
                                        </div>
                                    </div>
                                );
                            })}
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
                        {ui(t, 'form.cancel')}
                    </Button>
                    <Button
                        type="button"
                        onClick={() => void handleSubmit()}
                        disabled={isSaving}
                        data-testid="recurring-document-form-submit"
                    >
                        {ui(
                            t,
                            isSaving
                                ? 'form.submitting'
                                : isEditing
                                  ? 'form.submit_update'
                                  : 'form.submit_create',
                        )}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

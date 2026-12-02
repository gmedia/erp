'use client';
import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import {
    EntityFormItemActionsCell,
    EntityFormItemEmptyRow,
    EntityFormItemSectionHeader,
} from '@/components/common/EntityFormItemTable';
import { InputField } from '@/components/common/InputField';
import { PostedDocumentLockNotice } from '@/components/common/PostedDocumentLockNotice';
import SelectField from '@/components/common/SelectField';
import { TextareaField } from '@/components/common/TextareaField';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityFormItemDialog } from '@/hooks/useEntityFormItemDialog';
import { useResetFormOnDefaultValues } from '@/hooks/useResetFormOnDefaultValues';
import { type ArReceipt, type ArReceiptFormData } from '@/types/ar-receipt';
import { toDateInputValue } from '@/utils/date-format';
import { FORMAT_LOCALE } from '@/utils/formatters';
import {
    formatCurrencyByRegionalSettings,
    getRegionalNumberFormatSettings,
} from '@/utils/number-format';
import { isPostedDocumentLocked } from '@/utils/posted-document-lock';
import { arReceiptFormSchema } from '@/utils/schemas';
import { zodResolver } from '@hookform/resolvers/zod';
import { memo, useEffect, useMemo, useRef } from 'react';
import { type Resolver, useFieldArray, useForm } from 'react-hook-form';
import { ArReceiptAllocationFormDialog } from './ArReceiptAllocationFormDialog';
interface ArReceiptFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    arReceipt?: ArReceipt | null;
    item?: ArReceipt | null;
    entity?: ArReceipt | null;
    onSubmit: (data: ArReceiptFormData) => void;
    isLoading?: boolean;
}
const getArReceiptFormDefaults = (
    arReceipt?: ArReceipt | null,
): ArReceiptFormData => {
    if (!arReceipt) {
        return {
            customer_id: '',
            branch_id: '',
            fiscal_year_id: '',
            receipt_date: toDateInputValue(new Date()),
            payment_method: 'bank_transfer',
            bank_account_id: '',
            currency: getRegionalNumberFormatSettings().currency,
            total_amount: 0,
            reference: '',
            status: 'draft',
            notes: '',
            allocations: [],
        };
    }
    return {
        customer_id: arReceipt.customer?.id
            ? String(arReceipt.customer.id)
            : '',
        branch_id: arReceipt.branch?.id ? String(arReceipt.branch.id) : '',
        fiscal_year_id: arReceipt.fiscal_year?.id
            ? String(arReceipt.fiscal_year.id)
            : '',
        receipt_date: arReceipt.receipt_date
            ? toDateInputValue(arReceipt.receipt_date)
            : toDateInputValue(new Date()),
        payment_method: arReceipt.payment_method,
        bank_account_id: arReceipt.bank_account?.id
            ? String(arReceipt.bank_account.id)
            : '',
        currency:
            arReceipt.currency || getRegionalNumberFormatSettings().currency,
        total_amount: Number(arReceipt.total_amount || 0),
        reference: arReceipt.reference || '',
        status: arReceipt.status,
        notes: arReceipt.notes || '',
        allocations: (arReceipt.allocations || []).length
            ? (arReceipt.allocations || []).map((it) => ({
                  customer_invoice_id: it.customer_invoice_id
                      ? String(it.customer_invoice_id)
                      : '',
                  invoice_label: it.invoice_number || '',
                  allocated_amount: Number(it.allocated_amount || 0),
                  discount_given: Number(it.discount_given || 0),
                  notes: it.notes || '',
              }))
            : [],
    };
};
export const ArReceiptForm = memo<ArReceiptFormProps>(function ArReceiptForm({
    open,
    onOpenChange,
    arReceipt,
    item,
    entity,
    onSubmit,
    isLoading = false,
}) {
    const { t } = useTranslation();
    const fl = (key: string, fallback: string) => {
        const translated = t(`form_fields.ar_receipts.${key}`);
        return translated === `form_fields.ar_receipts.${key}`
            ? fallback
            : translated;
    };
    const tc = (key: string, fallback: string) => {
        const translated = t(key);
        return translated === key ? fallback : translated;
    };
    const activeArReceipt = arReceipt || item || entity;
    const isLocked = isPostedDocumentLocked(activeArReceipt);
    const defaultValues = useMemo(
        () => getArReceiptFormDefaults(activeArReceipt),
        [activeArReceipt],
    );
    const form = useForm<ArReceiptFormData, unknown, ArReceiptFormData>({
        resolver: zodResolver(arReceiptFormSchema) as Resolver<
            ArReceiptFormData,
            unknown,
            ArReceiptFormData
        >,
        defaultValues,
    });
    const { fields, append, remove, update, replace } = useFieldArray({
        control: form.control,
        name: 'allocations',
    });
    const watchedAllocations = form.watch('allocations');
    const selectedCurrency = form.watch('currency');
    const selectedCustomerId = form.watch('customer_id');
    const {
        isItemDialogOpen,
        item: selectedItem,
        handleCreateNewItem,
        handleEditItem,
        handleItemDialogOpenChange,
        handleSaveItem,
    } = useEntityFormItemDialog({
        items: watchedAllocations,
        appendItem: append,
        updateItem: update,
    });
    useResetFormOnDefaultValues(form, defaultValues);
    const previousCustomerIdRef = useRef(selectedCustomerId);
    useEffect(() => {
        const previous = previousCustomerIdRef.current;
        previousCustomerIdRef.current = selectedCustomerId;
        if (previous && previous !== selectedCustomerId) {
            replace([]);
        }
    }, [selectedCustomerId, replace]);
    const arReceiptStatusOptions = [
        { value: 'draft', label: fl('status_draft', 'Draft') },
        { value: 'confirmed', label: fl('status_confirmed', 'Confirmed') },
        { value: 'reconciled', label: fl('status_reconciled', 'Reconciled') },
        { value: 'cancelled', label: fl('status_cancelled', 'Cancelled') },
        { value: 'void', label: fl('status_void', 'Void') },
    ];
    const arReceiptPaymentMethodOptions = [
        {
            value: 'bank_transfer',
            label: fl('method_bank_transfer', 'Bank Transfer'),
        },
        { value: 'cash', label: fl('method_cash', 'Cash') },
        { value: 'check', label: fl('method_check', 'Check') },
        { value: 'giro', label: fl('method_giro', 'Giro') },
        {
            value: 'credit_card',
            label: fl('method_credit_card', 'Credit Card'),
        },
        { value: 'other', label: fl('method_other', 'Other') },
    ];
    const handleSubmit = (data: ArReceiptFormData) => {
        onSubmit({
            ...data,
            allocations: data.allocations.map((alloc) =>
                Object.fromEntries(
                    Object.entries(alloc).filter(
                        ([key]) => key !== 'invoice_label',
                    ),
                ),
            ) as typeof data.allocations,
        });
    };
    return (
        <>
            <EntityForm
                form={form}
                open={open}
                onOpenChange={onOpenChange}
                title={
                    activeArReceipt
                        ? fl('edit_title', 'Edit AR Receipt')
                        : fl('add_title', 'Add AR Receipt')
                }
                onSubmit={handleSubmit}
                isLoading={isLoading}
                className="sm:max-w-[1100px]"
            >
                <PostedDocumentLockNotice locked={isLocked} />
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <AsyncSelectField
                        name="customer_id"
                        label={fl('customer', 'Customer')}
                        placeholder={fl(
                            'customer_placeholder',
                            'Select Customer',
                        )}
                        url="/api/customers"
                    />
                    <AsyncSelectField
                        name="branch_id"
                        label={fl('branch', 'Branch')}
                        placeholder={fl('branch_placeholder', 'Select Branch')}
                        url="/api/branches"
                    />
                    <AsyncSelectField
                        name="fiscal_year_id"
                        label={fl('fiscal_year', 'Fiscal Year')}
                        placeholder={fl(
                            'fiscal_year_placeholder',
                            'Select Fiscal Year',
                        )}
                        url="/api/fiscal-years"
                        preferredMetaKey="preferred_fiscal_year_id"
                    />
                    <DatePickerField
                        name="receipt_date"
                        label={fl('receipt_date', 'Receipt Date')}
                    />
                    <SelectField
                        name="payment_method"
                        label={fl('payment_method', 'Payment Method')}
                        options={arReceiptPaymentMethodOptions}
                        placeholder={fl(
                            'payment_method_placeholder',
                            'Select Payment Method',
                        )}
                    />
                    <AsyncSelectField
                        name="bank_account_id"
                        label={fl('bank_account', 'Bank Account')}
                        placeholder={fl(
                            'bank_account_placeholder',
                            'Select Bank Account',
                        )}
                        url="/api/accounts?is_active=1&has_children=0"
                    />
                    <InputField
                        name="total_amount"
                        label={fl('total_amount', 'Total Amount')}
                        type="number"
                        min={0}
                        step={0.01}
                        disabled={isLocked}
                    />
                    <InputField
                        name="reference"
                        label={fl('reference', 'Reference')}
                        placeholder={fl(
                            'reference_placeholder',
                            'e.g., Bank reference number',
                        )}
                    />
                    <SelectField
                        name="status"
                        label={fl('status', 'Status')}
                        options={arReceiptStatusOptions}
                        placeholder={fl('status_placeholder', 'Select Status')}
                    />
                </div>
                <TextareaField
                    name="notes"
                    label={fl('notes', 'Notes')}
                    placeholder={fl('notes_placeholder', 'Additional notes...')}
                />
                <EntityFormItemSectionHeader
                    title={fl('allocations_title', 'Allocations')}
                    onAddItem={handleCreateNewItem}
                    locked={isLocked}
                />
                <Table>
                    {fields.length === 0 ? (
                        <TableBody>
                            <EntityFormItemEmptyRow
                                colSpan={5}
                                message={tc(
                                    'common.no_items_added_hint',
                                    "No items added yet. Click 'Add Item' to start.",
                                )}
                            />
                        </TableBody>
                    ) : (
                        <>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="w-12">#</TableHead>
                                    <TableHead>
                                        {fl('column_invoice', 'Invoice')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {fl(
                                            'column_allocated_amount',
                                            'Allocated Amount',
                                        )}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {fl(
                                            'column_discount_given',
                                            'Discount Given',
                                        )}
                                    </TableHead>
                                    <TableHead className="w-20">
                                        {fl('column_actions', 'Actions')}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {fields.map((field, index) => (
                                    <TableRow key={field.id}>
                                        <TableCell className="font-mono text-xs text-muted-foreground">
                                            {String(index + 1)}
                                        </TableCell>
                                        <TableCell>
                                            <div className="font-medium">
                                                {field.invoice_label ||
                                                    fl(
                                                        'no_invoice',
                                                        'No Invoice',
                                                    )}
                                            </div>
                                        </TableCell>
                                        <TableCell className="text-right">
                                            {formatCurrencyByRegionalSettings(
                                                field.allocated_amount,
                                                {
                                                    locale: FORMAT_LOCALE,
                                                    currency: selectedCurrency,
                                                    minimumFractionDigits: 0,
                                                    maximumFractionDigits: 2,
                                                },
                                            )}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            {formatCurrencyByRegionalSettings(
                                                field.discount_given || 0,
                                                {
                                                    locale: FORMAT_LOCALE,
                                                    currency: selectedCurrency,
                                                    minimumFractionDigits: 0,
                                                    maximumFractionDigits: 2,
                                                },
                                            )}
                                        </TableCell>
                                        <EntityFormItemActionsCell
                                            index={index}
                                            onEdit={() => handleEditItem(index)}
                                            onRemove={() => remove(index)}
                                            locked={isLocked}
                                        />
                                    </TableRow>
                                ))}
                            </TableBody>
                        </>
                    )}
                </Table>
            </EntityForm>
            <ArReceiptAllocationFormDialog
                open={isItemDialogOpen}
                onOpenChange={handleItemDialogOpenChange}
                item={selectedItem}
                onSave={handleSaveItem}
                customerId={selectedCustomerId}
            />
        </>
    );
});

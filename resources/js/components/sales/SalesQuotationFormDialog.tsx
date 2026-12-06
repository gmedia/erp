'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { memo, useEffect, useMemo, useState } from 'react';
import { type Resolver, useFieldArray, useForm } from 'react-hook-form';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { EntityFormItemSectionHeader } from '@/components/common/EntityFormItemTable';
import { InputField } from '@/components/common/InputField';
import { TextareaField } from '@/components/common/TextareaField';
import { TransactionLineItemsTable } from '@/components/common/TransactionLineItemsTable';
import {
    customerCategoryIdOf,
    mapSalesItemsToFormDefaults,
} from '@/components/sales/sales-document-helpers';
import { SalesQuotationItemFormDialog } from '@/components/sales/SalesQuotationItemFormDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityFormItemDialog } from '@/hooks/useEntityFormItemDialog';
import { useResetFormOnDefaultValues } from '@/hooks/useResetFormOnDefaultValues';
import {
    type SalesQuotation,
    type SalesQuotationFormData,
    type SalesQuotationItemFormData,
} from '@/types/sales-quotation';
import { toDateInputValue } from '@/utils/date-format';
import { salesQuotationFormSchema } from '@/utils/schemas';

interface SalesQuotationFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    salesQuotation?: SalesQuotation | null;
    item?: SalesQuotation | null;
    entity?: SalesQuotation | null;
    onSubmit: (data: SalesQuotationFormData) => void;
    isLoading?: boolean;
}

const getSalesQuotationFormDefaults = (
    quotation?: SalesQuotation | null,
): SalesQuotationFormData => {
    if (!quotation) {
        return {
            customer_id: '',
            branch_id: '',
            department_id: '',
            quotation_date: toDateInputValue(new Date()),
            valid_until: '',
            payment_terms: '',
            notes: '',
            items: [],
        };
    }

    return {
        customer_id: quotation.customer?.id
            ? String(quotation.customer.id)
            : '',
        branch_id: quotation.branch?.id ? String(quotation.branch.id) : '',
        department_id: quotation.department?.id
            ? String(quotation.department.id)
            : '',
        quotation_date: quotation.quotation_date
            ? toDateInputValue(quotation.quotation_date)
            : toDateInputValue(new Date()),
        valid_until: quotation.valid_until
            ? toDateInputValue(quotation.valid_until)
            : '',
        payment_terms: quotation.payment_terms || '',
        notes: quotation.notes || '',
        items: mapSalesItemsToFormDefaults(quotation.items),
    };
};

export const SalesQuotationFormDialog = memo<SalesQuotationFormDialogProps>(
    function SalesQuotationFormDialog({
        open,
        onOpenChange,
        salesQuotation,
        item,
        entity,
        onSubmit,
        isLoading = false,
    }) {
        const { t } = useTranslation();
        const fl = (key: string, fallback: string) => {
            const translated = t(`form_fields.sales_quotations.${key}`);
            return translated === `form_fields.sales_quotations.${key}`
                ? fallback
                : translated;
        };
        const active = salesQuotation || item || entity;
        const defaultValues = useMemo(
            () => getSalesQuotationFormDefaults(active),
            [active],
        );

        const form = useForm<SalesQuotationFormData>({
            resolver: zodResolver(salesQuotationFormSchema) as Resolver<
                SalesQuotationFormData,
                unknown,
                SalesQuotationFormData
            >,
            defaultValues,
        });

        const { fields, append, remove, update } = useFieldArray({
            control: form.control,
            name: 'items',
        });
        const watchedItems = form.watch('items');
        const branchId = form.watch('branch_id');
        const quotationDate = form.watch('quotation_date');
        const [customerCategoryId, setCustomerCategoryId] = useState(
            customerCategoryIdOf(active),
        );

        useEffect(() => {
            setCustomerCategoryId(customerCategoryIdOf(active));
        }, [active, open]);

        const {
            isItemDialogOpen,
            item: selectedItem,
            handleCreateNewItem,
            handleEditItem,
            handleItemDialogOpenChange,
            handleSaveItem,
        } = useEntityFormItemDialog<SalesQuotationItemFormData>({
            items: watchedItems,
            appendItem: append,
            updateItem: update,
        });

        useResetFormOnDefaultValues(form, defaultValues);

        const handleFormSubmit = (data: SalesQuotationFormData) => {
            onSubmit(data);
        };

        return (
            <>
                <EntityForm
                    form={form}
                    open={open}
                    onOpenChange={onOpenChange}
                    title={
                        active
                            ? fl('edit_title', 'Edit Sales Quotation')
                            : fl('add_title', 'Add Sales Quotation')
                    }
                    onSubmit={handleFormSubmit}
                    isLoading={isLoading}
                    className="sm:max-w-[1100px]"
                >
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <AsyncSelectField
                            name="customer_id"
                            label={fl('customer', 'Customer')}
                            placeholder={fl(
                                'customer_placeholder',
                                'Select Customer',
                            )}
                            url="/api/customers"
                            initialLabel={active?.customer?.name}
                            onItemSelect={(customer) => {
                                setCustomerCategoryId(
                                    customerCategoryIdOf({ customer }),
                                );
                            }}
                        />
                        <AsyncSelectField
                            name="branch_id"
                            label={fl('branch', 'Branch')}
                            placeholder={fl(
                                'branch_placeholder',
                                'Select Branch',
                            )}
                            url="/api/branches"
                            initialLabel={active?.branch?.name}
                        />
                        <DatePickerField
                            name="quotation_date"
                            label={fl('quotation_date', 'Quotation Date')}
                        />
                        <DatePickerField
                            name="valid_until"
                            label={fl('valid_until', 'Valid Until')}
                        />
                        <InputField
                            name="payment_terms"
                            label={fl('payment_terms', 'Payment Terms')}
                            placeholder={fl(
                                'payment_terms_placeholder',
                                'e.g., Net 30',
                            )}
                        />
                    </div>
                    <TextareaField
                        name="notes"
                        label={fl('notes', 'Notes')}
                        placeholder={fl(
                            'notes_placeholder',
                            'Additional notes...',
                        )}
                    />

                    <EntityFormItemSectionHeader
                        title={fl('items_title', 'Quotation Items')}
                        onAddItem={handleCreateNewItem}
                    />

                    <TransactionLineItemsTable
                        items={fields}
                        includeDiscount
                        onEdit={handleEditItem}
                        onRemove={remove}
                    />
                </EntityForm>

                <SalesQuotationItemFormDialog
                    open={isItemDialogOpen}
                    onOpenChange={handleItemDialogOpenChange}
                    item={selectedItem ?? null}
                    onSave={handleSaveItem}
                    branchId={branchId}
                    transactionDate={quotationDate}
                    customerCategoryId={customerCategoryId}
                />
            </>
        );
    },
);

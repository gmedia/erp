'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { memo, useMemo } from 'react';
import { useFieldArray, useForm, type Resolver } from 'react-hook-form';

import { DraftPrefillBanner } from '@/components/assistant/DraftPrefillBanner';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { TextareaField } from '@/components/common/TextareaField';
import {
    customerCategoryIdOf,
    mapSalesDraftItemsToFormDefaults,
    mapSalesItemsToFormDefaults,
} from '@/components/sales/sales-document-helpers';
import {
    SalesDocumentCustomerBranchFields,
    SalesDocumentItemsSection,
    useCustomerCategoryState,
    useFallbackTranslator,
} from '@/components/sales/sales-document-shared';
import { SalesQuotationItemFormDialog } from '@/components/sales/SalesQuotationItemFormDialog';
import { useEntityFormItemDialog } from '@/hooks/useEntityFormItemDialog';
import { useResetFormOnDefaultValues } from '@/hooks/useResetFormOnDefaultValues';
import {
    prefillId,
    prefillString,
    type DraftActionItem,
} from '@/lib/assistant-draft-prefill';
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
    draftPrefill?: DraftActionItem | null;
}

const getSalesQuotationFormDefaults = (
    quotation?: SalesQuotation | null,
    draftPrefill?: DraftActionItem | null,
): SalesQuotationFormData => {
    if (!quotation) {
        const prefill = draftPrefill?.prefill ?? {};

        return {
            customer_id: prefillId(prefill.customer_id),
            branch_id: prefillId(prefill.branch_id),
            department_id: '',
            quotation_date: toDateInputValue(new Date()),
            valid_until: prefillString(prefill.valid_until) ?? '',
            payment_terms: '',
            notes: prefillString(prefill.notes) ?? '',
            items: mapSalesDraftItemsToFormDefaults(prefill.items),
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
        draftPrefill = null,
    }) {
        const translate = useFallbackTranslator();
        const fl = (key: string, fallback: string) =>
            translate(`form_fields.sales_quotations.${key}`, fallback);
        const active = salesQuotation || item || entity;
        const isDraftPrefilled = draftPrefill !== null && !active;
        const defaultValues = useMemo(
            () => getSalesQuotationFormDefaults(active, draftPrefill),
            [active, draftPrefill],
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
        const { customerCategoryId, setCustomerCategoryId } =
            useCustomerCategoryState(active, open);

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
                    {isDraftPrefilled && (
                        <DraftPrefillBanner warnings={draftPrefill?.warnings} />
                    )}
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <SalesDocumentCustomerBranchFields
                            customerLabel={fl('customer', 'Customer')}
                            customerPlaceholder={fl(
                                'customer_placeholder',
                                'Select Customer',
                            )}
                            customerInitialLabel={active?.customer?.name}
                            branchLabel={fl('branch', 'Branch')}
                            branchPlaceholder={fl(
                                'branch_placeholder',
                                'Select Branch',
                            )}
                            branchInitialLabel={active?.branch?.name}
                            onCustomerSelect={(customer) => {
                                setCustomerCategoryId(
                                    customerCategoryIdOf({ customer }),
                                );
                            }}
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

                    <SalesDocumentItemsSection
                        title={fl('items_title', 'Quotation Items')}
                        items={fields}
                        onAddItem={handleCreateNewItem}
                        onEditItem={handleEditItem}
                        onRemoveItem={remove}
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

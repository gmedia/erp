'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useMemo } from 'react';
import { useForm } from 'react-hook-form';
import * as z from 'zod';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import { InputField } from '@/components/common/InputField';
import { TextareaField } from '@/components/common/TextareaField';
import { LabelText } from '@/components/common/TranslatedText';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Form } from '@/components/ui/form';

import {
    namedOptionLabel,
    namedOptionValue,
    type CrmOpportunity,
} from './crm-helpers';

const opportunityFormSchema = z.object({
    branch_id: z.string().optional(),
    title: z.string().trim().min(1).max(255),
    customer_id: z.string().optional(),
    crm_lead_id: z.string().optional(),
    owner_id: z.string().optional(),
    probability: z.string().regex(/^(100|[1-9]?\d)$/),
    expected_amount: z.string().regex(/^\d{1,14}(\.\d{1,2})?$/),
    currency: z.string().length(3),
    expected_close_date: z.string().optional(),
    notes: z.string().max(5000).optional(),
});

export type CrmOpportunityFormValues = z.infer<typeof opportunityFormSchema>;

const getDefaults = (
    opportunity?: CrmOpportunity | null,
): CrmOpportunityFormValues => {
    if (!opportunity) {
        return {
            branch_id: '',
            title: '',
            customer_id: '',
            crm_lead_id: '',
            owner_id: '',
            probability: '10',
            expected_amount: '0',
            currency: 'IDR',
            expected_close_date: '',
            notes: '',
        };
    }

    return {
        branch_id: String(opportunity.branch_id),
        title: opportunity.title,
        customer_id: opportunity.customer
            ? String(opportunity.customer.id)
            : '',
        crm_lead_id: opportunity.crm_lead_id
            ? String(opportunity.crm_lead_id)
            : '',
        owner_id: opportunity.owner ? String(opportunity.owner.id) : '',
        probability: String(opportunity.probability),
        expected_amount: String(opportunity.expected_amount),
        currency: opportunity.currency,
        expected_close_date: opportunity.expected_close_date ?? '',
        notes: opportunity.notes ?? '',
    };
};

/**
 * Payload API: FK tetap numerik (`customer_id`, `crm_lead_id`, `owner_id`, `branch_id`).
 * `stage`/`status` tidak dikirim; perubahan tahap lewat endpoint transition.
 */
export function toCrmOpportunityPayload(
    values: CrmOpportunityFormValues,
    isCreate: boolean,
) {
    const toId = (value: string | undefined) => (value ? Number(value) : null);

    return {
        ...(isCreate ? { branch_id: Number(values.branch_id) } : {}),
        customer_id: toId(values.customer_id),
        crm_lead_id: toId(values.crm_lead_id),
        owner_id: toId(values.owner_id),
        title: values.title,
        probability: Number(values.probability),
        expected_amount: values.expected_amount,
        currency: values.currency.toUpperCase(),
        expected_close_date: values.expected_close_date || null,
        notes: values.notes || null,
    };
}

type CrmOpportunityFormProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: CrmOpportunity | null;
    onSubmit: (values: CrmOpportunityFormValues) => void;
    isLoading?: boolean;
};

export function CrmOpportunityForm({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<CrmOpportunityFormProps>) {
    const defaults = useMemo(() => getDefaults(entity), [entity]);
    const form = useForm<CrmOpportunityFormValues>({
        resolver: zodResolver(opportunityFormSchema),
        defaultValues: defaults,
    });

    useEffect(() => {
        form.reset(defaults);
    }, [form, defaults]);

    const isCreate = !entity;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-[640px]">
                <DialogHeader>
                    <DialogTitle>
                        <LabelText
                            label={
                                isCreate
                                    ? {
                                          key: 'page.crm_opportunities.add_title',
                                          fallback: 'Add Opportunity',
                                      }
                                    : {
                                          key: 'page.crm_opportunities.edit_title',
                                          fallback: 'Edit Opportunity',
                                      }
                            }
                        />
                    </DialogTitle>
                </DialogHeader>
                <Form {...form}>
                    <form
                        className="grid gap-3 sm:grid-cols-2"
                        onSubmit={form.handleSubmit((values) =>
                            onSubmit(values),
                        )}
                    >
                        {isCreate && (
                            <AsyncSelectField
                                name="branch_id"
                                label={{
                                    key: 'form_fields.crm_opportunities.branch',
                                    fallback: 'Branch',
                                }}
                                url="/api/branches"
                                labelFn={namedOptionLabel}
                                valueFn={namedOptionValue}
                            />
                        )}
                        <InputField
                            name="title"
                            className="sm:col-span-2"
                            label={{
                                key: 'form_fields.crm_opportunities.title',
                                fallback: 'Opportunity Title',
                            }}
                        />
                        <AsyncSelectField
                            name="customer_id"
                            label={{
                                key: 'form_fields.crm_opportunities.customer',
                                fallback: 'Customer',
                            }}
                            url="/api/customers"
                            initialLabel={entity?.customer?.name}
                            labelFn={namedOptionLabel}
                            valueFn={namedOptionValue}
                        />
                        <AsyncSelectField
                            name="owner_id"
                            label={{
                                key: 'form_fields.crm_opportunities.owner',
                                fallback: 'Owner',
                            }}
                            url="/api/employees"
                            initialLabel={entity?.owner?.name}
                            labelFn={namedOptionLabel}
                            valueFn={namedOptionValue}
                        />
                        <InputField
                            name="expected_amount"
                            type="number"
                            step="0.01"
                            min={0}
                            label={{
                                key: 'form_fields.crm_opportunities.expected_amount',
                                fallback: 'Expected Amount',
                            }}
                        />
                        <InputField
                            name="probability"
                            type="number"
                            min={0}
                            max={100}
                            step={1}
                            label={{
                                key: 'form_fields.crm_opportunities.probability',
                                fallback: 'Probability (%)',
                            }}
                        />
                        <InputField
                            name="currency"
                            maxLength={3}
                            label={{
                                key: 'form_fields.crm_opportunities.currency',
                                fallback: 'Currency',
                            }}
                        />
                        <DatePickerField
                            name="expected_close_date"
                            label={{
                                key: 'form_fields.crm_opportunities.expected_close_date',
                                fallback: 'Expected Close Date',
                            }}
                        />
                        <TextareaField
                            name="notes"
                            className="sm:col-span-2"
                            rows={3}
                            label={{
                                key: 'form_fields.crm_opportunities.notes',
                                fallback: 'Notes',
                            }}
                        />
                        <DialogFooter className="sm:col-span-2">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => onOpenChange(false)}
                            >
                                <LabelText
                                    label={{
                                        key: 'common.cancel',
                                        fallback: 'Cancel',
                                    }}
                                />
                            </Button>
                            <Button type="submit" disabled={isLoading}>
                                <LabelText
                                    label={{
                                        key: 'common.save',
                                        fallback: 'Save',
                                    }}
                                />
                            </Button>
                        </DialogFooter>
                    </form>
                </Form>
            </DialogContent>
        </Dialog>
    );
}

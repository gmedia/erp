'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useMemo } from 'react';
import { useForm } from 'react-hook-form';
import * as z from 'zod';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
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
    CRM_LEAD_SOURCES,
    crmEnumLabel,
    type CrmLead,
    namedOptionLabel,
    namedOptionValue,
} from './crm-helpers';

const leadFormSchema = z.object({
    branch_id: z.string().min(1),
    owner_id: z.string().optional(),
    source: z.enum(CRM_LEAD_SOURCES),
    company_name: z.string().trim().min(1).max(255),
    contact_name: z.string().trim().min(1).max(255),
    email: z.string().email().max(255).or(z.literal('')).optional(),
    phone: z.string().max(50).optional(),
    address: z.string().max(2000).optional(),
    estimated_value: z.string().regex(/^\d{1,12}(\.\d{1,2})?$/),
    currency: z.string().length(3),
    notes: z.string().max(5000).optional(),
});

export type CrmLeadFormValues = z.infer<typeof leadFormSchema>;

const sourceOptions = CRM_LEAD_SOURCES.map((source) => ({
    value: source,
    label: crmEnumLabel('lead_source', source),
}));

const getDefaults = (lead?: CrmLead | null): CrmLeadFormValues => {
    if (!lead) {
        return {
            branch_id: '',
            owner_id: '',
            source: 'referral',
            company_name: '',
            contact_name: '',
            email: '',
            phone: '',
            address: '',
            estimated_value: '0',
            currency: 'IDR',
            notes: '',
        };
    }

    return {
        branch_id: String(lead.branch?.id ?? ''),
        owner_id: lead.owner ? String(lead.owner.id) : '',
        source: lead.source as CrmLeadFormValues['source'],
        company_name: lead.company_name,
        contact_name: lead.contact_name,
        email: lead.email ?? '',
        phone: lead.phone ?? '',
        address: lead.address ?? '',
        estimated_value: String(lead.estimated_value),
        currency: lead.currency,
        notes: lead.notes ?? '',
    };
};

/** Payload API: FK (`branch_id`, `owner_id`) tetap numerik; kosong dikirim sebagai null. */
export function toCrmLeadPayload(values: CrmLeadFormValues, isCreate: boolean) {
    return {
        ...(isCreate ? { branch_id: Number(values.branch_id) } : {}),
        owner_id: values.owner_id ? Number(values.owner_id) : null,
        source: values.source,
        company_name: values.company_name,
        contact_name: values.contact_name,
        email: values.email || null,
        phone: values.phone || null,
        address: values.address || null,
        estimated_value: values.estimated_value,
        currency: values.currency.toUpperCase(),
        notes: values.notes || null,
    };
}

type CrmLeadFormProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: CrmLead | null;
    onSubmit: (values: CrmLeadFormValues) => void;
    isLoading?: boolean;
};

export function CrmLeadForm({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<CrmLeadFormProps>) {
    const defaults = useMemo(() => getDefaults(entity), [entity]);
    const form = useForm<CrmLeadFormValues>({
        resolver: zodResolver(leadFormSchema),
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
                                          key: 'page.crm_leads.add_title',
                                          fallback: 'Add Lead',
                                      }
                                    : {
                                          key: 'page.crm_leads.edit_title',
                                          fallback: 'Edit Lead',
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
                                    key: 'form_fields.crm_leads.branch',
                                    fallback: 'Branch',
                                }}
                                url="/api/branches"
                                labelFn={namedOptionLabel}
                                valueFn={namedOptionValue}
                            />
                        )}
                        <AsyncSelectField
                            name="owner_id"
                            label={{
                                key: 'form_fields.crm_leads.owner',
                                fallback: 'Owner',
                            }}
                            url="/api/employees"
                            initialLabel={entity?.owner?.name}
                            labelFn={namedOptionLabel}
                            valueFn={namedOptionValue}
                        />
                        <SelectField
                            name="source"
                            label={{
                                key: 'form_fields.crm_leads.source',
                                fallback: 'Source',
                            }}
                            options={sourceOptions}
                        />
                        <InputField
                            name="company_name"
                            label={{
                                key: 'form_fields.crm_leads.company_name',
                                fallback: 'Company Name',
                            }}
                        />
                        <InputField
                            name="contact_name"
                            label={{
                                key: 'form_fields.crm_leads.contact_name',
                                fallback: 'Contact Person',
                            }}
                        />
                        <InputField
                            name="email"
                            type="email"
                            label={{
                                key: 'form_fields.crm_leads.email',
                                fallback: 'Email',
                            }}
                        />
                        <InputField
                            name="phone"
                            label={{
                                key: 'form_fields.crm_leads.phone',
                                fallback: 'Phone',
                            }}
                        />
                        <InputField
                            name="estimated_value"
                            type="number"
                            step="0.01"
                            min={0}
                            label={{
                                key: 'form_fields.crm_leads.estimated_value',
                                fallback: 'Estimated Value',
                            }}
                        />
                        <InputField
                            name="currency"
                            maxLength={3}
                            label={{
                                key: 'form_fields.crm_leads.currency',
                                fallback: 'Currency',
                            }}
                        />
                        <TextareaField
                            name="address"
                            className="sm:col-span-2"
                            rows={2}
                            label={{
                                key: 'form_fields.crm_leads.address',
                                fallback: 'Address',
                            }}
                        />
                        <TextareaField
                            name="notes"
                            className="sm:col-span-2"
                            rows={3}
                            label={{
                                key: 'form_fields.crm_leads.notes',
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

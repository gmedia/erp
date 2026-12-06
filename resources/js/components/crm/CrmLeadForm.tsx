'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useMemo } from 'react';
import { useForm } from 'react-hook-form';
import * as z from 'zod';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { TextareaField } from '@/components/common/TextareaField';
import { usePermissions } from '@/hooks/usePermissions';

import { CrmFormDialog } from './CrmFormDialog';
import {
    CRM_LEAD_SOURCES,
    CRM_LEAD_STATUSES,
    crmEnumLabel,
    type CrmLead,
    namedOptionLabel,
    namedOptionValue,
} from './crm-helpers';

const leadFormSchema = z.object({
    branch_id: z.string().min(1),
    owner_id: z.string().optional(),
    source: z.enum(CRM_LEAD_SOURCES),
    status: z.enum(CRM_LEAD_STATUSES.filter((s) => s !== 'converted')),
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

const editableStatusOptions = CRM_LEAD_STATUSES.filter(
    (status) => status !== 'converted',
).map((status) => ({
    value: status,
    label: crmEnumLabel('lead_status', status),
}));

const getDefaults = (lead?: CrmLead | null): CrmLeadFormValues => {
    if (!lead) {
        return {
            branch_id: '',
            owner_id: '',
            source: 'referral',
            status: 'new',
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
        status: lead.status as CrmLeadFormValues['status'],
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

/**
 * Payload API: FK (`branch_id`, `owner_id`) tetap numerik; kosong dikirim sebagai null.
 * `status` hanya dikirim saat ubah; POST menolaknya (`prohibited`).
 */
export function toCrmLeadPayload(values: CrmLeadFormValues, isCreate: boolean) {
    return {
        ...(isCreate
            ? { branch_id: Number(values.branch_id) }
            : { status: values.status }),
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
    const { can } = usePermissions();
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
        <CrmFormDialog
            open={open}
            onOpenChange={onOpenChange}
            isCreate={isCreate}
            title={{
                create: {
                    key: 'page.crm_leads.add_title',
                    fallback: 'Add Lead',
                },
                edit: {
                    key: 'page.crm_leads.edit_title',
                    fallback: 'Edit Lead',
                },
            }}
            form={form}
            branchLabel={{
                key: 'form_fields.crm_leads.branch',
                fallback: 'Branch',
            }}
            notesLabel={{
                key: 'form_fields.crm_leads.notes',
                fallback: 'Notes',
            }}
            onSubmit={onSubmit}
            isLoading={isLoading}
        >
            {can('user') && (
                <AsyncSelectField
                    name="owner_id"
                    label={{
                        key: 'form_fields.crm_leads.owner',
                        fallback: 'Owner',
                    }}
                    url="/api/users"
                    initialLabel={entity?.owner?.name}
                    labelFn={namedOptionLabel}
                    valueFn={namedOptionValue}
                />
            )}
            <SelectField
                name="source"
                label={{
                    key: 'form_fields.crm_leads.source',
                    fallback: 'Source',
                }}
                options={sourceOptions}
            />
            {!isCreate && (
                <SelectField
                    name="status"
                    label={{ key: 'column.status', fallback: 'Status' }}
                    options={editableStatusOptions}
                />
            )}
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
        </CrmFormDialog>
    );
}

'use client';

import { memo } from 'react';

import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import NameField from '@/components/common/NameField';
import {
    PartyBranchCategoryFields,
    PartyEmailPhoneFields,
} from '@/components/common/PartyContactFields';
import {
    emptyPartyTaxIdentity,
    PartyTaxIdentityFields,
    toPartyTaxIdentityFormValues,
} from '@/components/common/PartyTaxIdentityFields';
import SelectField from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import { TextareaField } from '@/components/common/TextareaField';
import { EntityCustomFieldsSection } from '@/components/custom-fields/EntityCustomFieldsSection';
import { FormDescription } from '@/components/ui/form';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';

import { Customer, CustomerFormData } from '@/types/entity';
import { customerFormSchema } from '@/utils/schemas';

interface CustomerFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: Customer | null;
    onSubmit: (data: CustomerFormData) => void;
    isLoading?: boolean;
}

const ft = (key: string, fallback: string) => ({
    key: `form_fields.customers.${key}`,
    fallback,
});

const statusOptions = [
    { value: 'active', label: ft('status_active', 'Active') },
    { value: 'inactive', label: ft('status_inactive', 'Inactive') },
];

const getCustomerFormDefaults = (
    entity?: Customer | null,
): CustomerFormData => {
    if (!entity) {
        return {
            name: '',
            email: '',
            phone: '',
            address: '',
            branch_id: '',
            category_id: '',
            status: 'active',
            notes: '',
            credit_limit: '',
            payment_reminders_enabled: true,
            ...emptyPartyTaxIdentity,
            custom_fields: {},
        };
    }

    return {
        custom_fields: Object.fromEntries(
            Object.entries(entity.custom_fields ?? {}).map(([key, value]) => [
                key,
                value ?? '',
            ]),
        ),
        name: entity.name,
        email: entity.email,
        phone: entity.phone || '',
        address: entity.address,
        branch_id:
            entity.branch && typeof entity.branch === 'object'
                ? String(entity.branch.id)
                : String(entity.branch),
        category_id:
            entity.category && typeof entity.category === 'object'
                ? String(entity.category.id)
                : String(entity.category_id),
        status: entity.status,
        notes: entity.notes || '',
        credit_limit: entity.credit_limit,
        payment_reminders_enabled: entity.payment_reminders_enabled ?? true,
        ...toPartyTaxIdentityFormValues(entity),
    };
};

export const CustomerForm = memo<CustomerFormProps>(function CustomerForm({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}) {
    const { t } = useTranslation();
    const tf = (key: string, fallback: string) => {
        const translated = t(`form_fields.customers.${key}`);
        return translated === `form_fields.customers.${key}`
            ? fallback
            : translated;
    };
    const form = useEntityForm<CustomerFormData, Customer>({
        schema: customerFormSchema,
        getDefaults: getCustomerFormDefaults,
        entity,
    });

    return (
        <EntityForm<CustomerFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={
                entity
                    ? tf('edit_title', 'Edit Customer')
                    : tf('add_title', 'Add New Customer')
            }
            onSubmit={onSubmit}
            isLoading={isLoading}
        >
            <NameField
                name="name"
                label={ft('name', 'Name')}
                placeholder={ft('name_placeholder', 'Customer name')}
            />
            <PartyEmailPhoneFields
                fl={ft}
                emailPlaceholder="customer@example.com"
                phonePlaceholder="+62 812 3456 7890"
            />
            <TextareaField
                name="address"
                label={ft('address', 'Address')}
                placeholder={ft('address_placeholder', 'Full address')}
                rows={3}
            />
            <PartyBranchCategoryFields
                fl={ft}
                categoryUrl="/api/customer-categories"
                categoryPlaceholder="Select a category"
                branchInitialLabel={
                    entity?.branch && typeof entity.branch === 'object'
                        ? entity.branch.name
                        : undefined
                }
                categoryInitialLabel={
                    entity?.category && typeof entity.category === 'object'
                        ? entity.category.name
                        : undefined
                }
            />
            <SelectField
                name="status"
                label={ft('status', 'Status')}
                options={statusOptions}
                placeholder={ft('status_placeholder', 'Select status')}
            />
            {/* Not type="number": the browser reports "50.000.000" as blank, which would save as no limit. */}
            <InputField
                name="credit_limit"
                label={ft('credit_limit', 'Credit limit')}
                inputMode="decimal"
                placeholder="0"
            >
                <FormDescription className="text-xs">
                    {tf(
                        'credit_limit_help',
                        'Blank or 0 means no credit limit.',
                    )}
                </FormDescription>
            </InputField>
            <SwitchField
                name="payment_reminders_enabled"
                label={ft(
                    'payment_reminders_enabled',
                    'Send automatic payment reminders',
                )}
            />
            <TextareaField
                name="notes"
                label={ft('notes', 'Notes')}
                placeholder={ft(
                    'notes_placeholder',
                    'Additional notes (optional)',
                )}
                rows={2}
            />
            <PartyTaxIdentityFields fl={ft} />
            <EntityCustomFieldsSection entity="customers" />
        </EntityForm>
    );
});

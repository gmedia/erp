'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import { TextareaField } from '@/components/common/TextareaField';
import { LabelText } from '@/components/common/TranslatedText';
import { useAuth } from '@/contexts/auth-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { useEntityFormDialog } from '@/hooks/useEntityFormDialog';
import { usePermissions } from '@/hooks/usePermissions';
import axiosInstance from '@/lib/axios';
import type { CustomerSubscription } from '@/types/subscription';
import { toDateInputValue } from '@/utils/date-format';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { useMemo } from 'react';
import { useWatch } from 'react-hook-form';
import {
    SUBSCRIPTION_API,
    SUBSCRIPTION_QUERY_KEY,
} from './subscription-helpers';
import {
    createSubscriptionFormSchema,
    type SubscriptionFormData,
} from './subscription-schemas';

interface SubscriptionFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** null = tambah, nilai = ubah draf. */
    entity: CustomerSubscription | null;
}

const INITIAL_STATUS_OPTIONS = [
    {
        value: 'draft',
        label: { key: 'page.subscriptions.status.draft', fallback: 'Draft' },
    },
    {
        value: 'trial',
        label: { key: 'page.subscriptions.status.trial', fallback: 'Trial' },
    },
];

const getDefaults = (
    entity?: CustomerSubscription | null,
): SubscriptionFormData => ({
    branch_id: entity ? String(entity.branch_id) : '',
    customer_id: entity ? String(entity.customer_id) : '',
    subscription_plan_id: entity ? String(entity.subscription_plan_id) : '',
    quantity: entity ? String(Number(entity.quantity)) : '1',
    start_date: toDateInputValue(entity?.start_date ?? new Date()),
    status: 'draft',
    auto_post_invoice: entity?.auto_post_invoice ?? false,
    recognize_deferred_revenue: entity?.recognize_deferred_revenue ?? false,
    notes: entity?.notes ?? '',
});

export function SubscriptionFormDialog({
    open,
    onOpenChange,
    entity,
}: Readonly<SubscriptionFormDialogProps>) {
    const { can } = usePermissions();
    const { employee } = useAuth();
    const canPickGlobal = can('view_all_branches');
    const ownBranchId =
        employee?.current_employment?.branch_id ?? employee?.branch_id ?? null;
    const lockedBranchId =
        !canPickGlobal && ownBranchId !== null ? String(ownBranchId) : null;
    const showBranchField = lockedBranchId === null;

    const schema = useMemo(
        () => createSubscriptionFormSchema(showBranchField),
        [showBranchField],
    );

    const form = useEntityForm<SubscriptionFormData, CustomerSubscription>({
        schema,
        getDefaults,
        entity,
    });

    const { isEdit, save, shellProps } = useEntityFormDialog({
        open,
        onOpenChange,
        entity,
        form,
        getDefaults,
        queryKey: SUBSCRIPTION_QUERY_KEY,
        saveFailedKey: 'page.subscriptions.save_failed',
        addTitleKey: 'page.subscriptions.form.add_title',
        editTitleKey: 'page.subscriptions.form.edit_title',
    });

    const branchId = useWatch({ control: form.control, name: 'branch_id' });
    const effectiveBranchId = lockedBranchId ?? branchId ?? '';
    const customerUrl = effectiveBranchId
        ? `/api/customers?branch_id=${effectiveBranchId}`
        : '/api/customers';

    const handleSave = (values: SubscriptionFormData) => {
        const common = {
            subscription_plan_id: Number(values.subscription_plan_id),
            quantity: values.quantity,
            start_date: values.start_date,
            auto_post_invoice: values.auto_post_invoice,
            recognize_deferred_revenue: values.recognize_deferred_revenue,
            notes: values.notes === '' ? null : values.notes,
        };

        return save(() =>
            isEdit && entity
                ? // Cabang, pelanggan, dan status tidak dapat diubah lewat PUT.
                  axiosInstance.put(
                      `${SUBSCRIPTION_API}/${entity.ulid}`,
                      common,
                  )
                : axiosInstance.post(SUBSCRIPTION_API, {
                      ...common,
                      branch_id: lockedBranchId
                          ? Number(lockedBranchId)
                          : Number(values.branch_id),
                      customer_id: Number(values.customer_id),
                      status: values.status,
                  }),
        );
    };

    return (
        <EntityForm form={form} onSubmit={handleSave} {...shellProps}>
            {showBranchField ? (
                <AsyncSelectField
                    name="branch_id"
                    url="/api/branches"
                    disabled={isEdit}
                    initialLabel={entity?.branch?.name}
                    label={{ key: 'column.branch', fallback: 'Branch' }}
                    onItemSelect={() =>
                        // Pelanggan milik cabang: kosongkan saat cabang berubah.
                        form.setValue('customer_id', '', {
                            shouldValidate: false,
                        })
                    }
                />
            ) : null}
            <AsyncSelectField
                key={`customer-${effectiveBranchId}`}
                name="customer_id"
                url={customerUrl}
                disabled={isEdit}
                initialLabel={entity?.customer?.name}
                label={{
                    key: 'page.subscriptions.customer',
                    fallback: 'Customer',
                }}
            />
            <AsyncSelectField
                name="subscription_plan_id"
                url="/api/subscription-plans?is_active=1"
                initialLabel={entity?.plan?.name}
                label={{
                    key: 'page.subscriptions.plan_label',
                    fallback: 'Plan',
                }}
            />
            <div className="grid gap-4 sm:grid-cols-2">
                <InputField
                    name="quantity"
                    inputMode="decimal"
                    label={{
                        key: 'page.subscriptions.quantity',
                        fallback: 'Quantity',
                    }}
                />
                <DatePickerField
                    name="start_date"
                    label={{
                        key: 'page.subscriptions.start_date',
                        fallback: 'Start Date',
                    }}
                />
            </div>
            {isEdit ? (
                entity?.unit_price ? (
                    <p
                        className="text-sm text-muted-foreground"
                        data-testid="subscription-unit-price"
                    >
                        <LabelText
                            label={{
                                key: 'page.subscriptions.unit_price',
                                fallback: 'Unit Price',
                            }}
                        />
                        : {formatCurrencyByRegionalSettings(entity.unit_price)}
                    </p>
                ) : null
            ) : (
                <SelectField
                    name="status"
                    label={{
                        key: 'page.subscriptions.initial_status',
                        fallback: 'Initial Status',
                    }}
                    options={INITIAL_STATUS_OPTIONS}
                />
            )}
            <SwitchField
                name="auto_post_invoice"
                label={{
                    key: 'page.subscriptions.auto_post_invoice',
                    fallback: 'Post invoices automatically',
                }}
            />
            <SwitchField
                name="recognize_deferred_revenue"
                label={{
                    key: 'page.subscriptions.recognize_deferred_revenue',
                    fallback: 'Recognize deferred revenue',
                }}
            />
            <TextareaField
                name="notes"
                label={{ key: 'column.notes', fallback: 'Notes' }}
            />
        </EntityForm>
    );
}

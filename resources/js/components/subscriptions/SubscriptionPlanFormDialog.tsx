'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import { useEntityForm } from '@/hooks/useEntityForm';
import { useEntityFormDialog } from '@/hooks/useEntityFormDialog';
import axiosInstance from '@/lib/axios';
import type { SubscriptionPlan } from '@/types/subscription';
import {
    BILLING_INTERVAL_OPTIONS,
    SUBSCRIPTION_PLAN_API,
    SUBSCRIPTION_PLAN_QUERY_KEY,
} from './subscription-helpers';
import {
    subscriptionPlanFormSchema,
    type SubscriptionPlanFormData,
} from './subscription-schemas';
import { SubscriptionPlanPricePreview } from './SubscriptionPlanPricePreview';

interface SubscriptionPlanFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** null = tambah, nilai = ubah. */
    entity: SubscriptionPlan | null;
}

const idString = (value: number | null | undefined) =>
    value === null || value === undefined ? '' : String(value);

const getDefaults = (
    entity?: SubscriptionPlan | null,
): SubscriptionPlanFormData => ({
    product_id: idString(entity?.product_id),
    name: entity?.name ?? '',
    code: entity?.code ?? '',
    billing_interval: entity?.billing_interval ?? 'monthly',
    billing_interval_count: entity
        ? String(entity.billing_interval_count)
        : '1',
    price: entity?.price ?? '',
    setup_fee: entity?.setup_fee ?? '0',
    trial_days: entity ? String(entity.trial_days) : '0',
    currency_id: idString(entity?.currency_id),
    tax_group_id: idString(entity?.tax_group_id),
    revenue_account_id: idString(entity?.revenue_account_id),
    is_proratable: entity?.is_proratable ?? true,
    is_active: entity?.is_active ?? true,
});

const optionalId = (value?: string | null) => (value ? Number(value) : null);

export function SubscriptionPlanFormDialog({
    open,
    onOpenChange,
    entity,
}: Readonly<SubscriptionPlanFormDialogProps>) {
    const form = useEntityForm<SubscriptionPlanFormData, SubscriptionPlan>({
        schema: subscriptionPlanFormSchema,
        getDefaults,
        entity,
    });

    const { isEdit, save, shellProps } = useEntityFormDialog({
        open,
        onOpenChange,
        entity,
        form,
        getDefaults,
        queryKey: SUBSCRIPTION_PLAN_QUERY_KEY,
        saveFailedKey: 'page.subscriptions.plan.save_failed',
        addTitleKey: 'page.subscriptions.plan.form.add_title',
        editTitleKey: 'page.subscriptions.plan.form.edit_title',
    });

    const handleSave = (values: SubscriptionPlanFormData) => {
        const payload = {
            product_id: Number(values.product_id),
            name: values.name,
            code: values.code === '' ? null : values.code,
            billing_interval: values.billing_interval,
            billing_interval_count: Number(values.billing_interval_count),
            price: values.price,
            setup_fee: values.setup_fee,
            trial_days: Number(values.trial_days),
            currency_id: optionalId(values.currency_id),
            tax_group_id: optionalId(values.tax_group_id),
            revenue_account_id: optionalId(values.revenue_account_id),
            is_proratable: values.is_proratable,
            is_active: values.is_active,
        };

        return save(() =>
            isEdit && entity
                ? axiosInstance.put(
                      `${SUBSCRIPTION_PLAN_API}/${entity.ulid}`,
                      payload,
                  )
                : axiosInstance.post(SUBSCRIPTION_PLAN_API, payload),
        );
    };

    return (
        <EntityForm form={form} onSubmit={handleSave} {...shellProps}>
            <div className="grid gap-4 sm:grid-cols-2">
                <InputField
                    name="code"
                    label={{
                        key: 'page.subscriptions.plan.code',
                        fallback: 'Code',
                    }}
                />
                <InputField
                    name="name"
                    label={{
                        key: 'page.subscriptions.plan.name',
                        fallback: 'Name',
                    }}
                />
            </div>
            <AsyncSelectField
                name="product_id"
                url="/api/products"
                initialLabel={entity?.product?.name}
                label={{
                    key: 'page.subscriptions.plan.product',
                    fallback: 'Product',
                }}
            />
            <div className="grid gap-4 sm:grid-cols-2">
                <SelectField
                    name="billing_interval"
                    label={{
                        key: 'page.subscriptions.plan.billing_interval',
                        fallback: 'Billing Interval',
                    }}
                    options={BILLING_INTERVAL_OPTIONS}
                />
                <InputField
                    name="billing_interval_count"
                    inputMode="numeric"
                    label={{
                        key: 'page.subscriptions.plan.interval_count',
                        fallback: 'Interval Count',
                    }}
                />
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <InputField
                    name="price"
                    inputMode="decimal"
                    label={{
                        key: 'page.subscriptions.plan.price',
                        fallback: 'Price',
                    }}
                />
                <InputField
                    name="setup_fee"
                    inputMode="decimal"
                    label={{
                        key: 'page.subscriptions.plan.setup_fee',
                        fallback: 'Setup Fee',
                    }}
                />
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <AsyncSelectField
                    name="currency_id"
                    url="/api/currencies"
                    labelFn={(item: { code?: string; name: string }) =>
                        item.code ? `${item.code} - ${item.name}` : item.name
                    }
                    initialLabel={entity?.currency?.code}
                    label={{
                        key: 'page.subscriptions.plan.currency',
                        fallback: 'Currency',
                    }}
                />
                <InputField
                    name="trial_days"
                    inputMode="numeric"
                    label={{
                        key: 'page.subscriptions.plan.trial_days',
                        fallback: 'Trial Days',
                    }}
                />
            </div>
            <AsyncSelectField
                name="tax_group_id"
                url="/api/tax-groups?owned=1&is_active=1"
                initialLabel={entity?.tax_group?.name}
                label={{
                    key: 'page.subscriptions.plan.tax_group',
                    fallback: 'Tax Group',
                }}
            />
            <AsyncSelectField
                name="revenue_account_id"
                url="/api/accounts?type=revenue&has_children=0&is_active=1"
                labelFn={(item: { code?: string; name: string }) =>
                    item.code ? `${item.code} - ${item.name}` : item.name
                }
                initialLabel={
                    entity?.revenue_account
                        ? `${entity.revenue_account.code} - ${entity.revenue_account.name}`
                        : undefined
                }
                label={{
                    key: 'page.subscriptions.plan.revenue_account',
                    fallback: 'Revenue Account',
                }}
            />
            <SwitchField
                name="is_proratable"
                label={{
                    key: 'page.subscriptions.plan.is_proratable',
                    fallback: 'Prorate plan changes',
                }}
            />
            <SwitchField
                name="is_active"
                label={{
                    key: 'page.subscriptions.plan.is_active',
                    fallback: 'Active',
                }}
            />
            <SubscriptionPlanPricePreview planUlid={entity?.ulid ?? null} />
        </EntityForm>
    );
}

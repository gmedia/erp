'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import axiosInstance from '@/lib/axios';
import type {
    CustomerSubscription,
    SubscriptionPlanChangePreview,
} from '@/types/subscription';
import { toDateInputValue } from '@/utils/date-format';
import { handleApiError } from '@/utils/errorHandling';
import { useQueryClient } from '@tanstack/react-query';
import { useCallback, useEffect, useState } from 'react';
import { toast } from 'sonner';
import { ProrationPreviewDialog } from './ProrationPreviewDialog';
import {
    SUBSCRIPTION_API,
    SUBSCRIPTION_QUERY_KEY,
} from './subscription-helpers';
import {
    changePlanFormSchema,
    type ChangePlanFormData,
} from './subscription-schemas';

interface ChangePlanDialogProps {
    /** Langganan aktif yang akan diganti paketnya; null = tertutup. */
    subscription: CustomerSubscription | null;
    onClose: () => void;
}

const getDefaults = (): ChangePlanFormData => ({
    subscription_plan_id: '',
    quantity: '',
    effective_date: toDateInputValue(new Date()),
});

type PlanOption = { id?: number; name?: string };

const toPayload = (values: ChangePlanFormData) => ({
    subscription_plan_id: Number(values.subscription_plan_id),
    ...(values.quantity === '' ? {} : { quantity: values.quantity }),
    effective_date: values.effective_date,
});

/**
 * Ganti paket (upgrade/downgrade) dua langkah: isi form -> modal pratinjau prorata
 * (`preview-proration`) -> eksekusi `change-plan` hanya setelah dikonfirmasi.
 */
export function ChangePlanDialog({
    subscription,
    onClose,
}: Readonly<ChangePlanDialogProps>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [previewing, setPreviewing] = useState(false);
    const [executing, setExecuting] = useState(false);
    const [preview, setPreview] =
        useState<SubscriptionPlanChangePreview | null>(null);
    const [pending, setPending] = useState<ChangePlanFormData | null>(null);
    // Label paket terpilih dipertahankan agar combobox tetap terisi setelah "Back".
    const [selectedPlanLabel, setSelectedPlanLabel] = useState('');
    const currentPlanId = subscription?.subscription_plan_id;
    const open = subscription !== null;

    const form = useEntityForm<ChangePlanFormData, CustomerSubscription>({
        schema: changePlanFormSchema,
        getDefaults,
        entity: subscription,
    });

    // Reset penuh tiap dialog dibuka/berganti baris agar tidak membawa sisa input.
    useEffect(() => {
        if (open) {
            form.reset(getDefaults());
            setPreview(null);
            setPending(null);
            setSelectedPlanLabel('');
        }
    }, [open, subscription, form]);

    const excludeCurrentPlan = useCallback(
        (item: PlanOption) => item.id !== currentPlanId,
        [currentPlanId],
    );
    const rememberPlanLabel = useCallback(
        (item: PlanOption) => setSelectedPlanLabel(item.name ?? ''),
        [],
    );

    const runPreview = async (values: ChangePlanFormData) => {
        if (!subscription) return;
        setPreviewing(true);
        try {
            const response = await axiosInstance.post<{
                data: SubscriptionPlanChangePreview;
            }>(
                `${SUBSCRIPTION_API}/${subscription.ulid}/preview-proration`,
                toPayload(values),
            );
            setPending(values);
            setPreview(response.data.data);
        } catch (error: unknown) {
            handleApiError(error, t('page.subscriptions.proration.failed'));
        } finally {
            setPreviewing(false);
        }
    };

    const execute = useCallback(async () => {
        if (!subscription || !pending) return;
        setExecuting(true);
        try {
            await axiosInstance.post(
                `${SUBSCRIPTION_API}/${subscription.ulid}/change-plan`,
                toPayload(pending),
            );
            toast.success(t('page.subscriptions.change_plan.success'));
            await queryClient.invalidateQueries({
                queryKey: SUBSCRIPTION_QUERY_KEY,
            });
            setPreview(null);
            onClose();
        } catch (error: unknown) {
            handleApiError(error, t('page.subscriptions.change_plan.failed'));
        } finally {
            setExecuting(false);
        }
    }, [subscription, pending, queryClient, onClose, t]);

    return (
        <>
            <EntityForm
                form={form}
                open={open && preview === null}
                onOpenChange={(next) => {
                    if (!next) onClose();
                }}
                onSubmit={runPreview}
                title={t('page.subscriptions.change_plan.title')}
                submitLabel={t('page.subscriptions.change_plan.preview')}
                isLoading={previewing}
                className="sm:max-w-[520px]"
            >
                <AsyncSelectField
                    name="subscription_plan_id"
                    url="/api/subscription-plans?is_active=1"
                    filterItems={excludeCurrentPlan}
                    initialLabel={selectedPlanLabel || undefined}
                    onItemSelect={rememberPlanLabel}
                    label={{
                        key: 'page.subscriptions.change_plan.new_plan',
                        fallback: 'New plan',
                    }}
                />
                <div className="grid gap-4 sm:grid-cols-2">
                    <InputField
                        name="quantity"
                        inputMode="decimal"
                        label={{
                            key: 'page.subscriptions.change_plan.quantity',
                            fallback: 'New quantity (optional)',
                        }}
                    />
                    <DatePickerField
                        name="effective_date"
                        label={{
                            key: 'page.subscriptions.proration.effective_date',
                            fallback: 'Effective date',
                        }}
                    />
                </div>
            </EntityForm>
            <ProrationPreviewDialog
                preview={preview}
                executing={executing}
                onConfirm={() => void execute()}
                onBack={() => setPreview(null)}
            />
        </>
    );
}

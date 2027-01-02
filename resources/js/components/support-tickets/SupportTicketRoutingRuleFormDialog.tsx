'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import {
    FinanceField,
    FinanceFormDialog,
    FinanceFormError,
} from '@/components/finance/FinanceFormDialog';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/contexts/i18n-context';
import { mapFirstValidationErrors, parseApiError } from '@/utils/errorHandling';
import { useState } from 'react';
import {
    TICKET_CATEGORIES,
    TICKET_PRIORITIES,
    type SupportTicketAssignmentRule,
} from './types';

interface BranchOption {
    id: number;
    name: string;
}

interface UserOption {
    id: number;
    name: string;
}

interface FormState {
    name: string;
    branch_id: string;
    category: string;
    priority: string;
    assignee_id: string;
    escalation_target_id: string;
    sort_order: string;
    is_active: boolean;
}

export function SupportTicketRoutingRuleFormDialog({
    rule,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    rule?: SupportTicketAssignmentRule | null;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => Promise<unknown>;
}>) {
    const { t } = useTranslation();
    const isEdit = rule !== undefined && rule !== null;

    const [values, setValues] = useState<FormState>(() => ({
        name: rule?.name ?? '',
        branch_id: rule?.branch_id ? String(rule.branch_id) : '',
        category: rule?.category ?? 'all',
        priority: rule?.priority ?? 'all',
        assignee_id: rule?.assignee_id ? String(rule.assignee_id) : '',
        escalation_target_id: rule?.escalation_target_id
            ? String(rule.escalation_target_id)
            : '',
        sort_order: String(rule?.sort_order ?? 100),
        is_active: rule?.is_active ?? true,
    }));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [formError, setFormError] = useState<string | null>(null);

    const setField = <K extends keyof FormState>(
        key: K,
        value: FormState[K],
    ) => {
        setValues((prev) => ({ ...prev, [key]: value }));
        setErrors((prev) => {
            if (!prev[key]) return prev;
            const next = { ...prev };
            delete next[key];
            return next;
        });
    };

    const handleSubmit = async () => {
        setFormError(null);
        setErrors({});

        const payload: Record<string, unknown> = {
            name: values.name.trim(),
            branch_id: values.branch_id ? Number(values.branch_id) : null,
            category: values.category === 'all' ? null : values.category,
            priority: values.priority === 'all' ? null : values.priority,
            assignee_id: values.assignee_id ? Number(values.assignee_id) : null,
            escalation_target_id: values.escalation_target_id
                ? Number(values.escalation_target_id)
                : null,
            sort_order:
                values.sort_order.trim() === ''
                    ? 100
                    : Number(values.sort_order),
            is_active: values.is_active,
        };

        try {
            await onSubmit(payload);
            onClose();
        } catch (error) {
            const parsed = parseApiError(error);
            setErrors(mapFirstValidationErrors(error));
            setFormError(parsed.message || t('support_tickets.toast.failed'));
        }
    };

    const noneOption = {
        value: '',
        label: t('support_tickets.form.none_option'),
    };

    return (
        <FinanceFormDialog
            title={
                isEdit
                    ? t('support_tickets.routing.form.edit_title')
                    : t('support_tickets.routing.form.create_title')
            }
            description={
                isEdit
                    ? t('support_tickets.routing.form.edit_description')
                    : t('support_tickets.routing.form.create_description')
            }
            isSaving={isSaving}
            onClose={onClose}
            onSubmit={handleSubmit}
            size="lg"
        >
            <FinanceFormError message={formError} />

            <FinanceField
                label={t('support_tickets.routing.form.name')}
                htmlFor="routing-rule-name"
                error={errors.name}
            >
                <Input
                    id="routing-rule-name"
                    value={values.name}
                    onChange={(event) => setField('name', event.target.value)}
                    placeholder={t(
                        'support_tickets.routing.form.name_placeholder',
                    )}
                    maxLength={150}
                    aria-invalid={errors.name ? true : undefined}
                />
            </FinanceField>

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <FinanceField
                    label={t('support_tickets.form.branch')}
                    error={errors.branch_id}
                >
                    <AsyncSelect<BranchOption>
                        url="/api/branches"
                        label={t('support_tickets.form.branch')}
                        value={values.branch_id}
                        initialLabel={rule?.branch?.name ?? undefined}
                        onValueChange={(value) => setField('branch_id', value)}
                        labelFn={(item) => item.name}
                        placeholder={t(
                            'support_tickets.routing.form.branch_placeholder',
                        )}
                        leadingOption={{
                            value: '',
                            label: t('support_tickets.routing.all_branches'),
                        }}
                    />
                </FinanceField>

                <FinanceField
                    label={t('support_tickets.form.assignee')}
                    error={errors.assignee_id}
                >
                    <AsyncSelect<UserOption>
                        url="/api/users"
                        label={t('support_tickets.form.assignee')}
                        value={values.assignee_id}
                        initialLabel={rule?.assignee?.name ?? undefined}
                        onValueChange={(value) =>
                            setField('assignee_id', value)
                        }
                        labelFn={(item) => item.name}
                        placeholder={t(
                            'support_tickets.routing.form.assignee_placeholder',
                        )}
                    />
                </FinanceField>
            </div>

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <FinanceField
                    label={t('support_tickets.form.category')}
                    htmlFor="routing-rule-category"
                    error={errors.category}
                >
                    <Select
                        value={values.category}
                        onValueChange={(value) => setField('category', value)}
                    >
                        <SelectTrigger
                            id="routing-rule-category"
                            className="w-full"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">
                                {t('support_tickets.routing.any_category')}
                            </SelectItem>
                            {TICKET_CATEGORIES.map((category) => (
                                <SelectItem key={category} value={category}>
                                    {t(`support_tickets.category.${category}`)}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </FinanceField>

                <FinanceField
                    label={t('support_tickets.form.priority')}
                    htmlFor="routing-rule-priority"
                    error={errors.priority}
                >
                    <Select
                        value={values.priority}
                        onValueChange={(value) => setField('priority', value)}
                    >
                        <SelectTrigger
                            id="routing-rule-priority"
                            className="w-full"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">
                                {t('support_tickets.routing.any_priority')}
                            </SelectItem>
                            {TICKET_PRIORITIES.map((priority) => (
                                <SelectItem key={priority} value={priority}>
                                    {t(`support_tickets.priority.${priority}`)}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </FinanceField>
            </div>

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <FinanceField
                    label={t('support_tickets.routing.form.escalation_target')}
                    error={errors.escalation_target_id}
                >
                    <AsyncSelect<UserOption>
                        url="/api/users"
                        label={t(
                            'support_tickets.routing.form.escalation_target',
                        )}
                        value={values.escalation_target_id}
                        initialLabel={
                            rule?.escalation_target?.name ?? undefined
                        }
                        onValueChange={(value) =>
                            setField('escalation_target_id', value)
                        }
                        labelFn={(item) => item.name}
                        placeholder={t(
                            'support_tickets.routing.form.escalation_target_placeholder',
                        )}
                        leadingOption={noneOption}
                    />
                </FinanceField>

                <FinanceField
                    label={t('support_tickets.routing.form.sort_order')}
                    htmlFor="routing-rule-sort-order"
                    hint={t('support_tickets.routing.form.sort_order_hint')}
                    error={errors.sort_order}
                >
                    <Input
                        id="routing-rule-sort-order"
                        type="number"
                        min={0}
                        max={1000000}
                        value={values.sort_order}
                        onChange={(event) =>
                            setField('sort_order', event.target.value)
                        }
                        aria-invalid={errors.sort_order ? true : undefined}
                    />
                </FinanceField>
            </div>

            <div className="flex items-center justify-between rounded-md border border-border px-3 py-2">
                <label
                    htmlFor="routing-rule-is-active"
                    className="text-sm font-medium text-foreground"
                >
                    {t('support_tickets.routing.form.is_active')}
                </label>
                <Switch
                    id="routing-rule-is-active"
                    checked={values.is_active}
                    onCheckedChange={(checked) =>
                        setField('is_active', checked)
                    }
                />
            </div>
        </FinanceFormDialog>
    );
}

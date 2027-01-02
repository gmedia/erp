'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import {
    FinanceField,
    FinanceFormDialog,
    FinanceFormError,
    FinanceTextareaField,
} from '@/components/finance/FinanceFormDialog';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import { mapFirstValidationErrors, parseApiError } from '@/utils/errorHandling';
import { useState } from 'react';
import {
    TICKET_CATEGORIES,
    TICKET_PRIORITIES,
    type SupportTicket,
} from './types';

interface CustomerOption {
    id: number;
    name: string;
}

interface InvoiceOption {
    id: number;
    invoice_number: string | null;
}

interface SalesOrderOption {
    id: number;
    order_number: string;
}

interface UserOption {
    id: number;
    name: string;
}

interface FormState {
    subject: string;
    description: string;
    category: string;
    priority: string;
    customer_id: string;
    customer_invoice_id: string;
    sales_order_id: string;
    assigned_to_user_id: string;
}

export function SupportTicketFormDialog({
    ticket,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    ticket?: SupportTicket;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => Promise<unknown>;
}>) {
    const { t } = useTranslation();
    const isEdit = ticket !== undefined;

    const [values, setValues] = useState<FormState>(() => ({
        subject: ticket?.subject ?? '',
        description: ticket?.description ?? '',
        category: ticket?.category ?? 'general',
        priority: ticket?.priority ?? 'normal',
        customer_id: ticket?.customer_id ? String(ticket.customer_id) : '',
        customer_invoice_id: ticket?.customer_invoice_id
            ? String(ticket.customer_invoice_id)
            : '',
        sales_order_id: ticket?.sales_order_id
            ? String(ticket.sales_order_id)
            : '',
        assigned_to_user_id: ticket?.assigned_to_user_id
            ? String(ticket.assigned_to_user_id)
            : '',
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
            subject: values.subject.trim(),
            description: values.description.trim(),
            category: values.category,
            priority: values.priority,
            customer_id: values.customer_id ? Number(values.customer_id) : null,
            customer_invoice_id: values.customer_invoice_id
                ? Number(values.customer_invoice_id)
                : null,
            sales_order_id: values.sales_order_id
                ? Number(values.sales_order_id)
                : null,
            assigned_to_user_id: values.assigned_to_user_id
                ? Number(values.assigned_to_user_id)
                : null,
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
                    ? t('support_tickets.form.edit_title')
                    : t('support_tickets.form.create_title')
            }
            description={
                isEdit
                    ? t('support_tickets.form.edit_description')
                    : t('support_tickets.form.create_description')
            }
            isSaving={isSaving}
            onClose={onClose}
            onSubmit={handleSubmit}
        >
            <FinanceFormError message={formError} />

            <FinanceField
                label={t('support_tickets.form.subject')}
                htmlFor="ticket-subject"
                error={errors.subject}
            >
                <Input
                    id="ticket-subject"
                    value={values.subject}
                    onChange={(event) =>
                        setField('subject', event.target.value)
                    }
                    placeholder={t('support_tickets.form.subject_placeholder')}
                    maxLength={200}
                    aria-invalid={errors.subject ? true : undefined}
                />
            </FinanceField>

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <FinanceField
                    label={t('support_tickets.form.category')}
                    htmlFor="ticket-category"
                    error={errors.category}
                >
                    <Select
                        value={values.category}
                        onValueChange={(value) => setField('category', value)}
                    >
                        <SelectTrigger id="ticket-category" className="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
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
                    htmlFor="ticket-priority"
                    error={errors.priority}
                >
                    <Select
                        value={values.priority}
                        onValueChange={(value) => setField('priority', value)}
                    >
                        <SelectTrigger id="ticket-priority" className="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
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
                    label={t('support_tickets.form.customer')}
                    error={errors.customer_id}
                >
                    <AsyncSelect<CustomerOption>
                        url="/api/customers"
                        label={t('support_tickets.form.customer')}
                        value={values.customer_id}
                        initialLabel={ticket?.customer?.name ?? undefined}
                        onValueChange={(value) =>
                            setField('customer_id', value)
                        }
                        labelFn={(item) => item.name}
                        placeholder={t(
                            'support_tickets.form.customer_placeholder',
                        )}
                        leadingOption={noneOption}
                    />
                </FinanceField>

                <FinanceField
                    label={t('support_tickets.form.assignee')}
                    error={errors.assigned_to_user_id}
                >
                    <AsyncSelect<UserOption>
                        url="/api/users"
                        label={t('support_tickets.form.assignee')}
                        value={values.assigned_to_user_id}
                        initialLabel={ticket?.assignee?.name ?? undefined}
                        onValueChange={(value) =>
                            setField('assigned_to_user_id', value)
                        }
                        labelFn={(item) => item.name}
                        placeholder={t(
                            'support_tickets.form.assignee_placeholder',
                        )}
                        leadingOption={noneOption}
                    />
                </FinanceField>
            </div>

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <FinanceField
                    label={t('support_tickets.form.invoice')}
                    error={errors.customer_invoice_id}
                >
                    <AsyncSelect<InvoiceOption>
                        url="/api/customer-invoices"
                        label={t('support_tickets.form.invoice')}
                        value={values.customer_invoice_id}
                        initialLabel={
                            ticket?.customer_invoice?.invoice_number ??
                            undefined
                        }
                        onValueChange={(value) =>
                            setField('customer_invoice_id', value)
                        }
                        labelFn={(item) => item.invoice_number ?? `#${item.id}`}
                        placeholder={t(
                            'support_tickets.form.invoice_placeholder',
                        )}
                        leadingOption={noneOption}
                    />
                </FinanceField>

                <FinanceField
                    label={t('support_tickets.form.sales_order')}
                    error={errors.sales_order_id}
                >
                    <AsyncSelect<SalesOrderOption>
                        url="/api/sales-orders"
                        label={t('support_tickets.form.sales_order')}
                        value={values.sales_order_id}
                        initialLabel={
                            ticket?.sales_order?.order_number ?? undefined
                        }
                        onValueChange={(value) =>
                            setField('sales_order_id', value)
                        }
                        labelFn={(item) => item.order_number}
                        placeholder={t(
                            'support_tickets.form.sales_order_placeholder',
                        )}
                        leadingOption={noneOption}
                    />
                </FinanceField>
            </div>

            <FinanceTextareaField
                label={t('support_tickets.form.description')}
                id="ticket-description"
                value={values.description}
                onChange={(value) => setField('description', value)}
                placeholder={t('support_tickets.form.description_placeholder')}
                error={errors.description}
            />
        </FinanceFormDialog>
    );
}

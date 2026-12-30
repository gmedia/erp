import { createAmountFormatter } from '@/components/common/report-format-helpers';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { statusBadgeVariant } from '@/lib/status-badge';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { useQuery } from '@tanstack/react-query';

interface InvoiceReminder {
    id: number;
    stage: number;
    days_overdue: number;
    amount_due: string;
    recipient_email: string;
    status: 'sending' | 'sent' | 'failed';
    sent_at: string | null;
    updated_at: string;
}

/** Automatic payment reminders already sent for one invoice (#2248). Hidden until there is at least one. */
export function InvoiceReminderHistory({
    ulid,
    currency,
}: Readonly<{ ulid: string; currency: string }>) {
    const { t } = useTranslation();
    const { data, isError } = useQuery<InvoiceReminder[]>({
        queryKey: ['customer-invoices', ulid, 'reminders'],
        queryFn: async () => {
            const response = await axios.get<{ data: InvoiceReminder[] }>(
                `/api/customer-invoices/${ulid}/reminders`,
            );

            return response.data.data;
        },
    });

    if (!isError && !data?.length) return null;

    const formatAmount = createAmountFormatter(currency);

    return (
        <section className="space-y-2" data-testid="invoice-reminders">
            <p className="text-sm font-medium text-muted-foreground">
                {t('payment_reminder.ui.history_title')}
            </p>
            {isError ? (
                <p className="text-sm text-destructive-foreground">
                    {t('payment_reminder.ui.history_failed')}
                </p>
            ) : (
                <ul className="divide-y rounded-md border">
                    {data?.map((reminder) => (
                        <li
                            key={reminder.id}
                            className="flex flex-wrap items-center justify-between gap-2 p-3 text-sm"
                        >
                            <div className="min-w-0 space-y-0.5">
                                <p className="font-medium">
                                    {t('payment_reminder.ui.history_stage', {
                                        stage: String(reminder.stage),
                                        days: String(reminder.days_overdue),
                                    })}
                                </p>
                                <p className="break-all text-muted-foreground">
                                    {formatDateByRegionalSettings(
                                        reminder.sent_at ?? reminder.updated_at,
                                        { locale: FORMAT_LOCALE },
                                    )}
                                    {' · '}
                                    {reminder.recipient_email}
                                </p>
                            </div>
                            <div className="flex items-center gap-3">
                                <span className="tabular-nums">
                                    {formatAmount(reminder.amount_due)}
                                </span>
                                <Badge
                                    variant={statusBadgeVariant(
                                        reminder.status,
                                    )}
                                >
                                    {t(
                                        `payment_reminder.ui.status_${reminder.status}`,
                                    )}
                                </Badge>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

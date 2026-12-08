'use client';

import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { LogDrawer } from '@/components/webhooks-api/LogDrawer';
import { LogField } from '@/components/webhooks-api/LogField';
import { WebhookApiStatusBadge } from '@/components/webhooks-api/WebhookApiStatusBadge';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import type { WebhookDelivery, WebhookEndpoint } from '@/types/webhook';
import { formatDateTimeByRegionalSettings } from '@/utils/date-format';
import { handleApiError } from '@/utils/errorHandling';
import { useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { toast } from 'sonner';

const ALL = 'all';
const STATUSES = ['pending', 'delivered', 'failed', 'dead_letter'] as const;
const QUERY_KEY = ['webhook-deliveries'];

interface WebhookDeliveriesDrawerProps {
    endpoint: WebhookEndpoint | null;
    canReplay: boolean;
    onClose: () => void;
}

export function WebhookDeliveriesDrawer({
    endpoint,
    canReplay,
    onClose,
}: Readonly<WebhookDeliveriesDrawerProps>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [status, setStatus] = useState<string>(ALL);
    const [replaying, setReplaying] = useState<string | null>(null);

    const replay = async (delivery: WebhookDelivery) => {
        if (!endpoint) return;
        setReplaying(delivery.ulid);
        try {
            await axios.post(
                `/api/webhooks/${endpoint.ulid}/deliveries/${delivery.ulid}/replay`,
            );
            toast.success(t('page.webhooks.replay_done'));
            void queryClient.invalidateQueries({ queryKey: QUERY_KEY });
        } catch (error) {
            handleApiError(error, t('page.webhooks.replay_failed'));
        } finally {
            setReplaying(null);
        }
    };

    return (
        <LogDrawer<WebhookDelivery>
            open={endpoint !== null}
            onOpenChange={(next) => {
                if (!next) {
                    setStatus(ALL);
                    onClose();
                }
            }}
            title={t('page.webhooks.deliveries_title')}
            description={
                endpoint
                    ? t('page.webhooks.deliveries_description', {
                          name: endpoint.name,
                      })
                    : ''
            }
            emptyLabel={t('page.webhooks.deliveries_empty')}
            endpoint={
                endpoint ? `/api/webhooks/${endpoint.ulid}/deliveries` : null
            }
            queryKey={QUERY_KEY}
            testId="webhook-deliveries-drawer"
            params={status === ALL ? undefined : { status }}
            toolbar={
                <Select value={status} onValueChange={setStatus}>
                    <SelectTrigger
                        aria-label={t('page.webhooks.filter_status')}
                        className="w-full max-md:h-11"
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value={ALL}>
                            {t('page.webhooks.all_statuses')}
                        </SelectItem>
                        {STATUSES.map((value) => (
                            <SelectItem key={value} value={value}>
                                {t(`page.webhooks_api.status_${value}`)}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            }
            renderItem={(delivery) => (
                <>
                    <div className="flex items-center justify-between gap-2">
                        <span className="min-w-0 truncate font-mono text-xs">
                            {delivery.event}
                        </span>
                        <WebhookApiStatusBadge status={delivery.status} />
                    </div>
                    <LogField label={t('page.webhooks.delivery_time')}>
                        {formatDateTimeByRegionalSettings(delivery.created_at, {
                            withSeconds: true,
                        })}
                    </LogField>
                    <LogField label={t('page.webhooks.delivery_http')}>
                        {delivery.http_status ?? '-'}
                    </LogField>
                    <LogField label={t('page.webhooks.delivery_attempts')}>
                        {delivery.attempts}
                    </LogField>
                    {delivery.error_message ? (
                        <LogField label={t('page.webhooks.delivery_error')}>
                            <span title={delivery.error_message}>
                                {delivery.error_message}
                            </span>
                        </LogField>
                    ) : null}
                    {canReplay &&
                    (delivery.status === 'failed' ||
                        delivery.status === 'dead_letter') ? (
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            className="mt-2 w-full max-md:h-11"
                            disabled={
                                replaying === delivery.ulid ||
                                endpoint?.is_active === false
                            }
                            title={
                                endpoint?.is_active === false
                                    ? t('page.webhooks.replay_inactive')
                                    : undefined
                            }
                            onClick={() => void replay(delivery)}
                            data-testid="webhook-delivery-replay"
                        >
                            {t('page.webhooks.replay')}
                        </Button>
                    ) : null}
                </>
            )}
        />
    );
}

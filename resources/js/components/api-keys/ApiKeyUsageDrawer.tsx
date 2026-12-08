'use client';

import { Badge } from '@/components/ui/badge';
import { LogDrawer } from '@/components/webhooks-api/LogDrawer';
import { LogField } from '@/components/webhooks-api/LogField';
import { useTranslation } from '@/contexts/i18n-context';
import type { ApiKey, ApiKeyUsageLog } from '@/types/api-key';
import { formatDateTimeByRegionalSettings } from '@/utils/date-format';

interface ApiKeyUsageDrawerProps {
    apiKey: ApiKey | null;
    onClose: () => void;
}

export function ApiKeyUsageDrawer({
    apiKey,
    onClose,
}: Readonly<ApiKeyUsageDrawerProps>) {
    const { t } = useTranslation();

    return (
        <LogDrawer<ApiKeyUsageLog>
            open={apiKey !== null}
            onOpenChange={(next) => {
                if (!next) onClose();
            }}
            title={t('page.api_keys.usage_title')}
            description={
                apiKey
                    ? t('page.api_keys.usage_description', {
                          name: apiKey.name,
                      })
                    : ''
            }
            emptyLabel={t('page.api_keys.usage_empty')}
            endpoint={apiKey ? `/api/api-keys/${apiKey.ulid}/usage-logs` : null}
            queryKey={['api-key-usage-logs']}
            testId="api-key-usage-drawer"
            renderItem={(log) => (
                <>
                    <div className="flex items-center justify-between gap-2">
                        <span className="min-w-0 truncate font-mono text-xs">
                            <strong>{log.method}</strong> {log.path}
                        </span>
                        <Badge
                            variant={
                                log.status_code < 400
                                    ? 'success'
                                    : 'destructive-soft'
                            }
                        >
                            {log.status_code}
                        </Badge>
                    </div>
                    <LogField label={t('page.api_keys.usage_time')}>
                        {formatDateTimeByRegionalSettings(log.created_at, {
                            withSeconds: true,
                        })}
                    </LogField>
                    <LogField label={t('page.api_keys.usage_ip')}>
                        {log.ip_address ?? '-'}
                    </LogField>
                    <LogField label={t('page.api_keys.usage_duration')}>
                        {log.duration_ms === null
                            ? '-'
                            : `${log.duration_ms} ms`}
                    </LogField>
                </>
            )}
        />
    );
}

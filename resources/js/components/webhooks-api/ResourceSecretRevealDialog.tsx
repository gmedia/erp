'use client';

import {
    SecretRevealDialog,
    type SecretRevealDialogProps,
} from '@/components/webhooks-api/SecretRevealDialog';
import type { SecretReveal } from '@/components/webhooks-api/useSecretMutations';
import { useTranslation } from '@/contexts/i18n-context';

interface ResourceSecretRevealDialogProps extends Pick<
    SecretRevealDialogProps,
    'notice' | 'testIdPrefix' | 'onClose'
> {
    reveal: SecretReveal | null;
    /** Prefiks kunci i18n, mis. `page.api_keys` / `page.webhooks`. */
    i18nPrefix: string;
}

/** SecretRevealDialog dengan teks i18n per resource (judul created/rotated + salin/tutup bersama). */
export function ResourceSecretRevealDialog({
    reveal,
    i18nPrefix,
    ...rest
}: Readonly<ResourceSecretRevealDialogProps>) {
    const { t } = useTranslation();

    return (
        <SecretRevealDialog
            {...rest}
            secret={reveal?.secret ?? null}
            title={t(
                reveal?.mode === 'rotated'
                    ? `${i18nPrefix}.reveal_title_rotated`
                    : `${i18nPrefix}.reveal_title_created`,
            )}
            description={t(`${i18nPrefix}.reveal_description`)}
            warning={t(`${i18nPrefix}.reveal_warning`)}
            copyLabel={t('page.webhooks_api.copy')}
            copiedMessage={t('page.webhooks_api.copied')}
            copyFailedMessage={t('page.webhooks_api.copy_failed')}
            closeLabel={t('page.webhooks_api.reveal_close')}
        />
    );
}

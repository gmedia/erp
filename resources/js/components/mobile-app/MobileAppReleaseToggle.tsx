'use client';

import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import type { MobileAppRelease } from '@/types/mobile-app';
import { Power, PowerOff } from 'lucide-react';

type MobileAppReleaseToggleProps = {
    release: MobileAppRelease;
    disabled: boolean;
    onToggle: (release: MobileAppRelease) => void;
};

/**
 * Tombol aktif/nonaktif rilis, dipakai bersama oleh tabel desktop dan kartu
 * ponsel agar perilaku serta test id tetap identik di kedua tampilan.
 */
export function MobileAppReleaseToggle({
    release,
    disabled,
    onToggle,
}: Readonly<MobileAppReleaseToggleProps>) {
    const { t } = useTranslation();

    return (
        <Button
            type="button"
            size="sm"
            variant={release.is_active ? 'secondary' : 'default'}
            disabled={disabled}
            onClick={() => onToggle(release)}
            data-testid="mobile-app-release-toggle"
        >
            {release.is_active ? (
                <PowerOff aria-hidden="true" />
            ) : (
                <Power aria-hidden="true" />
            )}
            {release.is_active
                ? t('mobileApp.deactivate')
                : t('mobileApp.activate')}
        </Button>
    );
}

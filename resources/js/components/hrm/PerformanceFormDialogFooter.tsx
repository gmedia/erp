'use client';

import { Button } from '@/components/ui/button';
import { DialogFooter } from '@/components/ui/dialog';
import { useTranslation } from '@/contexts/i18n-context';

export function PerformanceFormDialogFooter({
    isSaving,
    onCancel,
}: Readonly<{ isSaving: boolean; onCancel: () => void }>) {
    const { t } = useTranslation();

    return (
        <DialogFooter>
            <Button type="button" variant="outline" onClick={onCancel}>
                {t('common.cancel')}
            </Button>
            <Button type="submit" disabled={isSaving}>
                {t('common.save')}
            </Button>
        </DialogFooter>
    );
}

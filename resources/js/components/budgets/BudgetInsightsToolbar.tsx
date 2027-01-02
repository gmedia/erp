'use client';

import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { History } from 'lucide-react';
import { useState } from 'react';
import { BudgetInsightsDialog } from './BudgetInsightsDialog';

export function BudgetInsightsToolbar() {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);

    return (
        <>
            <Button
                type="button"
                variant="secondary"
                onClick={() => setOpen(true)}
            >
                <History className="size-3.5" />
                {t('budgets.revision.open_button')}
            </Button>
            <BudgetInsightsDialog open={open} onClose={() => setOpen(false)} />
        </>
    );
}

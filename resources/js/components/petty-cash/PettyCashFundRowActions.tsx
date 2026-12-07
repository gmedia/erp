'use client';

import { GenericActions } from '@/components/common/ActionsDropdown';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { type PettyCashFund } from '@/types/treasury';

interface PettyCashFundRowActionsProps {
    item: PettyCashFund;
    onEdit: ((item: PettyCashFund) => void) | undefined;
    onDelete: ((item: PettyCashFund) => void) | undefined;
    onSummary: (item: PettyCashFund) => void;
}

export function PettyCashFundRowActions({
    item,
    onEdit,
    onDelete,
    onSummary,
}: Readonly<PettyCashFundRowActionsProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();

    return (
        <GenericActions
            item={item}
            onEdit={onEdit && can('petty_cash.edit') ? onEdit : undefined}
            onDelete={
                onDelete && can('petty_cash.delete') ? onDelete : undefined
            }
            extraItems={[
                <DropdownMenuItem
                    key="summary"
                    onSelect={() => onSummary(item)}
                >
                    {t('page.petty_cash.replenishment_summary')}
                </DropdownMenuItem>,
            ]}
        />
    );
}

import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';

import type { ProfitLossByDepartmentColumn } from './types';

const DEPARTMENT_COLUMN_PICKER_THRESHOLD = 5;

type DepartmentColumnPickerProps = {
    departments: ProfitLossByDepartmentColumn[];
    hiddenKeys: string[];
    onHiddenKeysChange: (keys: string[]) => void;
    className?: string;
};

export function DepartmentColumnPicker({
    departments,
    hiddenKeys,
    onHiddenKeysChange,
    className,
}: Readonly<DepartmentColumnPickerProps>) {
    const { t } = useTranslation();

    if (departments.length <= DEPARTMENT_COLUMN_PICKER_THRESHOLD) {
        return null;
    }

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    type="button"
                    variant="secondary"
                    size="sm"
                    className={className}
                >
                    {t(
                        'reports.financial.profit_loss_by_department.pick_columns',
                    )}
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent
                align="end"
                className="max-h-80 overflow-y-auto"
            >
                <DropdownMenuLabel>{t('column.department')}</DropdownMenuLabel>
                <DropdownMenuSeparator />
                {departments.map((department) => (
                    <DropdownMenuCheckboxItem
                        key={department.key}
                        checked={!hiddenKeys.includes(department.key)}
                        onCheckedChange={(checked) =>
                            onHiddenKeysChange(
                                checked
                                    ? hiddenKeys.filter(
                                          (key) => key !== department.key,
                                      )
                                    : [...hiddenKeys, department.key],
                            )
                        }
                        onSelect={(event) => event.preventDefault()}
                    >
                        {department.name ?? t('column.without_department')}
                    </DropdownMenuCheckboxItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

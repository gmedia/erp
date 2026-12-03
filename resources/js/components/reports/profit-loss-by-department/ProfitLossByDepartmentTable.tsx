import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Table,
    TableBody,
    TableCell,
    TableFooter,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { cn, formatCurrency } from '@/lib/utils';
import { useMemo, useState } from 'react';

import type {
    ProfitLossByDepartmentAccount,
    ProfitLossByDepartmentColumn,
    ProfitLossByDepartmentTotals,
} from './types';

export const DEPARTMENT_COLUMN_PICKER_THRESHOLD = 8;

const NUMERIC_CELL_CLASS =
    'w-[112px] text-right tabular-nums whitespace-nowrap';
const CODE_COLUMN_CLASS =
    'w-[72px] min-w-[72px] max-md:sticky max-md:left-0 max-md:bg-background';
const NAME_COLUMN_CLASS =
    'w-[180px] max-md:sticky max-md:left-[72px] max-md:bg-background';
const CODE_CELL_CLASS = `${CODE_COLUMN_CLASS} max-md:z-20 font-mono text-xs text-muted-foreground`;
const NAME_CELL_CLASS = `${NAME_COLUMN_CLASS} max-md:z-20`;
const CODE_HEAD_CLASS = `${CODE_COLUMN_CLASS} max-md:z-40`;
const NAME_HEAD_CLASS = `${NAME_COLUMN_CLASS} max-md:z-40`;
const TOTAL_LABEL_CLASS = `${NAME_COLUMN_CLASS} max-md:z-20 text-right font-semibold`;

type ProfitLossByDepartmentTableProps = {
    departments: ProfitLossByDepartmentColumn[];
    revenues: ProfitLossByDepartmentAccount[];
    expenses: ProfitLossByDepartmentAccount[];
    totals: ProfitLossByDepartmentTotals;
};

function AmountCell({ value }: Readonly<{ value: number }>) {
    return (
        <TableCell className={NUMERIC_CELL_CLASS}>
            {value === 0 ? '-' : formatCurrency(value)}
        </TableCell>
    );
}

type NamedColumn = { key: string; label: string };

function AccountSection({
    title,
    accounts,
    columns,
    total,
    totalLabel,
    netIncome,
}: Readonly<{
    title: string;
    accounts: ProfitLossByDepartmentAccount[];
    columns: NamedColumn[];
    total: ProfitLossByDepartmentTotals['revenue'];
    totalLabel: string;
    netIncome?: ProfitLossByDepartmentTotals['net_income'];
}>) {
    const { t } = useTranslation();
    const columnsCount = columns.length + 3;

    return (
        <section className="flex min-w-0 flex-col gap-2">
            <h2 className="text-sm font-semibold">{title}</h2>
            <div className="overflow-hidden rounded-md border">
                <Table className="w-full min-w-full table-fixed max-md:w-max">
                    <colgroup>
                        <col className="w-[72px]" />
                        <col className="w-[180px] md:w-auto" />
                        {columns.map((column) => (
                            <col
                                key={column.key}
                                className="w-[112px] md:w-auto"
                            />
                        ))}
                        <col className="w-[112px] md:w-auto" />
                    </colgroup>
                    <TableHeader className="[&_th]:text-muted-foreground">
                        <TableRow>
                            <TableHead className={cn(CODE_HEAD_CLASS)}>
                                {t('column.code')}
                            </TableHead>
                            <TableHead className={cn(NAME_HEAD_CLASS)}>
                                {t('column.account_name')}
                            </TableHead>
                            {columns.map((column) => (
                                <TableHead
                                    key={column.key}
                                    className={NUMERIC_CELL_CLASS}
                                >
                                    {column.label}
                                </TableHead>
                            ))}
                            <TableHead className={NUMERIC_CELL_CLASS}>
                                {t('column.total')}
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {accounts.length === 0 ? (
                            <TableRow>
                                <TableCell
                                    colSpan={columnsCount}
                                    className="h-16 text-center text-muted-foreground"
                                >
                                    {t(
                                        'reports.financial.profit_loss_by_department.empty',
                                    )}
                                </TableCell>
                            </TableRow>
                        ) : (
                            accounts.map((account) => (
                                <TableRow
                                    key={account.id}
                                    className="odd:bg-muted/10"
                                >
                                    <TableCell className={CODE_CELL_CLASS}>
                                        {account.code}
                                    </TableCell>
                                    <TableCell className={NAME_CELL_CLASS}>
                                        <div
                                            style={{
                                                paddingLeft: `${Math.max(0, account.level - 1) * 1.25}rem`,
                                            }}
                                        >
                                            {account.name}
                                        </div>
                                    </TableCell>
                                    {columns.map((column) => (
                                        <AmountCell
                                            key={column.key}
                                            value={
                                                account.by_department[
                                                    column.key
                                                ] ?? 0
                                            }
                                        />
                                    ))}
                                    <AmountCell value={account.total} />
                                </TableRow>
                            ))
                        )}
                    </TableBody>
                    {accounts.length > 0 && (
                        <TableFooter>
                            <TableRow>
                                <TableCell className={CODE_CELL_CLASS} />
                                <TableCell className={TOTAL_LABEL_CLASS}>
                                    {totalLabel}
                                </TableCell>
                                {columns.map((column) => (
                                    <TableCell
                                        key={column.key}
                                        className={cn(
                                            NUMERIC_CELL_CLASS,
                                            'font-semibold',
                                        )}
                                    >
                                        {formatCurrency(
                                            total.by_department[column.key] ??
                                                0,
                                        )}
                                    </TableCell>
                                ))}
                                <TableCell
                                    className={cn(
                                        NUMERIC_CELL_CLASS,
                                        'font-semibold',
                                    )}
                                >
                                    {formatCurrency(total.total)}
                                </TableCell>
                            </TableRow>
                            {netIncome && (
                                <TableRow className="bg-muted/20 font-semibold">
                                    <TableCell className={CODE_CELL_CLASS} />
                                    <TableCell className={TOTAL_LABEL_CLASS}>
                                        {t(
                                            'reports.financial.profit_loss_by_department.net_income',
                                        )}
                                    </TableCell>
                                    {columns.map((column) => (
                                        <AmountCell
                                            key={column.key}
                                            value={
                                                netIncome.by_department[
                                                    column.key
                                                ] ?? 0
                                            }
                                        />
                                    ))}
                                    <AmountCell value={netIncome.total} />
                                </TableRow>
                            )}
                        </TableFooter>
                    )}
                </Table>
            </div>
        </section>
    );
}

export function ProfitLossByDepartmentTable({
    departments,
    revenues,
    expenses,
    totals,
}: Readonly<ProfitLossByDepartmentTableProps>) {
    const { t } = useTranslation();
    const [hiddenKeys, setHiddenKeys] = useState<string[]>([]);

    const visibleDepartments = useMemo(
        () =>
            departments.filter(
                (department) => !hiddenKeys.includes(department.key),
            ),
        [departments, hiddenKeys],
    );
    const columns: NamedColumn[] = visibleDepartments.map((department) => ({
        key: department.key,
        label: department.name ?? t('column.without_department'),
    }));
    const needsPicker = departments.length > DEPARTMENT_COLUMN_PICKER_THRESHOLD;
    const netIncome = totals.net_income;

    const toggleColumn = (key: string, checked: boolean) => {
        setHiddenKeys((current) =>
            checked
                ? current.filter((item) => item !== key)
                : [...current, key],
        );
    };

    return (
        <div className="flex min-w-0 flex-col gap-4">
            {needsPicker && (
                <div className="flex justify-end">
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button variant="outline" size="sm">
                                {t(
                                    'reports.financial.profit_loss_by_department.pick_columns',
                                )}
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent
                            align="end"
                            className="max-h-80 overflow-y-auto"
                        >
                            <DropdownMenuLabel>
                                {t('column.department')}
                            </DropdownMenuLabel>
                            <DropdownMenuSeparator />
                            {departments.map((department) => (
                                <DropdownMenuCheckboxItem
                                    key={department.key}
                                    checked={
                                        !hiddenKeys.includes(department.key)
                                    }
                                    onCheckedChange={(checked) =>
                                        toggleColumn(department.key, checked)
                                    }
                                    onSelect={(event) => event.preventDefault()}
                                >
                                    {department.name ??
                                        t('column.without_department')}
                                </DropdownMenuCheckboxItem>
                            ))}
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>
            )}

            <AccountSection
                title={t('reports.financial.section.revenue')}
                accounts={revenues}
                columns={columns}
                total={totals.revenue}
                totalLabel={t(
                    'reports.financial.profit_loss_by_department.subtotal_revenue',
                )}
            />

            <AccountSection
                title={t('reports.financial.section.expense')}
                accounts={expenses}
                columns={columns}
                total={totals.expense}
                totalLabel={t(
                    'reports.financial.profit_loss_by_department.subtotal_expense',
                )}
                netIncome={netIncome}
            />
        </div>
    );
}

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
import { useMemo, useState, type ReactNode } from 'react';

import type {
    ProfitLossByDepartmentAccount,
    ProfitLossByDepartmentColumn,
    ProfitLossByDepartmentTotals,
} from './types';

export const DEPARTMENT_COLUMN_PICKER_THRESHOLD = 5;
const CODE_WIDTH_CLASS = 'w-[48px] min-w-[48px] md:w-[64px] md:min-w-[64px]';
const NAME_WIDTH_CLASS = 'w-[96px] min-w-[96px] md:w-[152px] md:min-w-[152px]';
const AMOUNT_WIDTH_CLASS =
    'w-[144px] min-w-[144px] md:w-[128px] md:min-w-[128px]';
const SCROLLER_CLASS = 'md:[scrollbar-width:auto]';
const TABLE_MIN_WIDTH_CLASS = 'min-w-0 md:min-w-[1000px]';

const NUMERIC_CELL_CLASS =
    'px-3 md:pl-4 text-right tabular-nums whitespace-nowrap';
const NUMERIC_HEAD_CLASS =
    'px-3 md:pl-4 text-right tabular-nums whitespace-normal break-words';
const MOBILE_IDENTITY_CLASS =
    'max-md:sticky max-md:left-0 max-md:z-20 max-md:w-[144px] max-md:bg-background max-md:whitespace-normal max-md:break-words';
const MOBILE_IDENTITY_HEAD_CLASS =
    'max-md:sticky max-md:left-0 max-md:z-30 max-md:w-[144px] max-md:bg-background';
const TOTAL_STICKY_CELL_CLASS = 'md:sticky md:right-0 md:z-20 md:bg-background';
const TOTAL_STICKY_HEAD_CLASS = 'md:sticky md:right-0 md:z-30 md:bg-background';
const CODE_CELL_CLASS = `${CODE_WIDTH_CLASS} font-mono text-xs text-muted-foreground`;
const NAME_CELL_CLASS = `${NAME_WIDTH_CLASS} whitespace-normal break-words`;
const TOTAL_LABEL_CLASS = `${NAME_WIDTH_CLASS} text-right font-semibold`;

type ProfitLossByDepartmentTableProps = {
    departments: ProfitLossByDepartmentColumn[];
    revenues: ProfitLossByDepartmentAccount[];
    expenses: ProfitLossByDepartmentAccount[];
    totals: ProfitLossByDepartmentTotals;
};

function AmountCell({
    value,
    className,
}: Readonly<{ value: number; className?: string }>) {
    return (
        <TableCell
            className={cn(AMOUNT_WIDTH_CLASS, NUMERIC_CELL_CLASS, className)}
        >
            {value === 0 ? '-' : formatCurrency(value)}
        </TableCell>
    );
}

type NamedColumn = { key: string; label: string };

function AccountColgroup({ columns }: Readonly<{ columns: NamedColumn[] }>) {
    return (
        <colgroup>
            <col className={CODE_WIDTH_CLASS} />
            <col className={NAME_WIDTH_CLASS} />
            {columns.map((column) => (
                <col key={column.key} className={AMOUNT_WIDTH_CLASS} />
            ))}
            <col className={AMOUNT_WIDTH_CLASS} />
        </colgroup>
    );
}

function MobileIdentityCell({
    children,
    className,
}: Readonly<{ children: ReactNode; className?: string }>) {
    return (
        <TableCell
            colSpan={2}
            className={cn(MOBILE_IDENTITY_CLASS, 'md:hidden', className)}
            data-sticky-column="identity"
        >
            {children}
        </TableCell>
    );
}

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
            <h2 className="text-base font-semibold">{title}</h2>
            <Table
                edgeFade={false}
                scrollClassName={SCROLLER_CLASS}
                className={cn('table-fixed', TABLE_MIN_WIDTH_CLASS)}
            >
                <AccountColgroup columns={columns} />
                <TableHeader className="[&_th]:text-muted-foreground">
                    <TableRow>
                        <TableHead
                            className={cn(
                                CODE_WIDTH_CLASS,
                                'hidden md:table-cell',
                            )}
                        >
                            {t('column.code')}
                        </TableHead>
                        <TableHead
                            className={cn(
                                NAME_WIDTH_CLASS,
                                'hidden md:table-cell',
                            )}
                        >
                            {t('column.account_name')}
                        </TableHead>
                        <TableHead
                            colSpan={2}
                            className={cn(
                                MOBILE_IDENTITY_HEAD_CLASS,
                                'md:hidden',
                            )}
                            data-sticky-column="identity"
                        >
                            <span
                                role="columnheader"
                                className="block text-xs font-medium text-muted-foreground"
                            >
                                {t('column.code')}
                            </span>
                            <span
                                role="columnheader"
                                className="block font-medium text-foreground"
                            >
                                {t('column.account_name')}
                            </span>
                        </TableHead>
                        {columns.map((column) => (
                            <TableHead
                                key={column.key}
                                className={cn(
                                    AMOUNT_WIDTH_CLASS,
                                    NUMERIC_HEAD_CLASS,
                                )}
                            >
                                {column.label}
                            </TableHead>
                        ))}
                        <TableHead
                            className={cn(
                                AMOUNT_WIDTH_CLASS,
                                NUMERIC_HEAD_CLASS,
                                TOTAL_STICKY_HEAD_CLASS,
                            )}
                        >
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
                            <TableRow key={account.id}>
                                <TableCell
                                    className={cn(
                                        CODE_CELL_CLASS,
                                        'hidden md:table-cell',
                                    )}
                                >
                                    {account.code}
                                </TableCell>
                                <TableCell
                                    className={cn(
                                        NAME_CELL_CLASS,
                                        'hidden md:table-cell',
                                    )}
                                >
                                    <div
                                        className="break-words whitespace-normal"
                                        style={{
                                            paddingLeft: `${Math.max(0, account.level - 1) * 1.25}rem`,
                                        }}
                                    >
                                        {account.name}
                                    </div>
                                </TableCell>
                                <MobileIdentityCell>
                                    <div className="flex flex-col gap-0.5">
                                        <span className="font-mono text-xs text-muted-foreground">
                                            {account.code}
                                        </span>
                                        <span
                                            className="break-words whitespace-normal"
                                            style={{
                                                paddingLeft: `${Math.max(0, account.level - 1) * 0.75}rem`,
                                            }}
                                        >
                                            {account.name}
                                        </span>
                                    </div>
                                </MobileIdentityCell>
                                {columns.map((column) => (
                                    <AmountCell
                                        key={column.key}
                                        value={
                                            account.by_department[column.key] ??
                                            0
                                        }
                                    />
                                ))}
                                <AmountCell
                                    value={account.total}
                                    className={TOTAL_STICKY_CELL_CLASS}
                                />
                            </TableRow>
                        ))
                    )}
                </TableBody>
                <TableFooter>
                    {accounts.length > 0 && (
                        <TableRow>
                            <TableCell
                                className={cn(
                                    CODE_CELL_CLASS,
                                    'hidden md:table-cell',
                                )}
                            />
                            <TableCell
                                className={cn(
                                    TOTAL_LABEL_CLASS,
                                    'hidden md:table-cell',
                                )}
                            >
                                {totalLabel}
                            </TableCell>
                            <MobileIdentityCell className="text-right font-semibold">
                                {totalLabel}
                            </MobileIdentityCell>
                            {columns.map((column) => (
                                <AmountCell
                                    key={column.key}
                                    value={total.by_department[column.key] ?? 0}
                                    className="font-semibold"
                                />
                            ))}
                            <AmountCell
                                value={total.total}
                                className={cn(
                                    'font-semibold',
                                    TOTAL_STICKY_CELL_CLASS,
                                )}
                            />
                        </TableRow>
                    )}
                    {netIncome && (
                        <TableRow className="bg-muted/20 font-semibold">
                            <TableCell
                                className={cn(
                                    CODE_CELL_CLASS,
                                    'hidden md:table-cell',
                                )}
                            />
                            <TableCell
                                className={cn(
                                    TOTAL_LABEL_CLASS,
                                    'hidden md:table-cell',
                                )}
                            >
                                {t(
                                    'reports.financial.profit_loss_by_department.net_income',
                                )}
                            </TableCell>
                            <MobileIdentityCell className="text-right font-semibold">
                                {t(
                                    'reports.financial.profit_loss_by_department.net_income',
                                )}
                            </MobileIdentityCell>
                            {columns.map((column) => (
                                <AmountCell
                                    key={column.key}
                                    value={
                                        netIncome.by_department[column.key] ?? 0
                                    }
                                />
                            ))}
                            <AmountCell
                                value={netIncome.total}
                                className={TOTAL_STICKY_CELL_CLASS}
                            />
                        </TableRow>
                    )}
                </TableFooter>
            </Table>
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

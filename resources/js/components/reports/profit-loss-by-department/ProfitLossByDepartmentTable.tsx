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

export const DEPARTMENT_COLUMN_PICKER_THRESHOLD = 5;
const CODE_WIDTH_CLASS = 'w-[64px] min-w-[64px]';
const NAME_WIDTH_CLASS = 'w-[160px] min-w-[160px]';
const AMOUNT_WIDTH_CLASS = 'w-[124px] min-w-[124px]';
const SCROLLER_CLASS = 'md:[scrollbar-width:auto]';

const NUMERIC_CELL_CLASS =
    'pl-2 pr-3 text-right text-xs tabular-nums whitespace-nowrap';
const NUMERIC_HEAD_CLASS =
    'pl-2 pr-3 text-right text-xs tabular-nums whitespace-normal break-words';
const CODE_CELL_CLASS = `${CODE_WIDTH_CLASS} font-mono text-xs text-muted-foreground`;
const NAME_CELL_CLASS = `${NAME_WIDTH_CLASS} whitespace-normal break-words`;
const TOTAL_LABEL_CLASS = `${NAME_WIDTH_CLASS} text-right font-semibold`;

type ProfitLossByDepartmentTableProps = {
    departments: ProfitLossByDepartmentColumn[];
    revenues: ProfitLossByDepartmentAccount[];
    expenses: ProfitLossByDepartmentAccount[];
    totals: ProfitLossByDepartmentTotals;
};

type NamedColumn = { key: string; label: string };

function formatAmount(value: number): string {
    return value === 0 ? '-' : formatCurrency(value);
}

function AmountCell({
    value,
    className,
}: Readonly<{ value: number; className?: string }>) {
    return (
        <TableCell
            className={cn(AMOUNT_WIDTH_CLASS, NUMERIC_CELL_CLASS, className)}
        >
            {formatAmount(value)}
        </TableCell>
    );
}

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

function DepartmentBreakdown({
    columns,
    byDepartment,
}: Readonly<{
    columns: NamedColumn[];
    byDepartment: Record<string, number>;
}>) {
    const entries = columns
        .map((column) => ({
            column,
            value: byDepartment[column.key] ?? 0,
        }))
        .filter((entry) => entry.value !== 0);

    if (entries.length === 0) {
        return null;
    }

    return (
        <div className="mt-1.5 space-y-1">
            {entries.map(({ column, value }) => (
                <div
                    key={column.key}
                    data-testid="profit-loss-by-department-mobile-dept"
                    className="flex items-start justify-between gap-3 text-xs"
                >
                    <span className="min-w-0 break-words text-muted-foreground">
                        {column.label}
                    </span>
                    <span className="shrink-0 whitespace-nowrap text-foreground tabular-nums">
                        {formatCurrency(value)}
                    </span>
                </div>
            ))}
        </div>
    );
}

function MobileAccountRow({
    account,
    columns,
}: Readonly<{
    account: ProfitLossByDepartmentAccount;
    columns: NamedColumn[];
}>) {
    return (
        <div
            data-testid="profit-loss-by-department-mobile-account"
            className="py-2 first:pt-0 last:pb-0"
        >
            <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                    <div className="font-mono text-xs text-muted-foreground">
                        {account.code}
                    </div>
                    <div
                        className="text-sm break-words whitespace-normal text-foreground"
                        style={{
                            paddingLeft: `${Math.max(0, account.level - 1) * 0.75}rem`,
                        }}
                    >
                        {account.name}
                    </div>
                </div>
                <div className="shrink-0 text-right text-sm font-semibold whitespace-nowrap tabular-nums">
                    {formatAmount(account.total)}
                </div>
            </div>
            <DepartmentBreakdown
                columns={columns}
                byDepartment={account.by_department}
            />
        </div>
    );
}

function MobileSummaryCard({
    label,
    total,
    columns,
}: Readonly<{
    label: string;
    total: ProfitLossByDepartmentTotals['revenue'];
    columns: NamedColumn[];
}>) {
    return (
        <div
            data-testid="profit-loss-by-department-mobile-summary"
            className="rounded-xl bg-muted/40 p-3"
        >
            <div className="flex items-start justify-between gap-3">
                <span className="text-sm font-semibold text-foreground">
                    {label}
                </span>
                <span className="shrink-0 text-sm font-semibold whitespace-nowrap text-foreground tabular-nums">
                    {formatAmount(total.total)}
                </span>
            </div>
            <DepartmentBreakdown
                columns={columns}
                byDepartment={total.by_department}
            />
        </div>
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
    const emptyMessage = t('reports.financial.profit_loss_by_department.empty');
    const netIncomeLabel = t(
        'reports.financial.profit_loss_by_department.net_income',
    );

    return (
        <section className="flex min-w-0 flex-col gap-2">
            <h2 className="text-base font-semibold">{title}</h2>
            <div className="hidden min-w-0 md:block">
                <Table
                    edgeFade={false}
                    scrollClassName={SCROLLER_CLASS}
                    className="table-fixed"
                >
                    <AccountColgroup columns={columns} />
                    <TableHeader className="[&_th]:text-xs [&_th]:text-muted-foreground">
                        <TableRow>
                            <TableHead className={CODE_WIDTH_CLASS}>
                                {t('column.code')}
                            </TableHead>
                            <TableHead className={NAME_WIDTH_CLASS}>
                                {t('column.account_name')}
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
                                    {emptyMessage}
                                </TableCell>
                            </TableRow>
                        ) : (
                            accounts.map((account) => (
                                <TableRow key={account.id}>
                                    <TableCell className={CODE_CELL_CLASS}>
                                        {account.code}
                                    </TableCell>
                                    <TableCell className={NAME_CELL_CLASS}>
                                        <div
                                            className="break-words whitespace-normal"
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
                    <TableFooter>
                        {accounts.length > 0 && (
                            <TableRow>
                                <TableCell className={CODE_CELL_CLASS} />
                                <TableCell className={TOTAL_LABEL_CLASS}>
                                    {totalLabel}
                                </TableCell>
                                {columns.map((column) => (
                                    <AmountCell
                                        key={column.key}
                                        value={
                                            total.by_department[column.key] ?? 0
                                        }
                                        className="font-semibold"
                                    />
                                ))}
                                <AmountCell
                                    value={total.total}
                                    className="font-semibold"
                                />
                            </TableRow>
                        )}
                        {netIncome && (
                            <TableRow className="bg-muted/20 font-semibold">
                                <TableCell className={CODE_CELL_CLASS} />
                                <TableCell className={TOTAL_LABEL_CLASS}>
                                    {netIncomeLabel}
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
                </Table>
            </div>
            <div
                className="space-y-2 md:hidden"
                data-testid="profit-loss-by-department-mobile"
            >
                <div className="rounded-xl bg-card p-3">
                    {accounts.length === 0 ? (
                        <p className="py-4 text-center text-sm text-muted-foreground">
                            {emptyMessage}
                        </p>
                    ) : (
                        <div className="divide-y divide-border/40">
                            {accounts.map((account) => (
                                <MobileAccountRow
                                    key={account.id}
                                    account={account}
                                    columns={columns}
                                />
                            ))}
                        </div>
                    )}
                </div>
                {accounts.length > 0 ? (
                    <MobileSummaryCard
                        label={totalLabel}
                        total={total}
                        columns={columns}
                    />
                ) : null}
                {netIncome ? (
                    <MobileSummaryCard
                        label={netIncomeLabel}
                        total={netIncome}
                        columns={columns}
                    />
                ) : null}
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

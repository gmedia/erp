import type {
    ConsolidationAccountType,
    ConsolidationEntity,
    ConsolidationReport,
    ConsolidationStatementKey,
} from '@/types/consolidation';
import { formatNumberByRegionalSettings } from '@/utils/number-format';

export const CTA_CODE = '33000';
export const NCI_CODE = '34000';

const DEBIT_NORMAL: ConsolidationAccountType[] = ['asset', 'expense'];

/** Desimal string -> sen (BigInt) tanpa float noise. */
export function toCents(value: string | null | undefined): bigint {
    if (!value) {
        return 0n;
    }

    const match = /^(-?)(\d+)(?:\.(\d+))?$/.exec(value.trim());
    if (!match) {
        return 0n;
    }

    const cents = BigInt(
        match[2] + (match[3] ?? '').padEnd(2, '0').slice(0, 2),
    );

    return match[1] === '-' ? -cents : cents;
}

export function fromCents(value: bigint): string {
    const negative = value < 0n;
    const digits = (negative ? -value : value).toString().padStart(3, '0');

    return `${negative ? '-' : ''}${digits.slice(0, -2)}.${digits.slice(-2)}`;
}

/** Nominal regional; nol (atau noise) ditampilkan sebagai tanda pisah. */
export function formatCents(value: bigint): string {
    if (value === 0n) {
        return '-';
    }

    return formatNumberByRegionalSettings(Number(fromCents(value)), {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
}

/** Seperti formatMoney, tetapi nol tampil sebagai angka (0,00) untuk kartu ringkasan. */
export function formatMoneyStrict(value: string | null | undefined): string {
    return formatNumberByRegionalSettings(Number(fromCents(toCents(value))), {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
}

/** Seperti formatCents, tetapi nol tampil sebagai angka (0,00), mis. baris Total Neraca Saldo. */
export function formatCentsStrict(value: bigint): string {
    return formatMoneyStrict(fromCents(value));
}

export function formatMoney(value: string | null | undefined): string {
    return formatCents(toCents(value));
}

export function formatRate(value: string | null | undefined): string {
    if (!value) {
        return '-';
    }

    return formatNumberByRegionalSettings(value, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 6,
    });
}

export type StatementRowKind = 'section' | 'account' | 'subtotal' | 'total';

export interface StatementRow {
    key: string;
    kind: StatementRowKind;
    code?: string;
    name: string;
    /** Nilai per entitas (urutan sama dengan `report.entities`). */
    cells: bigint[];
    elimination: bigint;
    total: bigint;
    emphasis?: 'cta' | 'nci';
    /** Kunci label terjemahan untuk baris ringkasan (name = kunci). */
    labelKey?: string;
}

export interface StatementMatrix {
    rows: StatementRow[];
    /** Hanya Trial Balance: total debit/kredit konsolidasi. */
    trialBalanceTotals?: { debit: bigint; credit: bigint };
}

function typeFromCode(code: string): ConsolidationAccountType {
    switch (code.charAt(0)) {
        case '1':
            return 'asset';
        case '2':
            return 'liability';
        case '3':
            return 'equity';
        case '4':
        case '7':
            return 'revenue';
        default:
            return 'expense';
    }
}

interface AccountMeta {
    code: string;
    name: string;
    type: ConsolidationAccountType;
}

function collectAccounts(
    report: ConsolidationReport,
): Map<string, AccountMeta> {
    const accounts = new Map<string, AccountMeta>();
    const remember = (
        code: string,
        name: string,
        type: ConsolidationAccountType,
    ) => {
        if (!accounts.has(code)) {
            accounts.set(code, { code, name, type });
        }
    };

    const bs = report.balance_sheet;
    const is = report.income_statement;
    [
        ...bs.assets,
        ...bs.liabilities,
        ...bs.equity,
        ...is.revenue,
        ...is.expenses,
    ].forEach((line) => remember(line.code, line.name, line.type));

    report.entities.forEach((entity) =>
        entity.accounts.forEach((account) =>
            remember(account.code, account.name, account.type),
        ),
    );

    // CTA pengendali dapat non-nol pada entitas walau totalnya 0 setelah konsolidasi.
    if (
        report.entities.some(
            (entity) => toCents(entity.split.controlling_cta) !== 0n,
        )
    ) {
        remember(CTA_CODE, CTA_CODE, 'equity');
    }

    report.eliminations.forEach((elimination) => {
        remember(
            elimination.debit_account_code,
            elimination.debit_account_code,
            typeFromCode(elimination.debit_account_code),
        );
        remember(
            elimination.credit_account_code,
            elimination.credit_account_code,
            typeFromCode(elimination.credit_account_code),
        );
    });

    return accounts;
}

/** Nilai wajar (natural balance) akun pada entitas: ekuitas = bagian pengendali, 33000 = CTA pengendali. */
function entityBalance(entity: ConsolidationEntity, meta: AccountMeta): bigint {
    const account = entity.accounts.find((row) => row.code === meta.code);
    let balance = toCents(account?.translated_balance);

    if (meta.type === 'equity') {
        balance -= toCents(entity.split.nci_by_account[meta.code]);
    }

    if (meta.code === CTA_CODE) {
        balance += toCents(entity.split.controlling_cta);
    }

    return balance;
}

/** Dampak eliminasi per kode akun pada saldo wajar akun. */
function eliminationEffects(
    report: ConsolidationReport,
    accounts: Map<string, AccountMeta>,
): Map<string, bigint> {
    const effects = new Map<string, bigint>();

    report.eliminations.forEach((elimination) => {
        const amount = toCents(elimination.amount);
        (
            [
                [elimination.debit_account_code, true],
                [elimination.credit_account_code, false],
            ] as const
        ).forEach(([code, isDebit]) => {
            const type = accounts.get(code)?.type ?? typeFromCode(code);
            const debitNormal = DEBIT_NORMAL.includes(type);
            const delta = isDebit === debitNormal ? amount : -amount;
            effects.set(code, (effects.get(code) ?? 0n) + delta);
        });
    });

    return effects;
}

type RowValues = Pick<StatementRow, 'cells' | 'elimination' | 'total'>;

function sumRows(rows: RowValues[], entityCount: number): RowValues {
    return {
        cells: Array.from({ length: entityCount }, (_, index) =>
            rows.reduce((carry, row) => carry + (row.cells[index] ?? 0n), 0n),
        ),
        elimination: rows.reduce((carry, row) => carry + row.elimination, 0n),
        total: rows.reduce((carry, row) => carry + row.total, 0n),
    };
}

interface BuildContext {
    report: ConsolidationReport;
    accounts: Map<string, AccountMeta>;
    effects: Map<string, bigint>;
    totals: Map<string, bigint>;
}

function accountRow(context: BuildContext, meta: AccountMeta): StatementRow {
    return {
        key: `account-${meta.code}`,
        kind: 'account',
        code: meta.code,
        name: meta.name,
        cells: context.report.entities.map((entity) =>
            entityBalance(entity, meta),
        ),
        elimination: context.effects.get(meta.code) ?? 0n,
        total: context.totals.get(meta.code) ?? 0n,
        emphasis: meta.code === CTA_CODE ? 'cta' : undefined,
    };
}

function rowsForType(
    context: BuildContext,
    type: ConsolidationAccountType,
): StatementRow[] {
    return [...context.accounts.values()]
        .filter((meta) => meta.type === type && meta.code !== NCI_CODE)
        .sort((left, right) => left.code.localeCompare(right.code))
        .map((meta) => accountRow(context, meta))
        .filter(
            (row) =>
                row.total !== 0n ||
                row.elimination !== 0n ||
                row.cells.some((cell) => cell !== 0n),
        );
}

function labelRow(
    key: string,
    kind: StatementRowKind,
    labelKey: string,
    values: RowValues,
    emphasis?: StatementRow['emphasis'],
): StatementRow {
    return { key, kind, name: labelKey, labelKey, emphasis, ...values };
}

function sectionRow(
    key: string,
    labelKey: string,
    entityCount: number,
): StatementRow {
    return labelRow(key, 'section', labelKey, {
        cells: Array.from({ length: entityCount }, () => 0n),
        elimination: 0n,
        total: 0n,
    });
}

function netIncomeEffect(context: BuildContext): bigint {
    let effect = 0n;
    context.effects.forEach((delta, code) => {
        const type = context.accounts.get(code)?.type ?? typeFromCode(code);
        if (type === 'revenue') {
            effect += delta;
        } else if (type === 'expense') {
            effect -= delta;
        }
    });

    return effect;
}

function buildTrialBalance(context: BuildContext): StatementMatrix {
    const { report } = context;
    const count = report.entities.length;
    const signed = (type: ConsolidationAccountType, natural: bigint) =>
        DEBIT_NORMAL.includes(type) ? natural : -natural;

    const types: ConsolidationAccountType[] = [
        'asset',
        'liability',
        'equity',
        'revenue',
        'expense',
    ];
    const rows: StatementRow[] = types.flatMap((type) =>
        rowsForType(context, type).map((row) => ({
            ...row,
            cells: row.cells.map((cell) => signed(type, cell)),
            elimination: signed(type, row.elimination),
            total: signed(type, row.total),
        })),
    );

    // 34000: saldo awal NCI (porsi NCI atas laba berjalan sudah tercakup pada akun laba rugi 100%).
    const nciRow = report.trial_balance.rows.find(
        (row) => row.code === NCI_CODE,
    );
    const nciCells = report.entities.map(
        (entity) =>
            -(
                toCents(entity.split.nci_equity) -
                toCents(entity.split.nci_net_income)
            ),
    );
    const nciElimination = -(context.effects.get(NCI_CODE) ?? 0n);
    const nciTotal = nciRow
        ? toCents(nciRow.debit) - toCents(nciRow.credit)
        : 0n;
    const hasNci =
        nciElimination !== 0n ||
        nciTotal !== 0n ||
        nciCells.some((cell) => cell !== 0n);

    if (hasNci) {
        rows.push({
            key: `account-${NCI_CODE}`,
            kind: 'account',
            code: NCI_CODE,
            name:
                nciRow?.name ??
                report.balance_sheet.non_controlling_interest.name,
            cells: nciCells,
            elimination: nciElimination,
            total: nciTotal,
            emphasis: 'nci',
        });
    }
    rows.sort((left, right) =>
        (left.code ?? '').localeCompare(right.code ?? ''),
    );

    const totalRow = labelRow('total', 'total', 'tb_total', {
        ...sumRows(rows, count),
        total:
            toCents(report.trial_balance.total_debit) -
            toCents(report.trial_balance.total_credit),
    });

    return {
        rows: [...rows, totalRow],
        trialBalanceTotals: {
            debit: toCents(report.trial_balance.total_debit),
            credit: toCents(report.trial_balance.total_credit),
        },
    };
}

function buildIncomeStatement(context: BuildContext): StatementMatrix {
    const { report } = context;
    const count = report.entities.length;
    const income = report.income_statement;

    const revenue = rowsForType(context, 'revenue');
    const expenses = rowsForType(context, 'expense');
    const revenueSum = sumRows(revenue, count);
    const expenseSum = sumRows(expenses, count);
    const effect = netIncomeEffect(context);

    const netCells = revenueSum.cells.map(
        (cell, index) => cell - (expenseSum.cells[index] ?? 0n),
    );

    return {
        rows: [
            sectionRow('section-revenue', 'section_revenue', count),
            ...revenue,
            labelRow('total-revenue', 'subtotal', 'total_revenue', {
                ...revenueSum,
                total: toCents(income.total_revenue),
            }),
            sectionRow('section-expenses', 'section_expenses', count),
            ...expenses,
            labelRow('total-expenses', 'subtotal', 'total_expenses', {
                ...expenseSum,
                total: toCents(income.total_expenses),
            }),
            labelRow('net-income', 'total', 'net_income', {
                cells: netCells,
                elimination: revenueSum.elimination - expenseSum.elimination,
                total: toCents(income.consolidated_net_income),
            }),
            labelRow('net-income-owners', 'subtotal', 'net_income_owners', {
                cells: report.entities.map((entity) =>
                    toCents(entity.split.controlling_cye),
                ),
                elimination: effect,
                total: toCents(income.net_income_attributable_to_owners),
            }),
            labelRow(
                'net-income-nci',
                'subtotal',
                'net_income_nci',
                {
                    cells: report.entities.map((entity) =>
                        toCents(entity.split.nci_net_income),
                    ),
                    elimination: 0n,
                    total: toCents(income.net_income_attributable_to_nci),
                },
                'nci',
            ),
        ],
    };
}

function buildBalanceSheet(context: BuildContext): StatementMatrix {
    const { report } = context;
    const count = report.entities.length;
    const sheet = report.balance_sheet;

    const assets = rowsForType(context, 'asset');
    const liabilities = rowsForType(context, 'liability');
    const equity = rowsForType(context, 'equity');
    const assetSum = sumRows(assets, count);
    const liabilitySum = sumRows(liabilities, count);

    const cyeRow = labelRow('cye', 'account', 'current_year_earnings', {
        cells: report.entities.map((entity) =>
            toCents(entity.split.controlling_cye),
        ),
        elimination: netIncomeEffect(context),
        total: toCents(sheet.controlling_net_income),
    });
    const controllingSum = sumRows([...equity, cyeRow], count);
    const nciRow = labelRow(
        'nci',
        'account',
        'nci_row',
        {
            cells: report.entities.map((entity) =>
                toCents(entity.split.nci_equity),
            ),
            elimination: context.effects.get(NCI_CODE) ?? 0n,
            total: toCents(sheet.non_controlling_interest.balance),
        },
        'nci',
    );
    nciRow.code = NCI_CODE;
    const equityAndNci = sumRows([controllingSum, nciRow], count);

    return {
        rows: [
            sectionRow('section-assets', 'section_assets', count),
            ...assets,
            labelRow('total-assets', 'subtotal', 'total_assets', {
                ...assetSum,
                total: toCents(sheet.total_assets),
            }),
            sectionRow('section-liabilities', 'section_liabilities', count),
            ...liabilities,
            labelRow('total-liabilities', 'subtotal', 'total_liabilities', {
                ...liabilitySum,
                total: toCents(sheet.total_liabilities),
            }),
            sectionRow('section-equity', 'section_equity', count),
            ...equity,
            cyeRow,
            labelRow('controlling-equity', 'subtotal', 'controlling_equity', {
                ...controllingSum,
                total: toCents(sheet.controlling_equity),
            }),
            nciRow,
            labelRow('equity-and-nci', 'subtotal', 'total_equity_and_nci', {
                ...equityAndNci,
                total: toCents(sheet.total_equity_and_nci),
            }),
            labelRow(
                'liabilities-and-equity',
                'total',
                'total_liabilities_equity',
                {
                    cells: liabilitySum.cells.map(
                        (cell, index) =>
                            cell + (equityAndNci.cells[index] ?? 0n),
                    ),
                    elimination:
                        liabilitySum.elimination + equityAndNci.elimination,
                    total: toCents(sheet.total_liabilities_and_equity),
                },
            ),
        ],
    };
}

export function buildStatementMatrix(
    report: ConsolidationReport,
    statement: ConsolidationStatementKey,
): StatementMatrix {
    const accounts = collectAccounts(report);
    const context: BuildContext = {
        report,
        accounts,
        effects: eliminationEffects(report, accounts),
        totals: new Map(),
    };

    const bs = report.balance_sheet;
    const is = report.income_statement;
    [
        ...bs.assets,
        ...bs.liabilities,
        ...bs.equity,
        ...is.revenue,
        ...is.expenses,
    ].forEach((line) => context.totals.set(line.code, toCents(line.balance)));

    // Trial Balance membaca saldo wajar dari baris neraca/laba rugi; total tiap akun sama.
    if (statement === 'income_statement') {
        return buildIncomeStatement(context);
    }

    if (statement === 'balance_sheet') {
        return buildBalanceSheet(context);
    }

    return buildTrialBalance(context);
}

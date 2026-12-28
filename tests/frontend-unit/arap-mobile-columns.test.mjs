import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, describe, it } from 'node:test';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'outstanding-mobile-columns-'));
const entryOut = join(outDir, 'outstanding-columns.cjs');
const require = createRequire(join(root, 'package.json'));

let sets;

before(async () => {
    await build({
        absWorkingDir: root,
        stdin: {
            contents: [
                "export { arAgingReportColumns } from '@/components/reports/ar-aging-report/Columns';",
                "export { arOutstandingReportColumns } from '@/components/reports/ar-outstanding-report/Columns';",
                "export { customerStatementReportColumns } from '@/components/reports/customer-statement-report/Columns';",
                "export { apAgingReportColumns } from '@/components/reports/ap-aging-report/Columns';",
                "export { apOutstandingReportColumns } from '@/components/reports/ap-outstanding-report/Columns';",
            ].join('\n'),
            resolveDir: root,
            loader: 'ts',
        },
        outfile: entryOut,
        bundle: true,
        format: 'cjs',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        define: { 'import.meta.env': '{}' },
        logLevel: 'silent',
    });
    sets = require(entryOut);
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

const baseArKeys = [
    'customer_invoice.invoice_number',
    'customer.name',
    'branch.name',
    'customer_invoice.status',
    'grand_total',
    'amount_received',
    'credit_note_amount',
    'down_payment_applied',
    'amount_due',
];

const cardSets = [
    'arOutstandingReportColumns',
    'customerStatementReportColumns',
    'apOutstandingReportColumns',
];

const expectedDesktopKeys = {
    arAgingReportColumns: [
        'customer_invoice.invoice_number',
        'customer.name',
        'branch.name',
        'customer_invoice.status',
        'grand_total',
        'amount_received',
        'credit_note_amount',
        'down_payment_applied',
        'amount_due',
        'current',
        '1_30',
        '31_60',
        '61_90',
        'over_90',
    ],
    arOutstandingReportColumns: [...baseArKeys, 'days_overdue'],
    customerStatementReportColumns: [...baseArKeys, 'running_balance'],
    apAgingReportColumns: [
        'bill.number',
        'supplier.name',
        'branch.name',
        'bill.due_date',
        'grand_total',
        'amount_due',
        'current',
        'days_1_30',
        'days_31_60',
        'days_61_90',
        'days_over_90',
        'bill.status',
    ],
    apOutstandingReportColumns: [
        'bill.number',
        'supplier.name',
        'branch.name',
        'bill.due_date',
        'grand_total',
        'amount_paid',
        'amount_due',
        'days_overdue',
        'bill.status',
    ],
};

function roleCounts(columns) {
    const counts = {
        title: 0,
        subtitle: 0,
        badge: 0,
        amount: 0,
        detail: 0,
    };
    for (const column of columns) {
        const role = column.meta?.mobile;
        if (role && Object.hasOwn(counts, role)) {
            counts[role] += 1;
        }
    }
    return counts;
}

describe('AR outstanding, customer statement, and AP outstanding mobile cards', () => {
    it('gives card sets a single title, subtitle, amount, visible badge, and at most 3 details', () => {
        for (const name of cardSets) {
            const columns = sets[name];
            const counts = roleCounts(columns);
            assert.equal(counts.title, 1, `${name} title count`);
            assert.equal(counts.subtitle, 1, `${name} subtitle count`);
            assert.equal(counts.amount, 1, `${name} amount count`);
            assert.ok(counts.badge >= 1, `${name} badge count`);
            assert.ok(
                counts.detail >= 1 && counts.detail <= 3,
                `${name} detail count`,
            );

            for (const column of columns) {
                if (column.meta?.mobile === 'badge') {
                    assert.equal(
                        column.meta.mobileCardVisible,
                        true,
                        `${name} badge mobileCardVisible`,
                    );
                }
                if (column.meta?.mobile === 'detail') {
                    assert.ok(
                        column.meta.mobileLabel !== undefined,
                        `${name} detail mobileLabel`,
                    );
                }
            }
        }
    });

    it('keeps AR and AP aging reports in horizontal mobile table mode without mobile card roles', () => {
        for (const name of ['arAgingReportColumns', 'apAgingReportColumns']) {
            for (const column of sets[name]) {
                assert.equal(
                    column.meta?.mobile,
                    undefined,
                    `${name} intentionally keeps mobile table (no card role)`,
                );
            }
        }
        assert.equal(sets.arAgingReportColumns[0].meta?.identity, true);
        assert.equal(sets.arAgingReportColumns[0].meta?.mobile, undefined);
    });

    it('translates the days overdue header on desktop and on the card', () => {
        const label = { key: 'column.days_overdue', fallback: 'Days Overdue' };

        for (const name of [
            'arOutstandingReportColumns',
            'apOutstandingReportColumns',
        ]) {
            const column = sets[name].find(
                (item) => item.accessorKey === 'days_overdue',
            );
            assert.deepEqual(column.meta.headerLabel, label, name);
            assert.deepEqual(column.meta.mobileLabel, label, name);
        }
    });

    it('keeps all desktop column keys and order unchanged across all five sets', () => {
        for (const [name, expectedKeys] of Object.entries(
            expectedDesktopKeys,
        )) {
            const actualKeys = sets[name].map(
                (column) => column.accessorKey ?? column.id,
            );
            assert.deepEqual(actualKeys, expectedKeys, name);
        }
    });
});

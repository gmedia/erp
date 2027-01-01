// Unit tests for purchasing budget control helpers (#2288).
//
// Jalankan: npm run test:frontend-unit

import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, describe, it } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'budget-control-helpers-'));

let helpers;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            helpers:
                'resources/js/components/budgets/budget-control-helpers.ts',
        },
        outdir: outDir,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        logLevel: 'silent',
    });

    helpers = await import(pathToFileURL(join(outDir, 'helpers.js')).href);
});

after(() => rmSync(outDir, { recursive: true, force: true }));

describe('extractBudgetWarnings', () => {
    it('returns empty array when response has no budget_warnings', () => {
        assert.deepEqual(helpers.extractBudgetWarnings(null), []);
        assert.deepEqual(helpers.extractBudgetWarnings({ data: {} }), []);
    });

    it('filters valid structured warnings from response', () => {
        const result = helpers.extractBudgetWarnings({
            budget_warnings: [
                {
                    scope: 'company_period',
                    budget_ids: [1],
                    period_start: '2026-01-01',
                    period_end: '2026-12-31',
                    branch_id: null,
                    department_id: null,
                    account_id: null,
                    account_code: null,
                    account_name: null,
                    budget_amount: '1000.00',
                    actual_spent: '600.00',
                    open_commitments: '0.00',
                    candidate_amount: '500.00',
                    projected_total: '1100.00',
                    remaining_amount: '400.00',
                    exceeded_amount: '100.00',
                    exceeded: true,
                    message: 'Over budget by 100.00.',
                },
                { invalid: true },
            ],
        });

        assert.equal(result.length, 1);
        assert.equal(result[0].exceeded_amount, '100.00');
        assert.equal(
            helpers.formatBudgetWarningToast(result),
            'Over budget by 100.00.',
        );
    });
});

describe('buildPurchaseRequestBudgetLines', () => {
    it('computes line amounts and falls back to estimated_amount when no items exist', () => {
        assert.deepEqual(
            helpers.buildPurchaseRequestBudgetLines([
                { quantity: 3, estimated_unit_price: 250.5 },
                { quantity: 0, estimated_unit_price: 100 },
            ]),
            [{ amount: 751.5 }],
        );

        assert.deepEqual(helpers.buildPurchaseRequestBudgetLines([], 5000), [
            { amount: 5000 },
        ]);
    });
});

describe('buildPurchaseOrderBudgetLines', () => {
    it('applies discount/tax and keeps purchase_request_item_id linkage', () => {
        assert.deepEqual(
            helpers.buildPurchaseOrderBudgetLines([
                {
                    purchase_request_item_id: '42',
                    quantity: 2,
                    unit_price: 1000,
                    discount_percent: 10,
                    tax_percent: 11,
                },
                {
                    purchase_request_item_id: '',
                    quantity: 1,
                    unit_price: 500,
                    discount_percent: 0,
                    tax_percent: 0,
                },
            ]),
            [
                { purchase_request_item_id: 42, quantity: 2, amount: 1998 },
                { purchase_request_item_id: null, quantity: 1, amount: 500 },
            ],
        );
    });
});

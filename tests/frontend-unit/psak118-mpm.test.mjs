import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, describe, it } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'psak118-mpm-'));
const entryOut = join(outDir, 'psak118-mpm.mjs');

let mpm;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: ['resources/js/components/reports/financial/psak118-mpm.ts'],
        outfile: entryOut,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        logLevel: 'silent',
    });
    mpm = await import(pathToFileURL(entryOut).href);
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

describe('psak118-mpm helpers', () => {
    it('uses exact PSAK 118 subtotal keys', () => {
        assert.deepEqual(mpm.MPM_BASE_SUBTOTALS, [
            'operating_profit',
            'profit_before_financing_and_income_tax',
            'net_profit',
        ]);
    });

    it('validates code, name, and adjustment lines cleanly', () => {
        const errors = mpm.validateMpmDraft(mpm.emptyMpmDraft());
        assert.deepEqual(
            errors.map((error) => error.field),
            ['code', 'name', 'adjustments.0.label', 'adjustments.0.account_codes'],
        );

        const badCodeErrors = mpm.validateMpmDraft({
            ...mpm.emptyMpmDraft(),
            code: 'INVALID CODE!',
            name: 'Adjusted Operating Profit',
            adjustments: [
                {
                    label: 'Exclude restructuring',
                    sign: 'subtract',
                    account_codes: ['51000'],
                },
            ],
        });
        assert.deepEqual(
            badCodeErrors.map((error) => error.messageKey),
            ['psak118.mpm.validation.code_format'],
        );

        assert.deepEqual(
            mpm.validateMpmDraft({
                code: 'ADJ_OP',
                name: 'Adjusted Operating Profit',
                description: '',
                base_subtotal: 'operating_profit',
                is_active: true,
                sort_order: '10',
                adjustments: [
                    {
                        label: 'Exclude restructuring',
                        sign: 'subtract',
                        account_codes: ['51000'],
                    },
                ],
            }),
            [],
        );
    });

    it('normalizes payload fields and deduplicates account codes', () => {
        const payload = mpm.buildMpmPayload({
            code: '  ADJ_OP  ',
            name: '  Adjusted Operating Profit ',
            description: '   ',
            base_subtotal: 'operating_profit',
            is_active: true,
            sort_order: '-5',
            adjustments: [
                {
                    label: '  Restructuring  ',
                    sign: 'subtract',
                    account_codes: [' 51000 ', '51000', '52000'],
                },
            ],
        });

        assert.deepEqual(payload, {
            code: 'ADJ_OP',
            name: 'Adjusted Operating Profit',
            description: null,
            base_subtotal: 'operating_profit',
            is_active: true,
            sort_order: 0,
            adjustments: [
                {
                    label: 'Restructuring',
                    sign: 'subtract',
                    account_codes: ['51000', '52000'],
                },
            ],
        });
    });

    it('toggles account codes and detects negative decimal strings', () => {
        assert.deepEqual(mpm.toggleAccountCode(['51000'], '52000'), [
            '51000',
            '52000',
        ]);
        assert.deepEqual(mpm.toggleAccountCode(['51000', '52000'], '51000'), [
            '52000',
        ]);
        assert.equal(mpm.adjustmentSignPrefix('add'), '+');
        assert.equal(mpm.adjustmentSignPrefix('subtract'), '−');
        assert.equal(mpm.isNegativeDecimalString('-10.25'), true);
        assert.equal(mpm.isNegativeDecimalString('0.00'), false);
        assert.equal(mpm.isNegativeDecimalString('10.25'), false);
    });
});

import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, describe, it } from 'node:test';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'pnl-dept-pdf-'));
const entryOut = join(outDir, 'pnl-dept-pdf.cjs');
const require = createRequire(join(root, 'package.json'));

let helpers;

before(async () => {
    await build({
        absWorkingDir: root,
        stdin: {
            contents: [
                "export { getSelectedDepartmentKeys } from '@/components/reports/profit-loss-by-department/selectedDepartmentKeys';",
                "export { buildFinancialReportPdfFilters } from '@/components/reports/financial/financialReportPdfFilters';",
                "export { handleBlobApiError } from '@/utils/blobError';",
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
    helpers = require(entryOut);
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

describe('profit-loss-by-department PDF column selection & payload', () => {
    const columns = [
        { key: '1', id: 1, name: 'Divisi Ritel' },
        { key: '2', id: 2, name: 'Divisi Proyek' },
        { key: 'none', id: null, name: null },
    ];

    it('omits department_ids when no columns are hidden or all columns are hidden', () => {
        assert.equal(
            helpers.getSelectedDepartmentKeys(columns, []),
            undefined,
        );
        assert.equal(
            helpers.getSelectedDepartmentKeys(columns, ['999']),
            undefined,
        );
        assert.equal(
            helpers.getSelectedDepartmentKeys(columns, ['1', '2', 'none']),
            undefined,
        );
        assert.equal(helpers.getSelectedDepartmentKeys([], ['1']), undefined);
    });

    it('keeps visible department IDs and none when a subset is hidden', () => {
        assert.deepEqual(helpers.getSelectedDepartmentKeys(columns, ['2']), [
            '1',
            'none',
        ]);
        assert.deepEqual(
            helpers.getSelectedDepartmentKeys(columns, ['1', '2']),
            ['none'],
        );
        assert.deepEqual(
            helpers.getSelectedDepartmentKeys(columns, ['none']),
            ['1', '2'],
        );
    });

    it('builds PDF request payload with department_ids only when a subset is provided', () => {
        assert.deepEqual(
            helpers.buildFinancialReportPdfFilters({
                selectedYearId: 2026,
                branchId: '7',
                departmentIds: undefined,
            }),
            {
                fiscal_year_id: '2026',
                branch_id: '7',
            },
        );

        assert.deepEqual(
            helpers.buildFinancialReportPdfFilters({
                selectedYearId: 2026,
                branchId: '7',
                departmentIds: [],
            }),
            {
                fiscal_year_id: '2026',
                branch_id: '7',
            },
        );

        assert.deepEqual(
            helpers.buildFinancialReportPdfFilters({
                selectedYearId: 2026,
                branchId: '7',
                departmentIds: ['1', 'none'],
            }),
            {
                fiscal_year_id: '2026',
                branch_id: '7',
                department_ids: ['1', 'none'],
            },
        );
    });

    it('extracts backend error message from 422 JSON blob response', async () => {
        const message =
            'This report is too large for a PDF. Use Export to download it as an Excel file.';
        const blob = new Blob(
            [
                JSON.stringify({
                    message,
                    error_code: 'report.pdf_too_large',
                }),
            ],
            { type: 'application/json' },
        );

        await assert.doesNotReject(() =>
            helpers.handleBlobApiError(
                { response: { status: 422, data: blob } },
                'Fallback message',
            ),
        );
    });
});

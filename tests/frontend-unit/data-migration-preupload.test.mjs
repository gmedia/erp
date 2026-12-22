// Unit test validasi klien sebelum unggah spreadsheet cutover (Issue #1889).
//
// Modul murni `cutover-preupload-validation.ts` diuji dengan `node:test` + esbuild
// (pola sama dengan test frontend-unit lain). Rendering Alert dan alur unggah
// dicakup E2E Playwright.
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
const outDir = mkdtempSync(join(tmpdir(), 'data-migration-preupload-'));

let mod;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            preupload:
                'resources/js/components/data-migration/cutover-preupload-validation.ts',
        },
        outdir: outDir,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        logLevel: 'silent',
    });

    mod = await import(pathToFileURL(join(outDir, 'preupload.js')).href);
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

describe('validateCutoverFileMeta', () => {
    it('menerima .csv, .xlsx, dan .txt yang tidak kosong', () => {
        for (const name of ['migrasi.csv', 'saldo-awal.XLSX', 'ekspor.txt']) {
            assert.deepEqual(mod.validateCutoverFileMeta({ name, size: 1024 }), {
                valid: true,
                code: null,
                extension: name.split('.').pop().toLowerCase(),
            });
        }
    });

    it('menolak berkas 0 byte sebagai empty_file', () => {
        assert.deepEqual(
            mod.validateCutoverFileMeta({ name: 'kosong.csv', size: 0 }),
            { valid: false, code: 'empty_file', extension: 'csv' },
        );
    });

    it('menolak .xls lama dengan kode legacy_xls', () => {
        assert.deepEqual(
            mod.validateCutoverFileMeta({ name: 'saldo-lama.xls', size: 2048 }),
            { valid: false, code: 'legacy_xls', extension: 'xls' },
        );
    });

    it('menolak ekstensi tidak didukung', () => {
        for (const name of ['laporan.pdf', 'arsip.zip', 'tanpa-ekstensi']) {
            const result = mod.validateCutoverFileMeta({ name, size: 2048 });

            assert.equal(result.valid, false);
            assert.equal(result.code, 'unsupported_extension');
        }
    });
});

describe('parseCsvHeaderLine', () => {
    it('membuang BOM UTF-8 dan menormalkan header koma', () => {
        const parsed = mod.parseCsvHeaderLine(
            '\uFEFFAccount_Code, Account_Name ,Debit\n11110,Kas,100',
        );

        assert.equal(parsed.delimiter, ',');
        assert.deepEqual(parsed.headers, [
            'Account_Code',
            'Account_Name',
            'Debit',
        ]);
        assert.deepEqual(parsed.normalizedHeaders, [
            'account_code',
            'account_name',
            'debit',
        ]);
    });

    it('mendeteksi delimiter titik koma', () => {
        const parsed = mod.parseCsvHeaderLine(
            'Kode Pelanggan;Nama Pelanggan;Email\nPLG-1,Budi,budi@example.com',
        );

        assert.equal(parsed.delimiter, ';');
        assert.deepEqual(parsed.headers, [
            'Kode Pelanggan',
            'Nama Pelanggan',
            'Email',
        ]);
        assert.deepEqual(parsed.normalizedHeaders, [
            'kode pelanggan',
            'nama pelanggan',
            'email',
        ]);
    });

    it('mendeteksi delimiter tab', () => {
        const parsed = mod.parseCsvHeaderLine(
            'account_code\taccount_name\tdebit',
        );

        assert.equal(parsed.delimiter, '\t');
        assert.deepEqual(parsed.headers, [
            'account_code',
            'account_name',
            'debit',
        ]);
    });

    it('menangani sel header ber-kutip termasuk delimiter dan kutip ganda', () => {
        const parsed = mod.parseCsvHeaderLine(
            '"Kode Pelanggan";"Nama, Lengkap";"Alamat ""Utama"""',
        );

        assert.equal(parsed.delimiter, ';');
        assert.deepEqual(parsed.headers, [
            'Kode Pelanggan',
            'Nama, Lengkap',
            'Alamat "Utama"',
        ]);
    });

    it('mengabaikan delimiter lain di dalam sel ber-kutip saat mendeteksi delimiter', () => {
        const parsed = mod.parseCsvHeaderLine(
            'account_code,"catatan; tambahan; lainnya"',
        );

        assert.equal(parsed.delimiter, ',');
        assert.deepEqual(parsed.headers, [
            'account_code',
            'catatan; tambahan; lainnya',
        ]);
    });

    it('melewati baris kosong awal dan mengembalikan daftar kosong untuk teks kosong', () => {
        const parsed = mod.parseCsvHeaderLine('\n\r\naccount_code,debit\n');
        assert.deepEqual(parsed.headers, ['account_code', 'debit']);

        const empty = mod.parseCsvHeaderLine('   \n\t\n');
        assert.deepEqual(empty, {
            delimiter: ',',
            headers: [],
            normalizedHeaders: [],
        });
    });
});

describe('inspectCsvHeaders', () => {
    it('melaporkan kolom wajib/hilang dan kolom asing tanpa sel kosong di ujung', () => {
        const inspection = mod.inspectCsvHeaders(
            ['Account_Code', 'extra_column', '  ', ''],
            ['account_code', 'debit', 'credit'],
            ['account_code', 'debit'],
        );

        assert.deepEqual(inspection.missingRequired, ['debit']);
        assert.deepEqual(inspection.missingHeaders, ['debit', 'credit']);
        assert.deepEqual(inspection.unknownHeaders, ['extra_column']);
        assert.equal(inspection.hasWarnings, true);
    });

    it('mencocokkan tanpa membedakan huruf besar/kecil dan spasi tepi', () => {
        const inspection = mod.inspectCsvHeaders(
            [' Account_Code ', 'DEBIT', 'Credit'],
            ['account_code', 'debit', 'credit'],
            ['account_code', 'debit', 'credit'],
        );

        assert.deepEqual(inspection, {
            missingRequired: [],
            missingHeaders: [],
            unknownHeaders: [],
            hasWarnings: false,
        });
    });

    it('menganggap kolom asing duplikat hanya sekali dan mempertahankan nama asli', () => {
        const inspection = mod.inspectCsvHeaders(
            ['account_code', 'Catatan', 'catatan'],
            ['account_code'],
        );

        assert.deepEqual(inspection.missingHeaders, []);
        assert.deepEqual(inspection.unknownHeaders, ['Catatan']);
    });
});

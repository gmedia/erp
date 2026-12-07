// Unit test jam absensi termasuk shift malam SHF-MAL 23:00-07:00 (T3A-PR7a, #1058).
//
// Fungsi murni diuji di sini; rendering dan alur klik dicakup E2E Playwright.
// Setiap test membangun datanya sendiri (mandiri, tidak bergantung urutan).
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
const outDir = mkdtempSync(join(tmpdir(), 'hr-attendance-clock-'));

let clock;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            'hr-attendance-clock':
                'resources/js/components/hr-attendance/hr-attendance-clock.ts',
        },
        outdir: outDir,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        logLevel: 'silent',
    });

    clock = await import(
        pathToFileURL(join(outDir, 'hr-attendance-clock.js')).href
    );
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

const values = (overrides = {}) => ({
    attendance_date: '2026-03-10',
    status: 'present',
    clock_in: '08:00',
    clock_out: '17:00',
    ...overrides,
});

describe('clockPayload', () => {
    it('shift siang: jam pulang tetap di tanggal yang sama', () => {
        assert.deepEqual(clock.clockPayload(values()), {
            clock_in_at: '2026-03-10T08:00:00',
            clock_out_at: '2026-03-10T17:00:00',
        });
    });

    it('shift malam SHF-MAL 23:00-07:00: jam pulang maju satu hari', () => {
        assert.deepEqual(
            clock.clockPayload(
                values({ clock_in: '23:00', clock_out: '07:00' }),
            ),
            {
                clock_in_at: '2026-03-10T23:00:00',
                clock_out_at: '2026-03-11T07:00:00',
            },
        );
    });

    it('shift malam di akhir bulan dan akhir tahun melintasi batas bulan/tahun', () => {
        assert.equal(
            clock.clockPayload(
                values({
                    attendance_date: '2026-02-28',
                    clock_in: '23:00',
                    clock_out: '07:00',
                }),
            ).clock_out_at,
            '2026-03-01T07:00:00',
        );
        assert.equal(
            clock.clockPayload(
                values({
                    attendance_date: '2026-12-31',
                    clock_in: '23:00',
                    clock_out: '07:00',
                }),
            ).clock_out_at,
            '2027-01-01T07:00:00',
        );
    });

    it('jam pulang kosong tidak dimajukan', () => {
        assert.deepEqual(clock.clockPayload(values({ clock_out: '' })), {
            clock_in_at: '2026-03-10T08:00:00',
            clock_out_at: null,
        });
    });

    it('status tanpa jam kerja mengirim null', () => {
        for (const status of ['absent', 'leave', 'holiday']) {
            assert.deepEqual(clock.clockPayload(values({ status })), {
                clock_in_at: null,
                clock_out_at: null,
            });
        }
    });
});

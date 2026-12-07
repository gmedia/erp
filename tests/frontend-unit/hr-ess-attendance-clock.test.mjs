// Unit test resolveOpenRecord (ESS Absensi Saya, #1068): record belum ditutup yang
// berumur >= 2 hari TIDAK boleh dianggap shift aktif (server hanya menutup hari ini/kemarin),
// sehingga tombol Clock-in tidak terkunci.
//
// Setiap test membangun datanya sendiri (mandiri). Jalankan: npm run test:frontend-unit

import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, describe, it } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'hr-ess-attendance-clock-'));

let clock;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            'ess-attendance-clock':
                'resources/js/components/hr-ess/essAttendanceClock.ts',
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
        pathToFileURL(join(outDir, 'ess-attendance-clock.js')).href
    );
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

const TODAY = '2026-12-07';
const YESTERDAY = '2026-12-06';

const record = (overrides = {}) => ({
    attendance_date: TODAY,
    clock_in_at: '2026-12-07T08:00:00+07:00',
    clock_out_at: null,
    status: 'present',
    ...overrides,
});

describe('resolveOpenRecord', () => {
    it('memprioritaskan record hari ini', () => {
        const today = record();
        const yesterday = record({ attendance_date: YESTERDAY });

        assert.equal(
            clock.resolveOpenRecord([yesterday, today], TODAY, YESTERDAY),
            today,
        );
    });

    it('shift malam: record kemarin yang belum ditutup dianggap aktif', () => {
        const yesterday = record({ attendance_date: YESTERDAY });

        assert.equal(
            clock.resolveOpenRecord([yesterday], TODAY, YESTERDAY),
            yesterday,
        );
    });

    it('record belum ditutup dari 2+ hari lalu diabaikan (Clock-in tidak terkunci)', () => {
        const stale = record({ attendance_date: '2026-12-05' });

        assert.equal(clock.resolveOpenRecord([stale], TODAY, YESTERDAY), null);
    });

    it('record kemarin yang sudah ditutup atau tanpa clock-in diabaikan', () => {
        const closed = record({
            attendance_date: YESTERDAY,
            clock_out_at: '2026-12-07T06:00:00+07:00',
        });
        const noClockIn = record({
            attendance_date: YESTERDAY,
            clock_in_at: null,
        });

        assert.equal(
            clock.resolveOpenRecord([closed, noClockIn], TODAY, YESTERDAY),
            null,
        );
    });
});

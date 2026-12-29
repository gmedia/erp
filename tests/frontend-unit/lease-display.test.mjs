import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, describe, it } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'lease-display-'));
const entryOut = join(outDir, 'lease-display.mjs');

let display;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: ['resources/js/components/leases/lease-display.ts'],
        outfile: entryOut,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        logLevel: 'silent',
    });
    display = await import(pathToFileURL(entryOut).href);
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

describe('initialOpenSchedule', () => {
    it('opens the next period that still has to be posted', () => {
        assert.equal(
            display.initialOpenSchedule([
                { ulid: 'a', status: 'superseded' },
                { ulid: 'b', status: 'posted' },
                { ulid: 'c', status: 'scheduled' },
                { ulid: 'd', status: 'scheduled' },
            ]),
            'c',
        );
    });

    it('falls back to the first period, or nothing when empty', () => {
        assert.equal(
            display.initialOpenSchedule([
                { ulid: 'a', status: 'posted' },
                { ulid: 'b', status: 'posted' },
            ]),
            'a',
        );
        assert.equal(display.initialOpenSchedule([]), undefined);
    });
});

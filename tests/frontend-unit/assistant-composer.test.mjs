import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, describe, it } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'assistant-composer-'));
const entryOut = join(outDir, 'assistant-composer.mjs');

let composer;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: ['resources/js/lib/assistant-composer.ts'],
        outfile: entryOut,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        logLevel: 'silent',
    });
    composer = await import(pathToFileURL(entryOut).href);
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

describe('shouldSubmitComposerOnEnter', () => {
    const submits = (...args) => composer.shouldSubmitComposerOnEnter(...args);

    it('submits on plain Enter on desktop only', () => {
        assert.equal(submits('Enter', false, false, false), true);
        assert.equal(submits('Enter', false, false, true), false);
    });

    it('never submits on Shift+Enter, IME composition, or non-Enter keys', () => {
        assert.equal(submits('Enter', true, false, false), false);
        assert.equal(submits('Enter', true, false, true), false);
        assert.equal(submits('Enter', false, true, false), false);
        assert.equal(submits('Enter', false, true, true), false);
        assert.equal(submits('a', false, false, false), false);
        assert.equal(submits('Escape', false, false, false), false);
    });
});

describe('shouldShowComposerCharCounter', () => {
    it('shows counter only near the maximum length', () => {
        assert.equal(composer.shouldShowComposerCharCounter(0), false);
        assert.equal(composer.shouldShowComposerCharCounter(3199), false);
        assert.equal(composer.shouldShowComposerCharCounter(3200), true);
        assert.equal(composer.shouldShowComposerCharCounter(4000), true);
    });
});

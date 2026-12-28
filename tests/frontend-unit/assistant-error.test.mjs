import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, describe, it } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'assistant-error-'));
const entryOut = join(outDir, 'assistant-error.mjs');

let errorKeys;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: ['resources/js/lib/assistant-error.ts'],
        outfile: entryOut,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        logLevel: 'silent',
    });
    errorKeys = await import(pathToFileURL(entryOut).href);
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

describe('assistantErrorMessageKey', () => {
    const keyFor = (code, status) =>
        errorKeys.assistantErrorMessageKey(code, status);

    it('maps turn lifecycle codes to their specific message keys', () => {
        const cases = {
            'assistant.quota_exceeded': 'assistant.errors.quota_exceeded',
            'assistant.turn_in_progress': 'assistant.errors.turn_in_progress',
            'assistant.installation_busy': 'assistant.errors.installation_busy',
            'assistant.llm_unavailable': 'assistant.errors.llm_unavailable',
        };

        for (const [code, expected] of Object.entries(cases)) {
            assert.equal(keyFor(code, 429), expected);
        }
    });

    it('maps stored failed-message codes to timeout or provider messages', () => {
        assert.equal(keyFor('assistant.timeout'), 'assistant.errors.timeout');
        assert.equal(keyFor('job_failed'), 'assistant.errors.timeout');
        assert.equal(
            keyFor('assistant.provider_failed'),
            'assistant.errors.provider_failed',
        );
    });

    it('falls back to rate limit on HTTP 429 and generic otherwise', () => {
        assert.equal(
            keyFor('validation_error', 429),
            'assistant.errors.rate_limited',
        );
        assert.equal(keyFor(undefined, 429), 'assistant.errors.rate_limited');
        assert.equal(
            keyFor('assistant.tool_steps_exceeded'),
            'assistant.errors.generic',
        );
        assert.equal(keyFor(null), 'assistant.errors.generic');
        assert.equal(keyFor(''), 'assistant.errors.generic');
        assert.equal(keyFor(undefined), 'assistant.errors.generic');
    });
});

// Unit test langkah kedua login password (#2076).
//
// Fungsi murni di resources/js/lib/two-factor-login.ts diuji dengan node:test +
// esbuild (pola sama dengan test frontend-unit lain).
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
const outDir = mkdtempSync(join(tmpdir(), 'two-factor-login-'));

let twoFactor;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            'two-factor-login': 'resources/js/lib/two-factor-login.ts',
        },
        outdir: outDir,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        logLevel: 'silent',
    });

    twoFactor = await import(
        pathToFileURL(join(outDir, 'two-factor-login.js')).href
    );
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

describe('twoFactorTicketFrom', () => {
    it('returns the ticket of a challenge response', () => {
        assert.equal(
            twoFactor.twoFactorTicketFrom({
                requires_two_factor: true,
                two_factor_ticket: 'abc',
            }),
            'abc',
        );
    });

    it('returns null for a normal login and for malformed responses', () => {
        for (const payload of [
            { token: '1|abc', user: {} },
            { requires_two_factor: true },
            { requires_two_factor: true, two_factor_ticket: '' },
            { requires_two_factor: false, two_factor_ticket: 'abc' },
            null,
            '<html></html>',
        ]) {
            assert.equal(twoFactor.twoFactorTicketFrom(payload), null);
        }
    });
});

describe('readTwoFactorChallengeState', () => {
    it('keeps the page the user wanted', () => {
        assert.deepEqual(
            twoFactor.readTwoFactorChallengeState({
                ticket: 'abc',
                from: '/assets',
            }),
            { ticket: 'abc', from: '/assets' },
        );
    });

    it('falls back to the dashboard', () => {
        assert.deepEqual(
            twoFactor.readTwoFactorChallengeState({ ticket: 'abc' }),
            { ticket: 'abc', from: '/dashboard' },
        );
    });

    it('returns null when the page is opened without a ticket', () => {
        for (const state of [null, undefined, {}, { ticket: '' }]) {
            assert.equal(twoFactor.readTwoFactorChallengeState(state), null);
        }
    });
});

describe('mustSignInAgain', () => {
    it('is true only when the ticket can no longer be used', () => {
        assert.equal(
            twoFactor.mustSignInAgain('two_factor.ticket_invalid'),
            true,
        );
        assert.equal(
            twoFactor.mustSignInAgain('two_factor.attempts_exceeded'),
            true,
        );
        assert.equal(twoFactor.mustSignInAgain('invalid_two_factor_code'), true);
        assert.equal(
            twoFactor.mustSignInAgain('two_factor.code_invalid'),
            false,
        );
        assert.equal(
            twoFactor.mustSignInAgain('two_factor.account_locked'),
            false,
        );
        assert.equal(twoFactor.mustSignInAgain(undefined), false);
    });
});

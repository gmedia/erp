import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, describe, it } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'system-health-metrics-'));
const entryOut = join(outDir, 'metrics-helpers.mjs');

let helpers;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            h: 'resources/js/components/system-health/metrics-helpers.ts',
        },
        outfile: entryOut,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        logLevel: 'silent',
    });
    helpers = await import(pathToFileURL(entryOut).href);
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

describe('system health metrics helpers', () => {
    it('clamps percentages safely and handles null values', () => {
        assert.equal(helpers.clampPercent(null), 0);
        assert.equal(helpers.clampPercent(Number.NaN), 0);
        assert.equal(helpers.clampPercent(120), 100);
        assert.equal(helpers.clampPercent(-5), 0);
        assert.equal(helpers.clampPercent(62.5), 62.5);
    });

    it('maps usage thresholds to semantic badge variants', () => {
        assert.equal(helpers.usageTone(null), 'outline');
        assert.equal(helpers.usageTone(40), 'success');
        assert.equal(helpers.usageTone(80), 'warning');
        assert.equal(helpers.usageTone(95), 'destructive-soft');
        assert.equal(helpers.toneTextClass('success'), 'text-success');
        assert.equal(
            helpers.toneTextClass('destructive-soft'),
            'text-destructive-foreground',
        );
    });

    it('treats lower buffer pool hit ratio as worse', () => {
        assert.equal(helpers.ratioQualityTone(99.2), 'success');
        assert.equal(helpers.ratioQualityTone(92), 'warning');
        assert.equal(helpers.ratioQualityTone(80), 'destructive-soft');
    });

    it('formats metric numbers and renders dash for missing values', () => {
        assert.equal(helpers.formatMetricNumber(null, 'id'), '-');
        assert.equal(helpers.formatMetricNumber(undefined, 'en'), '-');
        assert.equal(helpers.formatMetricNumber(99.25, 'en', 2), '99.25');
        assert.match(helpers.formatMetricNumber(99.25, 'id', 2), /^99[.,]25$/);
    });
});

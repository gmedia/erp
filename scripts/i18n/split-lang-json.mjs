#!/usr/bin/env node
/**
 * One-off, idempotent splitter for Issue #1364.
 *
 * Moves flat dotted keys (`prefix.rest`) out of the root `lang/{en,id}.json` into
 * `lang/{en,id}/<prefix>.json` for every prefix that owns at least MIN_KEYS flat keys.
 * Nested objects, sentence keys, and small prefixes stay in the root file.
 *
 * Source of truth: the root files as committed at `SOURCE_REF` (default `HEAD`), read
 * via `git show`. The working tree is never used as input, so re-running is idempotent
 * and cannot compound an earlier partial split.
 *
 * Safety:
 *  - never deletes files;
 *  - verifies in memory that the planned merged dictionary equals the source
 *    dictionary (same keys, same values, no duplicates) BEFORE writing;
 *  - selects the same prefix set for en and id.
 *
 * Usage:
 *   node scripts/i18n/split-lang-json.mjs           # write split files
 *   node scripts/i18n/split-lang-json.mjs --check   # exit 1 if files differ from plan
 */
import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

const MIN_KEYS = 40;
const LOCALES = ['en', 'id'];
const SOURCE_REF = process.env.SOURCE_REF ?? 'HEAD';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const langDir = resolve(root, 'lang');
const checkOnly = process.argv.includes('--check');

function sortObject(object) {
    return Object.fromEntries(Object.keys(object).sort().map((key) => [key, object[key]]));
}

function serialize(object) {
    return `${JSON.stringify(sortObject(object), null, 4)}\n`;
}

// Root file as committed at SOURCE_REF, never the working tree.
function readSourceRoot(locale) {
    const relPath = relative(root, join(langDir, `${locale}.json`)).split('\\').join('/');
    const text = execFileSync('git', ['show', `${SOURCE_REF}:${relPath}`], {
        cwd: root,
        encoding: 'utf8',
        maxBuffer: 64 * 1024 * 1024,
    });
    return JSON.parse(text);
}

// Prefix = text before the first dot; only for flat dotted keys with a scalar value.
function prefixOf(key, value) {
    const dot = key.indexOf('.');
    if (dot <= 0 || typeof value === 'object') {
        return null;
    }
    return key.slice(0, dot);
}

function planFor(source) {
    const counts = new Map();
    for (const [key, value] of Object.entries(source)) {
        const prefix = prefixOf(key, value);
        if (prefix !== null) {
            counts.set(prefix, (counts.get(prefix) ?? 0) + 1);
        }
    }
    const moved = new Set([...counts].filter(([, count]) => count >= MIN_KEYS).map(([prefix]) => prefix));

    const rootOut = {};
    const modules = new Map();
    for (const [key, value] of Object.entries(source)) {
        const prefix = prefixOf(key, value);
        if (prefix !== null && moved.has(prefix)) {
            if (!modules.has(prefix)) {
                modules.set(prefix, {});
            }
            modules.get(prefix)[key] = value;
        } else {
            rootOut[key] = value;
        }
    }
    return { moved, rootOut, modules };
}

// Merge a plan back together; throws on any duplicate so a bad split can never be written.
function plannedMerged(plan) {
    const merged = { ...plan.rootOut };
    for (const object of plan.modules.values()) {
        for (const [key, value] of Object.entries(object)) {
            if (Object.prototype.hasOwnProperty.call(merged, key)) {
                throw new Error(`planned duplicate key [${key}]`);
            }
            merged[key] = value;
        }
    }
    return merged;
}

function assertSameDictionary(source, planned, label) {
    const sourceKeys = Object.keys(source).sort();
    const plannedKeys = Object.keys(planned).sort();
    if (sourceKeys.length !== plannedKeys.length || sourceKeys.some((key, i) => key !== plannedKeys[i])) {
        throw new Error(`[${label}] planned key set differs from source`);
    }
    for (const key of sourceKeys) {
        if (JSON.stringify(source[key]) !== JSON.stringify(planned[key])) {
            throw new Error(`[${label}] planned value differs from source for [${key}]`);
        }
    }
}

function main() {
    const sources = Object.fromEntries(LOCALES.map((locale) => [locale, readSourceRoot(locale)]));
    const plans = Object.fromEntries(LOCALES.map((locale) => [locale, planFor(sources[locale])]));

    const prefixSets = LOCALES.map((locale) => [...plans[locale].moved].sort().join(','));
    if (prefixSets[0] !== prefixSets[1]) {
        throw new Error(`prefix selection differs between locales: ${prefixSets.join(' | ')}`);
    }

    for (const locale of LOCALES) {
        assertSameDictionary(sources[locale], plannedMerged(plans[locale]), locale);
    }

    const writes = [];
    for (const locale of LOCALES) {
        const { rootOut, modules } = plans[locale];
        writes.push([join(langDir, `${locale}.json`), serialize(rootOut)]);
        for (const [prefix, object] of modules) {
            writes.push([join(langDir, locale, `${prefix}.json`), serialize(object)]);
        }
    }

    if (checkOnly) {
        const dirty = writes.filter(([path, content]) => !existsSync(path) || readFileSync(path, 'utf8') !== content);
        if (dirty.length > 0) {
            console.error(`lang split out of date: ${dirty.length} file(s) differ from the plan.`);
            process.exit(1);
        }
        console.log('lang split is up to date.');
        return;
    }

    for (const [path, content] of writes) {
        mkdirSync(dirname(path), { recursive: true });
        writeFileSync(path, content);
    }

    for (const locale of LOCALES) {
        const counts = [...plans[locale].modules].map(([prefix, object]) => `${prefix}=${Object.keys(object).length}`);
        console.log(`${locale}: root=${Object.keys(plans[locale].rootOut).length} modules: ${counts.join(' ')}`);
    }
    console.log(`split ok (source ${SOURCE_REF}): ${[...plans.en.moved].sort().join(', ')}`);
}

main();

import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

/**
 * Guard wording for the data-migration module (Issue #1851).
 *
 * Fast, DB-free mirror of the static checks in
 * tests/Feature/DataMigration/DemoCutoverMigrationSeederTest.php:
 * - data_migration.ui.* values in lang/en + lang/id are free of placeholder
 *   words and corporate brand mentions.
 * - The user guide and demo cutover seeder are free of both.
 * - Data-migration source files are free of corporate brand mentions.
 *
 * Patterns are assembled from fragments so this guard script stays neutral if
 * it is itself scanned for banned terms.
 */

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');

const placeholderWords = [
    ['s', 'a', 'm', 'p', 'l', 'e'].join(''),
    ['d', 'u', 'm', 'm', 'y'].join(''),
    ['l', 'o', 'r', 'e', 'm'].join(''),
    ['c', 'o', 'n', 't', 'o', 'h'].join(''),
    ['t', 'e', 's', 't'].join(''),
];
const brandWord = ['g', 'm', 'e', 'd', 'i', 'a'].join('');

const placeholderSource = `\\b(?:${placeholderWords.join('|')})\\b`;
const brandSource = brandWord;

const allPatterns = [
    { source: placeholderSource, label: 'placeholder-word rule' },
    { source: brandSource, label: 'brand-neutrality rule' },
];
const brandOnlyPatterns = [
    { source: brandSource, label: 'brand-neutrality rule' },
];

const violations = [];
let scannedFiles = 0;
let scannedUiKeys = 0;

function relPath(path) {
    return relative(root, path).split('\\').join('/');
}

function scanText(file, text, patterns, location = '') {
    const rel = relPath(file);

    for (const { source, label } of patterns) {
        for (const match of text.matchAll(new RegExp(source, 'gi'))) {
            const line = text.slice(0, match.index).split('\n').length;
            const where = location ? `${rel} [${location}]` : `${rel}:${line}`;
            violations.push(`${where} matches ${label}: "${match[0]}"`);
        }
    }
}

function readRequiredFile(rel) {
    const file = resolve(root, rel);

    if (!existsSync(file) || !statSync(file).isFile()) {
        violations.push(`${rel}: file is missing`);
        return null;
    }

    scannedFiles += 1;
    return { file, text: readFileSync(file, 'utf8') };
}

function scanUiLocale(locale) {
    const rel = `lang/${locale}/data_migration.json`;
    const file = resolve(root, rel);

    if (!existsSync(file) || !statSync(file).isFile()) {
        violations.push(`${rel}: file is missing`);
        return;
    }

    let entries;

    try {
        entries = JSON.parse(readFileSync(file, 'utf8'));
    } catch (error) {
        violations.push(`${rel}: invalid JSON (${error.message})`);
        return;
    }

    if (
        entries === null ||
        typeof entries !== 'object' ||
        Array.isArray(entries)
    ) {
        violations.push(`${rel}: expected a JSON object`);
        return;
    }

    scannedFiles += 1;

    for (const [key, value] of Object.entries(entries)) {
        if (!key.startsWith('data_migration.ui.')) {
            continue;
        }

        scannedUiKeys += 1;
        const text = typeof value === 'string' ? value : JSON.stringify(value);
        scanText(file, text, allPatterns, key);
    }
}

function listFiles(dir) {
    return readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
        const path = join(dir, entry.name);

        if (entry.isDirectory()) {
            return listFiles(path);
        }

        return entry.isFile() ? [path] : [];
    });
}

for (const locale of ['en', 'id']) {
    scanUiLocale(locale);
}

for (const rel of [
    'docs/user-guide-data-migration.md',
    'database/seeders/DemoCutoverMigrationSeeder.php',
]) {
    const entry = readRequiredFile(rel);

    if (entry) {
        scanText(entry.file, entry.text, allPatterns);
    }
}

const sourceFiles = [];

for (const relDir of [
    'resources/js/components/data-migration',
    'resources/js/pages/settings/data-migration',
]) {
    const dir = resolve(root, relDir);

    if (!existsSync(dir) || !statSync(dir).isDirectory()) {
        violations.push(`${relDir}/: directory is missing`);
        continue;
    }

    const files = listFiles(dir);

    if (files.length === 0) {
        violations.push(`${relDir}/: no source files found`);
    }

    sourceFiles.push(...files);
}

for (const rel of [
    'resources/js/hooks/useDataMigration.ts',
    'resources/js/types/data-migration.ts',
    'resources/js/route-modules/modules/data-migration.tsx',
    'database/seeders/menus/data-migration.php',
]) {
    const file = resolve(root, rel);

    if (!existsSync(file) || !statSync(file).isFile()) {
        violations.push(`${rel}: file is missing`);
        continue;
    }

    sourceFiles.push(file);
}

if (sourceFiles.length === 0) {
    violations.push('No data-migration source files found to scan.');
}

for (const file of sourceFiles.sort()) {
    scannedFiles += 1;
    scanText(file, readFileSync(file, 'utf8'), brandOnlyPatterns);
}

if (violations.length > 0) {
    console.error(
        `Data-migration wording guard failed (${violations.length} violation(s)):\n`,
    );
    for (const violation of violations) {
        console.error(`  - ${violation}`);
    }
    process.exit(1);
}

console.log(
    `Data-migration wording guard passed: ${scannedFiles} file(s), ${scannedUiKeys} UI key(s), 0 violations.`,
);

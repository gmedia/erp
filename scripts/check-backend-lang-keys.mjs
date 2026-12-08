import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

/**
 * Guard i18n backend (Issue #387): __('a.b') di app/ dibaca Laravel sebagai kunci
 * DATAR dari lang/{locale}.json. Kunci bertitik yang hanya ada sebagai objek
 * bersarang (mis. "supplier_return": { ... }) tidak ditemukan, lalu pesan tampil
 * sebagai kunci mentah. Setiap kunci yang dipanggil wajib ada datar di en dan id.
 */

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const appDir = resolve(root, 'app');
const locales = ['en', 'id'];

// Pola __('kunci.bertitik') dengan kutip tunggal atau ganda.
const callPattern = /\b__\(\s*(['"])([a-z][a-z0-9_]*(?:\.[a-z0-9_]+)+)\1/g;

function walk(dir) {
    return readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
        const path = join(dir, entry.name);
        if (entry.isDirectory()) {
            return walk(path);
        }
        return entry.name.endsWith('.php') ? [path] : [];
    });
}

function readJson(path) {
    return JSON.parse(readFileSync(path, 'utf8'));
}

function isPlainObject(value) {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

// Sama dengan array_replace_recursive: objek digabung, nilai lain ditimpa.
function deepMerge(target, source) {
    for (const [key, value] of Object.entries(source)) {
        target[key] =
            isPlainObject(value) && isPlainObject(target[key]) ? deepMerge(target[key], value) : value;
    }
    return target;
}

// lang/{locale}.json lalu setiap lang/{locale}/*.json (alfabetis), seperti LocaleCatalog.
function loadJson(locale) {
    const moduleDir = resolve(root, 'lang', locale);
    const moduleFiles = existsSync(moduleDir)
        ? readdirSync(moduleDir, { withFileTypes: true })
              .filter(
                  (entry) =>
                      entry.isFile() &&
                      !entry.name.startsWith('.') &&
                      entry.name.endsWith('.json'),
              )
              .map((entry) => entry.name)
              .sort()
        : [];

    return moduleFiles.reduce(
        (catalog, file) => deepMerge(catalog, readJson(join(moduleDir, file))),
        readJson(resolve(root, 'lang', `${locale}.json`)),
    );
}

const translations = Object.fromEntries(locales.map((locale) => [locale, loadJson(locale)]));

// Grup terjemahan bawaan framework boleh tidak ada di JSON aplikasi.
const frameworkGroups = new Set(['auth', 'pagination', 'passwords', 'validation']);

function isMissing(data, key) {
    return !(key in data) && !(frameworkGroups.has(key.split('.')[0]) && typeof data[key.split('.')[0]] !== 'object');
}

const violations = [];
const seen = new Set();

for (const file of walk(appDir)) {
    const rel = relative(root, file).split('\\').join('/');
    const source = readFileSync(file, 'utf8');

    for (const match of source.matchAll(callPattern)) {
        const key = match[2];
        const line = source.slice(0, match.index).split('\n').length;

        for (const locale of locales) {
            if (isMissing(translations[locale], key)) {
                violations.push(`${rel}:${line}  '${key}' tidak ada sebagai kunci datar di lang/${locale}.json`);
            }
        }
        seen.add(key);
    }
}

if (violations.length > 0) {
    console.error(`Found ${violations.length} missing flat backend translation key(s):\n`);
    console.error(violations.map((v) => `  ${v}`).join('\n'));
    console.error(
        '\nTambahkan kunci datar (mis. "supplier_return.items_locked") di lang/en.json atau lang/en/*.json DAN lang/id.json atau lang/id/*.json.',
    );
    process.exit(1);
}

console.log(
    `Backend lang key check passed: ${seen.size} dotted key(s) found in app/, all flat in ${locales.join(' + ')}.`,
);

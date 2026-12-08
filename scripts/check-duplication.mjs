import { execFileSync } from 'node:child_process';
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { dirname, extname, join, relative, resolve } from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

/**
 * Guard duplikasi lokal (shift-left SonarCloud, #1128): mendeteksi blok kode
 * duplikat pada berkas non-test yang berubah SEBELUM push, dengan ambang yang
 * sama dengan Quality Gate SonarCloud (new code duplication <= 3%).
 *
 * Cara kerja:
 *   1. Ambil berkas berubah (diff terhadap --base, perubahan working tree, dan
 *      berkas untracked) atau pakai --files.
 *   2. Normalisasi tiap berkas: buang komentar, import/use, baris kosong, dan baris
 *      pendek (< 12 karakter / hanya tanda kurung).
 *   3. Cari blok >= 10 baris bermakna berturut-turut yang identik, baik di dalam
 *      satu berkas maupun antar berkas yang berubah + berkas saudara dalam
 *      direktori yang sama.
 *   4. Persentase = baris bermakna terduplikasi di berkas berubah / total baris
 *      bermakna berkas berubah. Gagal (exit 1) bila lebih dari --max (default 3.0).
 *
 * Pemakaian:
 *   npm run check:duplication
 *   npm run check:duplication -- --base origin/main --max 3.0
 *   npm run check:duplication -- --files path/a.tsx path/b.tsx
 *
 * Tanpa dependensi; hanya Node.js + git.
 */

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');

const MIN_BLOCK_LINES = 10;
const MIN_LINE_LENGTH = 12;
const MAX_REPORTED_BLOCKS = 20;
const DEFAULT_MAX_PERCENT = 3.0;

const includePattern = /^(resources\/js\/.+\.(ts|tsx)|app\/.+\.php)$/;
const excludePatterns = [
    /\.(test|spec)\.[^/]+$/,
    /^tests\//,
    /^database\/factories\//,
    /^database\/seeders\//,
    /^resources\/js\/components\/ui\//,
];

function parseArgs(argv) {
    const options = { base: null, max: DEFAULT_MAX_PERCENT, files: null };
    let rawMax = null;
    for (let i = 0; i < argv.length; i += 1) {
        const arg = argv[i];
        if (arg === '--base') {
            options.base = argv[(i += 1)];
        } else if (arg === '--max') {
            rawMax = argv[(i += 1)];
        } else if (arg === '--files') {
            options.files = [];
            while (i + 1 < argv.length && !argv[i + 1].startsWith('--')) {
                options.files.push(argv[(i += 1)]);
            }
        } else {
            console.error(`Argumen tidak dikenal: ${arg}`);
            console.error('Pemakaian: node scripts/check-duplication.mjs [--base <ref>] [--max <persen>] [--files <berkas...>]');
            process.exit(2);
        }
    }
    if (options.base === undefined || (options.base !== null && options.base === '')) {
        console.error('Nilai --base tidak boleh kosong.');
        process.exit(2);
    }
    if (rawMax !== null) {
        if (rawMax === undefined || rawMax.trim() === '') {
            console.error('Nilai --max tidak boleh kosong.');
            process.exit(2);
        }
        const parsed = Number(rawMax);
        if (!Number.isFinite(parsed) || parsed < 0) {
            console.error('Nilai --max harus berupa angka >= 0.');
            process.exit(2);
        }
        options.max = parsed;
    }
    return options;
}

function git(args) {
    return execFileSync('git', args, { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] });
}

function refExists(ref) {
    try {
        git(['rev-parse', '--verify', '--quiet', `${ref}^{commit}`]);
        return true;
    } catch {
        return false;
    }
}

function resolveBase(requested) {
    if (requested) {
        if (!refExists(requested)) {
            console.error(`Ref base '${requested}' tidak ditemukan. Jalankan: git fetch origin main`);
            process.exit(2);
        }
        return requested;
    }
    if (refExists('origin/main')) {
        return 'origin/main';
    }
    if (refExists('HEAD~1')) {
        return 'HEAD~1';
    }
    console.error('Tidak ada base pembanding (origin/main maupun HEAD~1). Gunakan --base atau --files.');
    process.exit(2);
}

function lines(output) {
    return output.split('\n').map((line) => line.trim()).filter(Boolean);
}

function changedFilesFromGit(base) {
    let diffOutput;
    try {
        diffOutput = git(['diff', '--name-only', '--diff-filter=ACMR', `${base}...HEAD`]);
    } catch {
        try {
            diffOutput = git(['diff', '--name-only', '--diff-filter=ACMR', `${base}..HEAD`]);
        } catch {
            console.error(`Gagal menjalankan git diff terhadap base '${base}'. Pastikan riwayat git cukup atau gunakan --files.`);
            process.exit(2);
        }
    }
    const committed = lines(diffOutput);
    const working = lines(git(['diff', '--name-only', '--diff-filter=ACMR', 'HEAD']));
    const untracked = lines(git(['ls-files', '--others', '--exclude-standard']));
    return [...new Set([...committed, ...working, ...untracked])];
}

function toRepoPath(file) {
    return relative(root, resolve(root, file)).split('\\').join('/');
}

function isScannable(rel) {
    return includePattern.test(rel) && !excludePatterns.some((pattern) => pattern.test(rel));
}

/**
 * Buang komentar (// , /* *\/, dan # untuk PHP) dengan menghormati string satu baris.
 * Mengembalikan teks per baris asli (komentar diganti kosong) agar nomor baris tetap.
 */
function stripComments(source, isPhp) {
    let inBlock = false;
    return source.split('\n').map((rawLine) => {
        let out = '';
        let quote = null;
        for (let i = 0; i < rawLine.length; i += 1) {
            const ch = rawLine[i];
            const next = rawLine[i + 1];
            if (inBlock) {
                if (ch === '*' && next === '/') {
                    inBlock = false;
                    i += 1;
                }
                continue;
            }
            if (quote) {
                out += ch;
                if (ch === '\\') {
                    out += next ?? '';
                    i += 1;
                } else if (ch === quote) {
                    quote = null;
                }
                continue;
            }
            if (ch === '\'' || ch === '"' || ch === '`') {
                quote = ch;
                out += ch;
            } else if (ch === '/' && next === '/') {
                break;
            } else if (ch === '/' && next === '*') {
                inBlock = true;
                i += 1;
            } else if (isPhp && ch === '#' && next !== '[') {
                break;
            } else {
                out += ch;
            }
        }
        return out;
    });
}

const skippedLinePatterns = [
    /^import\b/,
    /^export\s+(\*|\{[^}]*\})\s+from\b/,
    /^use\s+[\w\\]/,
    /^namespace\s/,
    /^<\?php/,
    /^declare\(/,
];

/** Baris bermakna: { line (1-based), text (ternormalisasi) }. */
function meaningfulLines(source, isPhp) {
    const result = [];
    stripComments(source, isPhp).forEach((text, index) => {
        const normalized = text.replace(/\s+/g, ' ').trim();
        if (normalized.length < MIN_LINE_LENGTH) {
            return;
        }
        if (/^[\s{}()[\];,.]*$/.test(normalized)) {
            return;
        }
        if (skippedLinePatterns.some((pattern) => pattern.test(normalized))) {
            return;
        }
        result.push({ line: index + 1, text: normalized });
    });
    return result;
}

function siblingFiles(changed) {
    const siblings = new Set();
    for (const rel of changed) {
        const dir = dirname(rel);
        const ext = extname(rel);
        for (const entry of readdirSync(join(root, dir), { withFileTypes: true })) {
            if (!entry.isFile() || extname(entry.name) !== ext) {
                continue;
            }
            const siblingRel = `${dir}/${entry.name}`;
            if (!changed.includes(siblingRel) && isScannable(siblingRel)) {
                siblings.add(siblingRel);
            }
        }
    }
    return [...siblings];
}

function loadFile(rel, changed) {
    const lineList = meaningfulLines(readFileSync(join(root, rel), 'utf8'), rel.endsWith('.php'));
    return { rel, changed, lines: lineList };
}

function analyze(entries) {
    // hash jendela 10 baris bermakna -> daftar posisi { file index, offset }
    const windows = new Map();
    entries.forEach((entry, fileIndex) => {
        for (let offset = 0; offset + MIN_BLOCK_LINES <= entry.lines.length; offset += 1) {
            const key = entry.lines.slice(offset, offset + MIN_BLOCK_LINES).map((l) => l.text).join('\n');
            if (!windows.has(key)) {
                windows.set(key, []);
            }
            windows.get(key).push({ fileIndex, offset });
        }
    });

    const duplicated = entries.map(() => new Set());
    const pairRuns = new Map();

    for (const positions of windows.values()) {
        if (positions.length < 2) {
            continue;
        }
        for (const a of positions) {
            if (!entries[a.fileIndex].changed) {
                continue;
            }
            for (const b of positions) {
                if (a === b) {
                    continue;
                }
                // Jendela saling tumpang tindih dalam satu berkas bukan duplikasi.
                if (a.fileIndex === b.fileIndex && Math.abs(a.offset - b.offset) < MIN_BLOCK_LINES) {
                    continue;
                }
                for (let k = 0; k < MIN_BLOCK_LINES; k += 1) {
                    duplicated[a.fileIndex].add(a.offset + k);
                }
                // Laporkan sekali bila kedua sisi berkas berubah.
                const bothChanged = entries[b.fileIndex].changed;
                if (bothChanged && (b.fileIndex < a.fileIndex || (b.fileIndex === a.fileIndex && b.offset < a.offset))) {
                    continue;
                }
                const runKey = `${a.fileIndex}|${b.fileIndex}|${a.offset - b.offset}`;
                if (!pairRuns.has(runKey)) {
                    pairRuns.set(runKey, []);
                }
                pairRuns.get(runKey).push({ aOffset: a.offset, bOffset: b.offset });
            }
        }
    }

    const blocks = [];
    for (const [runKey, items] of pairRuns) {
        const [aIndex, bIndex] = runKey.split('|').map(Number);
        const sorted = items.sort((x, y) => x.aOffset - y.aOffset);
        let start = sorted[0];
        let prev = sorted[0];
        const flush = () => {
            const aLines = entries[aIndex].lines;
            const bLines = entries[bIndex].lines;
            const length = prev.aOffset - start.aOffset + MIN_BLOCK_LINES;
            blocks.push({
                length,
                a: `${entries[aIndex].rel}:${aLines[start.aOffset].line}-${aLines[start.aOffset + length - 1].line}`,
                b: `${entries[bIndex].rel}:${bLines[start.bOffset].line}-${bLines[start.bOffset + length - 1].line}`,
            });
        };
        for (const item of sorted.slice(1)) {
            if (item.aOffset === prev.aOffset + 1) {
                prev = item;
            } else {
                flush();
                start = item;
                prev = item;
            }
        }
        flush();
    }
    blocks.sort((x, y) => y.length - x.length);

    const changedEntries = entries.filter((entry) => entry.changed);
    const totalLines = changedEntries.reduce((sum, entry) => sum + entry.lines.length, 0);
    const duplicatedLines = entries.reduce(
        (sum, entry, index) => sum + (entry.changed ? duplicated[index].size : 0),
        0,
    );

    return { blocks, totalLines, duplicatedLines };
}

const options = parseArgs(process.argv.slice(2));

let changedRel;
if (options.files) {
    changedRel = [...new Set(options.files.map(toRepoPath))]
        .filter((rel) => existsSync(join(root, rel)));
    // --files dipakai apa adanya (tanpa filter direktori) agar bisa diuji mandiri
    // dengan berkas sementara; hanya ekstensi kode yang relevan.
    changedRel = changedRel.filter((rel) => /\.(ts|tsx|php)$/.test(rel));
} else {
    changedRel = changedFilesFromGit(resolveBase(options.base)).filter(isScannable).filter((rel) => existsSync(join(root, rel)));
}

if (changedRel.length === 0) {
    console.log('Duplication check passed: tidak ada berkas kode non-test yang berubah.');
    process.exit(0);
}

const entries = [
    ...changedRel.map((rel) => loadFile(rel, true)),
    ...(options.files ? [] : siblingFiles(changedRel).map((rel) => loadFile(rel, false))),
];

const { blocks, totalLines, duplicatedLines } = analyze(entries);
const percent = totalLines === 0 ? 0 : (duplicatedLines / totalLines) * 100;
const summary = `${duplicatedLines}/${totalLines} baris bermakna terduplikasi (${percent.toFixed(1)}%) pada ${changedRel.length} berkas berubah, ambang ${options.max.toFixed(1)}%`;

if (percent > options.max) {
    console.error(`Duplication check failed: ${summary}\n`);
    console.error(
        blocks
            .slice(0, MAX_REPORTED_BLOCKS)
            .map((block) => `  ${block.a} <-> ${block.b}  (${block.length} baris)`)
            .join('\n'),
    );
    if (blocks.length > MAX_REPORTED_BLOCKS) {
        console.error(`  ... dan ${blocks.length - MAX_REPORTED_BLOCKS} blok lain`);
    }
    console.error(
        '\nEkstrak blok berulang ke helper/komponen bersama yang sudah ada (mis. resources/js/utils/columns.tsx, utils/mobile-card-meta.tsx, trait/Action backend).',
    );
    process.exit(1);
}

console.log(`Duplication check passed: ${summary}.`);

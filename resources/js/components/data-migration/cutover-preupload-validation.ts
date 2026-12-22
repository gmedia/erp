/**
 * Validasi klien sebelum unggah spreadsheet cutover (Issue #1889).
 * Modul murni tanpa dependensi framework agar mudah diuji dengan `node:test`.
 */

export const CUTOVER_ALLOWED_EXTENSIONS = ['csv', 'xlsx', 'txt'] as const;

export type CutoverFileIssueCode =
    'empty_file' | 'legacy_xls' | 'unsupported_extension';
export type CsvDelimiter = ',' | ';' | '\t';

export interface CutoverFileValidation {
    valid: boolean;
    code: CutoverFileIssueCode | null;
    extension: string;
}

export interface ParsedCsvHeader {
    delimiter: CsvDelimiter;
    headers: string[];
    normalizedHeaders: string[];
}

export interface CsvHeaderInspection {
    missingRequired: string[];
    missingHeaders: string[];
    unknownHeaders: string[];
    hasWarnings: boolean;
}

const CSV_DELIMITERS: readonly CsvDelimiter[] = [',', ';', '\t'];
const stripBom = (value: string): string => value.replace(/^\uFEFF/, '');

export function cutoverFileExtension(fileName: string): string {
    const baseName = fileName.split(/[\\/]/).pop() ?? '';
    const dotIndex = baseName.lastIndexOf('.');

    return dotIndex < 0 || dotIndex === baseName.length - 1
        ? ''
        : baseName
              .slice(dotIndex + 1)
              .trim()
              .toLowerCase();
}

export function validateCutoverFileMeta(file: {
    name: string;
    size: number;
}): CutoverFileValidation {
    const extension = cutoverFileExtension(file.name);

    if (file.size <= 0) {
        return { valid: false, code: 'empty_file', extension };
    }

    if (extension === 'xls') {
        return { valid: false, code: 'legacy_xls', extension };
    }

    if (
        !(CUTOVER_ALLOWED_EXTENSIONS as readonly string[]).includes(extension)
    ) {
        return { valid: false, code: 'unsupported_extension', extension };
    }

    return { valid: true, code: null, extension };
}

function parseDelimitedLine(line: string, delimiter: CsvDelimiter): string[] {
    const cells: string[] = [];
    let current = '';
    let inQuotes = false;

    for (let index = 0; index < line.length; index++) {
        const char = line.charAt(index);

        if (inQuotes) {
            if (char === '"') {
                if (line.charAt(index + 1) === '"') {
                    current += '"';
                    index++;
                } else {
                    inQuotes = false;
                }
            } else {
                current += char;
            }
        } else if (char === '"' && current.trim() === '') {
            current = '';
            inQuotes = true;
        } else if (char === delimiter) {
            cells.push(current);
            current = '';
        } else {
            current += char;
        }
    }

    cells.push(current);

    return cells;
}

function countDelimitersOutsideQuotes(
    line: string,
    delimiter: CsvDelimiter,
): number {
    let count = 0;
    let inQuotes = false;

    for (let index = 0; index < line.length; index++) {
        const char = line.charAt(index);

        if (char === '"') {
            if (inQuotes && line.charAt(index + 1) === '"') {
                index++;
            } else {
                inQuotes = !inQuotes;
            }
        } else if (!inQuotes && char === delimiter) {
            count++;
        }
    }

    return count;
}

function detectDelimiter(line: string): CsvDelimiter {
    let best: CsvDelimiter = ',';
    let bestCount = -1;

    for (const delimiter of CSV_DELIMITERS) {
        const count = countDelimitersOutsideQuotes(line, delimiter);

        if (count > bestCount) {
            best = delimiter;
            bestCount = count;
        }
    }

    return best;
}

export function parseCsvHeaderLine(text: string): ParsedCsvHeader {
    const line =
        text
            .replace(/^\uFEFF/, '')
            .split(/\r\n|\n|\r/)
            .find((candidate) => candidate.trim() !== '') ?? null;

    if (line === null) {
        return { delimiter: ',', headers: [], normalizedHeaders: [] };
    }

    const delimiter = detectDelimiter(line);
    const headers = parseDelimitedLine(line, delimiter).map((cell) =>
        stripBom(cell).trim(),
    );

    return {
        delimiter,
        headers,
        normalizedHeaders: headers.map((header) => header.toLowerCase()),
    };
}

function cleanHeaders(items: string[]): string[] {
    const seen = new Set<string>();
    const result: string[] = [];

    for (const item of items) {
        const display = stripBom(item).trim();
        const key = display.toLowerCase();

        if (key !== '' && !seen.has(key)) {
            seen.add(key);
            result.push(display);
        }
    }

    return result;
}

export function inspectCsvHeaders(
    rawHeaders: string[],
    expectedHeaders: string[],
    requiredHeaders: string[] = [],
): CsvHeaderInspection {
    const fileHeaders = cleanHeaders(rawHeaders);
    const present = new Set(fileHeaders.map((header) => header.toLowerCase()));
    const expected = cleanHeaders(expectedHeaders);
    const expectedSet = new Set(expected.map((header) => header.toLowerCase()));
    const missingHeaders = expected.filter(
        (header) => !present.has(header.toLowerCase()),
    );
    const missingRequired = cleanHeaders(requiredHeaders).filter(
        (header) => !present.has(header.toLowerCase()),
    );
    const unknownHeaders = fileHeaders.filter(
        (header) => !expectedSet.has(header.toLowerCase()),
    );

    return {
        missingRequired,
        missingHeaders,
        unknownHeaders,
        hasWarnings:
            missingRequired.length > 0 ||
            missingHeaders.length > 0 ||
            unknownHeaders.length > 0,
    };
}

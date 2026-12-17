/**
 * Parser barcode GS1-128 (T7C-PR3, #1583) yang identik dengan
 * `App\Services\Wms\Gs1BarcodeParser` (PHP).
 *
 * Mendukung prefix symbology `]C1`, pemisah FNC1 `\u001d`, format HRI
 * ber-tanda kurung, validasi check digit Mod-10 GTIN-14/EAN-13, tanggal
 * `YYMMDD`/`YYMM00` dengan aturan kabisat, serta AI `(10)` lot, `(21)` serial,
 * dan `(30)`/`(37)` kuantitas bulat.
 */

export const GS1_MAX_LENGTH = 255;
export const GS1_GROUP_SEPARATOR = '\u001d';

export type Gs1Element = {
    ai: string;
    value: string;
};

export type Gs1ParseResult = {
    valid: boolean;
    error: string | null;
    format: 'raw' | 'hri' | null;
    symbology: string | null;
    gtin: string | null;
    gtin_13: string | null;
    sscc: string | null;
    lot_number: string | null;
    serial_number: string | null;
    expiry_date: string | null;
    best_before_date: string | null;
    production_date: string | null;
    quantity: number | null;
    quantity_ai: string | null;
    trade_item_count: number | null;
    elements: Gs1Element[];
};

const FIXED_LENGTHS: Record<string, number> = {
    '00': 18,
    '01': 14,
    '02': 14,
    '11': 6,
    '12': 6,
    '13': 6,
    '15': 6,
    '17': 6,
    '20': 2,
};

const VARIABLE_LENGTHS: Record<string, number> = {
    '10': 20,
    '21': 20,
    '30': 8,
    '37': 8,
    '90': 30,
};

type AiRule = { type: 'fixed' | 'variable'; length: number };

function emptyResult(): Gs1ParseResult {
    return {
        valid: false,
        error: null,
        format: null,
        symbology: null,
        gtin: null,
        gtin_13: null,
        sscc: null,
        lot_number: null,
        serial_number: null,
        expiry_date: null,
        best_before_date: null,
        production_date: null,
        quantity: null,
        quantity_ai: null,
        trade_item_count: null,
        elements: [],
    };
}

function failed(result: Gs1ParseResult, error: string): Gs1ParseResult {
    return { ...result, valid: false, error };
}

function aiRule(ai: string): AiRule | null {
    const fixed = FIXED_LENGTHS[ai];

    if (fixed !== undefined) {
        return { type: 'fixed', length: fixed };
    }

    const variable = VARIABLE_LENGTHS[ai];

    if (variable !== undefined) {
        return { type: 'variable', length: variable };
    }

    if (/^9[1-9]$/.test(ai)) {
        return { type: 'variable', length: 90 };
    }

    return null;
}

export function isValidGs1CheckDigit(digits: string): boolean {
    if (!/^\d{2,}$/.test(digits)) {
        return false;
    }

    const body = digits.slice(0, -1);
    const expected = Number(digits.slice(-1));
    let sum = 0;
    let weight = 3;

    for (let i = body.length - 1; i >= 0; i--) {
        sum += Number(body[i]) * weight;
        weight = weight === 3 ? 1 : 3;
    }

    return (10 - (sum % 10)) % 10 === expected;
}

export function normalizeGtin14(code: string): string | null {
    const trimmed = code.trim();

    if (/^\d{14}$/.test(trimmed)) {
        return isValidGs1CheckDigit(trimmed) ? trimmed : null;
    }

    if (/^\d{13}$/.test(trimmed)) {
        const gtin = `0${trimmed}`;

        return isValidGs1CheckDigit(gtin) ? gtin : null;
    }

    return null;
}

export function parseGs1Date(value: string): string | null {
    if (!/^\d{6}$/.test(value)) {
        return null;
    }

    const yearPart = Number(value.slice(0, 2));
    const month = Number(value.slice(2, 4));
    let day = Number(value.slice(4, 6));

    if (month < 1 || month > 12) {
        return null;
    }

    const year = yearPart >= 50 ? 1900 + yearPart : 2000 + yearPart;
    const leap = (year % 4 === 0 && year % 100 !== 0) || year % 400 === 0;
    const daysInMonth =
        [31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31][
            month - 1
        ] ?? 0;

    if (day === 0) {
        day = daysInMonth;
    } else if (day < 1 || day > daysInMonth) {
        return null;
    }

    return `${String(year).padStart(4, '0')}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
}

function parseHri(body: string): Gs1Element[] | string {
    const normalized = body.split(GS1_GROUP_SEPARATOR).join('');
    const length = normalized.length;
    let offset = 0;
    const elements: Gs1Element[] = [];

    while (offset < length) {
        if (normalized[offset] !== '(') {
            return 'malformed_hri';
        }

        const close = normalized.indexOf(')', offset + 1);

        if (close === -1) {
            return 'malformed_hri';
        }

        const ai = normalized.slice(offset + 1, close);

        if (!/^\d{2,4}$/.test(ai)) {
            return 'malformed_hri';
        }

        const rule = aiRule(ai);

        if (rule === null) {
            return 'invalid_ai';
        }

        const valueStart = close + 1;
        const next = normalized.indexOf('(', valueStart);
        const value =
            next === -1
                ? normalized.slice(valueStart)
                : normalized.slice(valueStart, next);

        if (rule.type === 'fixed' && value.length !== rule.length) {
            return 'invalid_length';
        }

        if (
            rule.type === 'variable' &&
            (value.length === 0 || value.length > rule.length)
        ) {
            return value.length === 0 ? 'missing_value' : 'invalid_length';
        }

        elements.push({ ai, value });
        offset = next === -1 ? length : next;
    }

    return elements;
}

function parseRaw(body: string): Gs1Element[] | string {
    const length = body.length;
    let offset = 0;
    const elements: Gs1Element[] = [];
    let first = true;

    while (offset < length) {
        if (body[offset] === GS1_GROUP_SEPARATOR) {
            offset++;

            continue;
        }

        if (offset + 2 > length) {
            return first ? 'not_gs1' : 'invalid_ai';
        }

        const ai = body.slice(offset, offset + 2);

        if (!/^\d{2}$/.test(ai)) {
            return first ? 'not_gs1' : 'invalid_ai';
        }

        const rule = aiRule(ai);

        if (rule === null) {
            return first ? 'not_gs1' : 'invalid_ai';
        }

        first = false;
        const valueStart = offset + 2;
        let value: string;

        if (rule.type === 'fixed') {
            if (valueStart + rule.length > length) {
                return 'invalid_length';
            }

            value = body.slice(valueStart, valueStart + rule.length);
            offset = valueStart + rule.length;
        } else {
            const separator = body.indexOf(GS1_GROUP_SEPARATOR, valueStart);

            if (separator === -1) {
                value = body.slice(valueStart);
                offset = length;
            } else {
                value = body.slice(valueStart, separator);
                offset = separator;
            }
        }

        elements.push({ ai, value });
    }

    return elements;
}

type ParsedFields = Pick<
    Gs1ParseResult,
    | 'gtin'
    | 'gtin_13'
    | 'sscc'
    | 'lot_number'
    | 'serial_number'
    | 'expiry_date'
    | 'best_before_date'
    | 'production_date'
    | 'quantity'
    | 'quantity_ai'
    | 'trade_item_count'
>;

function extractFields(elements: Gs1Element[]): ParsedFields | string {
    const fields: ParsedFields = {
        gtin: null,
        gtin_13: null,
        sscc: null,
        lot_number: null,
        serial_number: null,
        expiry_date: null,
        best_before_date: null,
        production_date: null,
        quantity: null,
        quantity_ai: null,
        trade_item_count: null,
    };
    const seen = new Set<string>();

    for (const element of elements) {
        const { ai, value } = element;

        if (seen.has(ai)) {
            return 'duplicate_ai';
        }

        seen.add(ai);

        switch (ai) {
            case '00':
                if (!/^\d{18}$/.test(value)) {
                    return 'invalid_length';
                }

                if (!isValidGs1CheckDigit(value)) {
                    return 'invalid_sscc_check_digit';
                }

                fields.sscc = value;

                break;

            case '01':
            case '02':
                if (!/^\d{14}$/.test(value)) {
                    return 'invalid_length';
                }

                if (!isValidGs1CheckDigit(value)) {
                    return 'invalid_gtin_check_digit';
                }

                if (ai === '01') {
                    fields.gtin = value;
                    fields.gtin_13 = value.startsWith('0')
                        ? value.slice(1)
                        : null;
                }

                break;

            case '10':
            case '21':
                if (value === '') {
                    return 'missing_value';
                }

                if (value.length > 20) {
                    return 'invalid_length';
                }

                if (ai === '10') {
                    fields.lot_number = value;
                } else {
                    fields.serial_number = value;
                }

                break;

            case '11':
            case '12':
            case '13':
            case '15':
            case '17': {
                const date = parseGs1Date(value);

                if (date === null) {
                    return 'invalid_date';
                }

                if (ai === '11') {
                    fields.production_date = date;
                } else if (ai === '15') {
                    fields.best_before_date = date;
                } else if (ai === '17') {
                    fields.expiry_date = date;
                }

                break;
            }

            case '20':
                if (!/^\d{2}$/.test(value)) {
                    return 'invalid_format';
                }

                break;

            case '30':
            case '37': {
                if (value === '') {
                    return 'missing_value';
                }

                if (!/^\d+$/.test(value)) {
                    return 'invalid_quantity';
                }

                if (value.length > 8) {
                    return 'invalid_length';
                }

                const quantity = Number(value);

                if (ai === '30') {
                    fields.quantity = quantity;
                    fields.quantity_ai = '30';
                } else {
                    fields.trade_item_count = quantity;

                    if (fields.quantity === null) {
                        fields.quantity = quantity;
                        fields.quantity_ai = '37';
                    }
                }

                break;
            }

            default:
                if (/^9[0-9]$/.test(ai)) {
                    const rule = aiRule(ai);

                    if (rule === null) {
                        return 'invalid_ai';
                    }

                    if (value === '') {
                        return 'missing_value';
                    }

                    if (value.length > rule.length) {
                        return 'invalid_length';
                    }
                } else {
                    return 'invalid_ai';
                }
        }
    }

    return fields;
}

function hasInvalidCharacter(value: string): boolean {
    for (let i = 0; i < value.length; i++) {
        const code = value.charCodeAt(i);

        if (code === 0x1d) {
            continue;
        }

        if (code < 0x20 || code > 0x7e) {
            return true;
        }
    }

    return false;
}

export function parseGs1Barcode(input: string): Gs1ParseResult {
    let result = emptyResult();

    if (input === '') {
        return failed(result, 'empty');
    }

    if (input.length > GS1_MAX_LENGTH) {
        return failed(result, 'too_long');
    }

    let body = input;

    if (body.startsWith(']C1')) {
        result.symbology = ']C1';
        body = body.slice(3);
    } else if (body.startsWith(']C')) {
        return failed(result, 'unsupported_symbology');
    }

    if (body === '') {
        return failed(result, 'empty');
    }

    if (hasInvalidCharacter(body)) {
        return failed(result, 'invalid_character');
    }

    const isHri = body.startsWith('(');
    result.format = isHri ? 'hri' : 'raw';

    const elements = isHri ? parseHri(body) : parseRaw(body);

    if (typeof elements === 'string') {
        return failed(result, elements);
    }

    if (elements.length === 0) {
        return failed(result, 'empty');
    }

    result.elements = elements;
    const fields = extractFields(elements);

    if (typeof fields === 'string') {
        return failed(result, fields);
    }

    result = { ...result, ...fields, valid: true };

    return result;
}

export function tryParseGs1Barcode(input: string): Gs1ParseResult | null {
    const result = parseGs1Barcode(input);

    return result.valid ? result : null;
}

export function isValidGs1Barcode(input: string): boolean {
    return parseGs1Barcode(input).valid;
}

export const parse = parseGs1Barcode;
export const parseGS1Barcode = parseGs1Barcode;
export const tryParse = tryParseGs1Barcode;
export const isValid = isValidGs1Barcode;

export default parseGs1Barcode;

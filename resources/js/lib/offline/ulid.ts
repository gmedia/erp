/**
 * Pembuat ULID klien (26 karakter, Crockford base32) untuk `Idempotency-Key` dan
 * `clientMutationId` (T5C2-PR1, #1368). Tanpa dependensi: 48-bit waktu + 80-bit acak via Web Crypto.
 *
 * Format kompatibel dengan `Str::isUlid()` di backend. Urutan leksikografis mengikuti waktu.
 */

const ENCODING = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

function encodeTime(time: number): string {
    let remaining = time;
    let output = '';
    for (let i = 0; i < 10; i++) {
        output = ENCODING[remaining % 32] + output;
        remaining = Math.floor(remaining / 32);
    }

    return output;
}

function encodeRandom(bytes: Uint8Array): string {
    // 16 karakter x 5 bit = 80 bit; ambil dari 10 byte acak.
    let bits = 0;
    let bitCount = 0;
    let output = '';
    for (const byte of bytes) {
        bits = (bits << 8) | byte;
        bitCount += 8;
        while (bitCount >= 5) {
            output += ENCODING[(bits >>> (bitCount - 5)) & 31];
            bitCount -= 5;
        }
    }

    return output.slice(0, 16);
}

export function ulid(now: number = Date.now()): string {
    const random = new Uint8Array(new ArrayBuffer(10));
    crypto.getRandomValues(random);

    return encodeTime(now) + encodeRandom(random);
}

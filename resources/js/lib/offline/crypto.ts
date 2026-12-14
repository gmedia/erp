/**
 * Enkripsi antrean offline: AES-GCM 256 via Web Crypto (T5C2-PR1, #1368). Tanpa dependensi baru.
 *
 * Penyimpanan kunci (keputusan dan batasannya didokumentasikan di sini):
 * - Native (Android/Capacitor): kunci raw 256-bit disimpan di `SecureStorage`
 *   (`@aparajita/capacitor-secure-storage`, sudah dipakai untuk token; didukung Android Keystore).
 *   Hanya nilai base64 yang masuk plugin; kunci tidak pernah ada di localStorage.
 * - Web: plugin tidak menyediakan penyimpanan aman. Kunci dibuat sebagai `CryptoKey`
 *   NON-EXTRACTABLE dan disimpan langsung di IndexedDB (meta store). Kode JS tidak dapat membaca
 *   byte kunci mentahnya, dan kunci tidak pernah ditulis ke localStorage.
 *   Batasan (web, dapat diterima): kunci berbagi origin dengan aplikasi. Kode yang berjalan di
 *   origin yang sama (mis. XSS) dapat memakai kunci untuk mendekripsi antrean, tetapi tidak dapat
 *   mengekspor byte kunci. Ini setara dengan keamanan token sesi web saat ini.
 *   TODO(PR2): ganti jalur native dengan kunci Android Keystore langsung bila plugin sudah
 *   ditambahkan; jalur web tetap IndexedDB non-extractable.
 *
 * Kunci TIDAK PERNAH dicatat ke log, error, atau event. Galat dilempar tanpa materi kunci.
 */

import { SecureStorage } from '@aparajita/capacitor-secure-storage';
import { Capacitor } from '@capacitor/core';
import { META_STORE, getRecord, putRecord } from './db';

const KEY_RECORD_ID = 'queue-key';
const SECURE_KEY_NAME = 'offline_queue_key';
const ALGORITHM = 'AES-GCM';
const IV_BYTES = 12;

interface StoredWebKey {
    key: string;
    cryptoKey: CryptoKey;
}

/**
 * Promise kunci yang di-memoize. Dua pemanggil pertama yang bersamaan menunggu promise yang sama,
 * sehingga tidak ada dua kunci yang dibuat dan salah satunya menimpa yang sudah dipakai untuk enkripsi.
 * Bila pembuatan gagal, memo dikosongkan agar panggilan berikutnya mencoba lagi.
 */
let keyPromise: Promise<CryptoKey> | null = null;

function isNative(): boolean {
    return Capacitor.isNativePlatform();
}

function toBase64(bytes: Uint8Array): string {
    let binary = '';
    bytes.forEach((byte) => {
        binary += String.fromCharCode(byte);
    });

    return btoa(binary);
}

function fromBase64(value: string): Uint8Array<ArrayBuffer> {
    const binary = atob(value);
    const bytes = new Uint8Array(new ArrayBuffer(binary.length));
    for (let i = 0; i < binary.length; i++) {
        bytes[i] = binary.charCodeAt(i);
    }

    return bytes;
}

async function importRawKey(raw: Uint8Array<ArrayBuffer>): Promise<CryptoKey> {
    return crypto.subtle.importKey('raw', raw, ALGORITHM, false, [
        'encrypt',
        'decrypt',
    ]);
}

async function loadOrCreateNativeKey(): Promise<CryptoKey> {
    const stored = await SecureStorage.getItem(SECURE_KEY_NAME);
    if (typeof stored === 'string' && stored.length > 0) {
        return importRawKey(fromBase64(stored));
    }

    const generated = crypto.getRandomValues(
        new Uint8Array(new ArrayBuffer(32)),
    );
    await SecureStorage.setItem(SECURE_KEY_NAME, toBase64(generated));

    return importRawKey(generated);
}

async function loadOrCreateWebKey(): Promise<CryptoKey> {
    const existing = await getRecord<StoredWebKey>(META_STORE, KEY_RECORD_ID);
    if (existing?.cryptoKey) {
        return existing.cryptoKey;
    }

    // Non-extractable: byte kunci tidak bisa dibaca kembali oleh JavaScript.
    const cryptoKey = await crypto.subtle.generateKey(
        { name: ALGORITHM, length: 256 },
        false,
        ['encrypt', 'decrypt'],
    );

    const record: StoredWebKey = { key: KEY_RECORD_ID, cryptoKey };
    await putRecord(META_STORE, record);

    return cryptoKey;
}

/** Kunci enkripsi antrean; dibuat sekali per perangkat (memo promise, aman untuk panggilan paralel). */
export function getQueueKey(): Promise<CryptoKey> {
    if (!keyPromise) {
        keyPromise = (
            isNative() ? loadOrCreateNativeKey() : loadOrCreateWebKey()
        ).catch((error: unknown) => {
            keyPromise = null;
            throw error;
        });
    }

    return keyPromise;
}

export interface EncryptedPayload {
    iv: string;
    ciphertext: string;
}

export async function encryptPayload(
    plaintext: unknown,
    key?: CryptoKey,
): Promise<EncryptedPayload> {
    const cryptoKey = key ?? (await getQueueKey());
    const iv = crypto.getRandomValues(
        new Uint8Array(new ArrayBuffer(IV_BYTES)),
    );
    const encoded = new TextEncoder().encode(JSON.stringify(plaintext));

    const buffer = await crypto.subtle.encrypt(
        { name: ALGORITHM, iv },
        cryptoKey,
        encoded,
    );

    return {
        iv: toBase64(iv),
        ciphertext: toBase64(new Uint8Array(buffer)),
    };
}

export async function decryptPayload<T = unknown>(
    payload: EncryptedPayload,
    key?: CryptoKey,
): Promise<T> {
    const cryptoKey = key ?? (await getQueueKey());

    const buffer = await crypto.subtle.decrypt(
        { name: ALGORITHM, iv: fromBase64(payload.iv) },
        cryptoKey,
        fromBase64(payload.ciphertext),
    );

    return JSON.parse(new TextDecoder().decode(buffer)) as T;
}

/** Hanya untuk test dan logout: lupakan kunci yang di-memo di memori. */
export function clearQueueKeyCacheForTests(): void {
    keyPromise = null;
}

export const clearQueueKeyCache = clearQueueKeyCacheForTests;

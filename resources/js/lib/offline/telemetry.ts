/**
 * Telemetri sesi antrean offline (T5C2-PR3, #1370). Hanya menghitung kejadian.
 *
 * Aman by design: modul ini hanya menerima hitungan dan kode galat stabil. Tidak ada payload,
 * body, URL berparameter, atau pesan galat bebas yang masuk ke counter. Hasilnya bisa dilaporkan
 * ke logger tanpa risiko PII.
 */

export interface SessionTelemetry {
    enqueued: number;
    synced: number;
    failed: number;
    conflicts: number;
    quarantined: number;
    retries: number;
}

const counters: SessionTelemetry = {
    enqueued: 0,
    synced: 0,
    failed: 0,
    conflicts: 0,
    quarantined: 0,
    retries: 0,
};

export type TelemetryKey = keyof SessionTelemetry;

export function incrementTelemetry(key: TelemetryKey, by = 1): void {
    counters[key] += by;
}

export function getSessionTelemetry(): Readonly<SessionTelemetry> {
    return { ...counters };
}

export function resetSessionTelemetry(): void {
    for (const key of Object.keys(counters) as TelemetryKey[]) {
        counters[key] = 0;
    }
}

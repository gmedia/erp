type VehicleTypeTranslate = (key: string, fallback: string) => string;

const VEHICLE_TYPE_LABELS: Record<string, { key: string; fallback: string }> = {
    car: { key: 'vehicle_type.car', fallback: 'Car' },
    motorcycle: { key: 'vehicle_type.motorcycle', fallback: 'Motorcycle' },
};

/**
 * Label tipe unit kendaraan (nilai DB `car`/`motorcycle`) dalam bahasa aktif.
 * Dipakai bersama oleh form permintaan dan peninjauan penugasan My Approvals.
 */
export function vehicleTypeLabel(
    type: string | null | undefined,
    translate: VehicleTypeTranslate,
): string {
    if (!type) {
        return '-';
    }

    const entry = VEHICLE_TYPE_LABELS[type.toLowerCase()];

    return entry ? translate(entry.key, entry.fallback) : type;
}

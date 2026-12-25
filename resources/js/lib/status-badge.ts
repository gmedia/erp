import type { BadgeVariant } from '@/components/ui/badge';

// Peta semantik status → tone badge (docs/ui-design-rules.md §0.1 & §2.5).
// Sumber: docs/visual-audit/FINDINGS.md W4-01/W4-02.
const NEUTRAL: BadgeVariant = 'neutral';
const POSITIVE: BadgeVariant = 'success';
const PENDING: BadgeVariant = 'warning';
const MUTED: BadgeVariant = 'neutral';
const DANGER: BadgeVariant = 'destructive-soft';

// Status yang selesai/diproses tanpa konotasi sukses penuh (mis. in_transit,
// approved, fully received, stocktake_result) memakai tone info.
const INFO: BadgeVariant = 'info';
const CONFIRMED: BadgeVariant = 'info';
const AWAITING: BadgeVariant = 'warning';
const PARTIAL: BadgeVariant = 'outline';
const LOCKED: BadgeVariant = 'outline';
const SEVERE: BadgeVariant = 'destructive';
const CANCELLED: BadgeVariant = 'destructive-soft';
const VOIDED: BadgeVariant = 'outline';

export { BadgeVariant };

export function statusBadgeVariant(
    status: string | null | undefined,
): BadgeVariant {
    if (!status) {
        return NEUTRAL;
    }

    const key = status.toLowerCase().replace(/\s+/g, '_');

    switch (key) {
        // Positif: aktif, selesai, terkonfirmasi, tertutup.
        case 'active':
        case 'regular':
        case 'completed':
        case 'closed':
        case 'posted':
        case 'settled':
        case 'received':
        case 'fully_received':
        case 'fully_ordered':
        case 'full_paid':
        case 'paid':
        case 'returned':
        case 'reconciled':
        case 'approved':
        case 'auto_approved':
        case 'applied':
        case 'issued':
        case 'allocated':
        case 'exported':
        case 'reported':
        case 'present':
        case 'passed':
            return POSITIVE;

        case 'calculated':
        case 'ready':
        case 'ready_to_export':
        case 'queued':
        case 'processing':
            return INFO;
        case 'replaced':
            return MUTED;

        // Menunggu/terbuka: pending, draft terbuka, partially paid/received.
        case 'pending':
        case 'scheduled':
        case 'reopened':
        case 'outstanding':
        case 'partially_ordered':
        case 'partially_delivered':
        case 'partially_billed':
        case 'partially_paid':
        case 'partially_processed':
        case 'late':
        case 'partially_settled':
        case 'conditional':
            return PENDING;

        case 'confirmed':
            return CONFIRMED;
        case 'pending_approval':
        case 'pending_match_approval':
            return AWAITING;
        case 'partially_received':
            return PARTIAL;

        // Sedang berjalan / disetujui (info, bukan sukses).
        case 'in_progress':
        case 'work_in_progress':
        case 'maintenance':
        case 'disbursed':
        case 'open':
        case 'stocktake_result':
        case 'on_hold':
        case 'sent':
        case 'in_transit':
        case 'dispatched':
        case 'step_approved':
        case 'leave':
            return INFO;

        // Surat jalan sudah diterima pelanggan (selesai, tanpa konotasi "approved").
        case 'delivered':
            return POSITIVE;

        case 'locked':
            return LOCKED;

        // Netral-tenang: draft, tidak aktif.
        case 'draft':
        case 'intern':
        case 'inactive':
        case 'archived':
        case 'idle':
            return MUTED;

        // Negatif/danger: ditolak, dibatalkan, gagal, telat.
        case 'rejected':
        case 'step_rejected':
        case 'failed':
        case 'overdue':
        case 'discontinued':
        case 'expired':
        case 'disposed':
        case 'absent':
            return DANGER;

        case 'lost':
            return SEVERE;

        case 'cancelled':
        case 'canceled':
            return CANCELLED;

        case 'void':
        case 'voided':
        case 'reversed':
            return VOIDED;

        default:
            return NEUTRAL;
    }
}

// Priority dokumen (purchase requests, dsb.): tinggi = warning, rendah = netral.
export function priorityBadgeVariant(
    priority: string | null | undefined,
): BadgeVariant {
    if (!priority) {
        return NEUTRAL;
    }

    const key = priority.toLowerCase().replace(/\s+/g, '_');

    switch (key) {
        case 'urgent':
            return DANGER;
        case 'high':
            return PENDING;
        case 'low':
            return MUTED;
        case 'normal':
        default:
            return NEUTRAL;
    }
}

// Event approval (audit trail): approved/step approved sukses,
// rejected/cancelled danger, submitted/delegated/escalated netral.
export function approvalEventBadgeVariant(
    event: string | null | undefined,
): BadgeVariant {
    if (!event) {
        return NEUTRAL;
    }

    const key = event.toLowerCase().replace(/\s+/g, '_');

    if (key.includes('rejected')) {
        return DANGER;
    }
    if (key.includes('approved')) {
        return POSITIVE;
    }
    if (key === 'delegated' || key === 'escalated' || key === 'submitted') {
        return MUTED;
    }

    return statusBadgeVariant(key);
}

export function securityEventBadgeVariant(
    event: string | null | undefined,
): BadgeVariant {
    switch (event) {
        case 'login_success':
        case 'two_factor_enabled':
            return POSITIVE;
        case 'login_failed':
        case 'user_deactivated':
            return DANGER;
        case 'role_changed':
        case 'password_reset':
        case 'password_changed':
        case 'two_factor_disabled':
        case 'two_factor_reset':
            return PENDING;
        default:
            return NEUTRAL;
    }
}

// Hasil selisih stocktake aset: hilang/rusak = danger, dipindah = info.
export function stocktakeVarianceBadgeVariant(
    result: string | null | undefined,
): BadgeVariant {
    if (!result) {
        return NEUTRAL;
    }

    const key = result.toLowerCase().replace(/\s+/g, '_');

    switch (key) {
        case 'damaged':
        case 'missing':
            return DANGER;
        case 'deficit':
            return PENDING;
        case 'moved':
        case 'surplus':
            return INFO;
        default:
            return NEUTRAL;
    }
}

const STATUS_TRANSLATION_KEYS = new Set([
    'disbursed',
    'partially_settled',
    'settled',
    'draft',
    'pending',
    'pending_approval',
    'confirmed',
    'approved',
    'auto_approved',
    'rejected',
    'cancelled',
    'canceled',
    'completed',
    'closed',
    'received',
    'partially_received',
    'fully_received',
    'in_transit',
    'dispatched',
    'delivered',
    'in_progress',
    'posted',
    'sent',
    'open',
    'on_hold',
    'returned',
    'failed',
    'passed',
    'conditional',
    'overdue',
    'active',
    'inactive',
    'archived',
    'void',
    'voided',
    'partially_ordered',
    'partially_delivered',
    'partially_billed',
    'fully_ordered',
    'partially_paid',
    'paid',
    'full_paid',
    'outstanding',
    'applied',
    'reconciled',
    'scheduled',
    'reopened',
    'stocktake_result',
    'maintenance',
    'idle',
    'locked',
    'expired',
    'disposed',
    'lost',
    'discontinued',
    'step_rejected',
    'work_in_progress',
    'intern',
    'regular',
    'partially_processed',
    'damaged',
    'missing',
    'deficit',
    'surplus',
    'moved',
    'urgent',
    'high',
    'normal',
    'low',
    'ready',
    'ready_to_export',
    'issued',
    'exported',
    'reported',
    'replaced',
    'queued',
    'processing',
    'present',
    'late',
    'absent',
    'leave',
    'half_day',
    'on_leave',
    'holiday',
    'calculated',
    'reversed',
]);

export function statusTranslationKey(
    status: string | null | undefined,
): string | null {
    if (!status) {
        return null;
    }

    const key = status.toLowerCase().replace(/\s+/g, '_');

    if (key === 'pending_match_approval') {
        return 'three_way_match.status.pending_match_approval';
    }

    return STATUS_TRANSLATION_KEYS.has(key) ? `status.${key}` : null;
}

// Nama state/transisi pipeline disimpan dalam bahasa Inggris ("Draft",
// "Dispose"). Kunci terjemahan memakai `code` (draft, dispose) agar cocok
// dengan `pipeline_state.*` / `pipeline_transition.*`; pemanggil memakai
// fallback ke nama data bila kunci tidak tersedia.
export function pipelineStateTranslationKey(
    code: string | null | undefined,
): string | null {
    return code ? `pipeline_state.${normalizeTranslationCode(code)}` : null;
}

export function pipelineTransitionTranslationKey(
    code: string | null | undefined,
): string | null {
    return code
        ? `pipeline_transition.${normalizeTranslationCode(code)}`
        : null;
}

function normalizeTranslationCode(code: string): string {
    return code.toLowerCase().replace(/\s+/g, '_');
}

// Tipe entitas tersimpan sebagai FQCN/nama kelas ("App\Models\Asset",
// "VehicleLoan"). Kunci `entity_type.<code>` (mis. entity_type.asset,
// entity_type.vehicle_loan) dipakai untuk menerjemahkan label di tabel,
// kartu, dan dialog Lihat; pemanggil memakai fallback `formatClassName`.
export function entityTypeTranslationKey(
    entityType: string | null | undefined,
): string | null {
    if (!entityType) {
        return null;
    }

    const short = entityType.split('\\').pop() ?? entityType;
    const code = short
        .replace(/([a-z0-9])([A-Z])/g, '$1_$2')
        .replace(/\s+/g, '_')
        .toLowerCase();

    return `entity_type.${code}`;
}

// Nama class PHP/FQCN → label manusiawi (mis. App\Models\PurchaseRequest →
// "Purchase Request", SupplierBill → "Supplier Bill") untuk kolom Entity/
// Approvable/Document Type (W4-11).
const CLASS_NAME_ACRONYMS = new Set([
    'ap',
    'ar',
    'po',
    'pr',
    'gr',
    'coa',
    'gl',
    'fy',
    'hr',
    'vat',
    'sku',
    'uom',
]);

export function formatClassName(value: string | null | undefined): string {
    if (!value) {
        return '-';
    }

    const short = value.split('\\').pop() ?? value;

    return short
        .replaceAll('_', ' ')
        .replace(/([a-z0-9])([A-Z])/g, '$1 $2')
        .replace(/\s+/g, ' ')
        .trim()
        .split(' ')
        .map((word) =>
            CLASS_NAME_ACRONYMS.has(word.toLowerCase())
                ? word.toUpperCase()
                : word,
        )
        .join(' ');
}

// Humanize label status: snake_case/huruf kecil → Title Case.
// Nilai yang sudah berupa Title Case ("Bank Transfer", "Raw Material")
// tidak berubah.
export function formatStatusLabel(status: string | null | undefined): string {
    if (!status) {
        return '-';
    }

    return status.replaceAll('_', ' ').replace(/\b\w/g, (c) => c.toUpperCase());
}

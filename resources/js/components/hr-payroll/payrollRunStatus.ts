import { type PayrollRun } from '@/types/hr-payroll';

/** Status yang masih boleh dihitung ulang dan diubah catatannya. */
export const CALCULABLE_STATUSES = ['draft', 'calculated', 'rejected'];

/** Status yang masih boleh dibatalkan. */
export const CANCELLABLE_STATUSES = [
    'draft',
    'calculated',
    'pending_approval',
    'rejected',
];

/** Status yang slip gaji dan CSV transfernya sudah tersedia. */
export const PAYABLE_STATUSES = ['approved', 'posted', 'paid'];

/** Sumber tunggal penjaga Ubah/Hapus: dipakai menu baris desktop dan kartu ponsel. */
export const canEditPayrollRun = (run: PayrollRun): boolean =>
    CALCULABLE_STATUSES.includes(run.status);

export const canDeletePayrollRun = (run: PayrollRun): boolean =>
    run.status === 'draft' || run.status === 'cancelled';

/** Aksi GL pasca-persetujuan: dibukukan dari `approved`, dibayar dari `posted`, dibalik dari `posted|paid`. */
export const POSTABLE_STATUSES = ['approved'];
export const PAYABLE_TO_BANK_STATUSES = ['posted'];
export const REVERSIBLE_STATUSES = ['posted', 'paid'];

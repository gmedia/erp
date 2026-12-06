import {
    type WithholdingTaxSlip,
    type WithholdingTaxSlipStatus,
} from '@/types/tax';

/**
 * Cermin aturan status di WithholdingTaxSlipAction (backend tetap sumber kebenaran):
 * ubah dan hapus hanya draf, terbit hanya draf, batal dari draf atau terbit.
 */
const VOIDABLE_STATUSES: readonly WithholdingTaxSlipStatus[] = [
    'draft',
    'issued',
];

export function canEditWithholdingTaxSlip(
    slip: Pick<WithholdingTaxSlip, 'status'>,
): boolean {
    return slip.status === 'draft';
}

export function canDeleteWithholdingTaxSlip(
    slip: Pick<WithholdingTaxSlip, 'status'>,
): boolean {
    return slip.status === 'draft';
}

export function canIssueWithholdingTaxSlip(
    slip: Pick<WithholdingTaxSlip, 'status'>,
): boolean {
    return slip.status === 'draft';
}

export function canVoidWithholdingTaxSlip(
    slip: Pick<WithholdingTaxSlip, 'status'>,
): boolean {
    return VOIDABLE_STATUSES.includes(slip.status);
}

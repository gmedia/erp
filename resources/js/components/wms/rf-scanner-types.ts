/**
 * Tipe bersama untuk halaman pemindai RF WMS offline (Track 7C PR4, #1592).
 *
 * Kontrak payload mengikuti `WmsOfflineScanRequest` (#1587) dan respons konflik
 * `wms.offline_stock_conflict` beserta kandidat bin/lot FEFO.
 */

export const RF_OPERATION_TYPES = [
    'pick',
    'putaway',
    'bin_transfer',
    'cycle_count',
] as const;

export type RfOperationType = (typeof RF_OPERATION_TYPES)[number];

export type RfResolutionStrategy = 'use_alternate' | 'partial_pick';

export type RfLabelType = 'bin' | 'lot';

export type RfLabelFormat = '4x2' | '4x6';

export type RfOperationPayload = {
    client_operation_id: string;
    operation_type: RfOperationType;
    warehouse_id: number;
    warehouse_bin_id: number;
    product_id: number;
    product_lot_id: number | null;
    quantity: string;
    scanned_barcode?: string | null;
    scanned_at?: string;
    resolution_strategy?: RfResolutionStrategy;
    alternate_warehouse_bin_id?: number | null;
    alternate_product_lot_id?: number | null;
    supersedes_operation_id?: string;
};

export type RfAlternateBinLot = {
    warehouse_bin_id: number;
    bin_code: string;
    product_lot_id: number | null;
    lot_number: string | null;
    expiry_date: string | null;
    unreserved_available_qty: string;
};

export type RfConflictDetails = {
    requested_qty: string;
    available_qty: string;
    shortfall_qty: string;
    warehouse_bin_id: number;
    product_id: number;
    product_lot_id: number | null;
    alternate_bins_lots: RfAlternateBinLot[];
};

export type RfOutboxStatus = 'pending' | 'syncing' | 'conflict' | 'failed';

export type RfOutboxLabels = {
    warehouse?: string;
    bin?: string;
    product?: string;
    lot?: string;
};

export type RfOutboxEntry = {
    clientOperationId: string;
    payload: RfOperationPayload;
    status: RfOutboxStatus;
    attempts: number;
    createdAt: string;
    updatedAt: string;
    lastError: string | null;
    lastErrorCode: string | null;
    conflict: RfConflictDetails | null;
    response: Record<string, unknown> | null;
    labels?: RfOutboxLabels;
};

export type RfNewOperationInput = {
    operation_type: RfOperationType;
    warehouse_id: number;
    warehouse_bin_id: number;
    product_id: number;
    product_lot_id: number | null;
    quantity: string;
    scanned_barcode?: string | null;
    alternate_warehouse_bin_id?: number | null;
    alternate_product_lot_id?: number | null;
    labels?: RfOutboxLabels;
};

export type RfConflictResolution =
    | { strategy: 'use_alternate'; alternate: RfAlternateBinLot }
    | { strategy: 'partial_pick' };

export function isRfOperationType(value: unknown): value is RfOperationType {
    return (
        typeof value === 'string' &&
        (RF_OPERATION_TYPES as readonly string[]).includes(value)
    );
}

export function normalizeConflictDetails(
    value: unknown,
): RfConflictDetails | null {
    if (value === null || typeof value !== 'object' || Array.isArray(value)) {
        return null;
    }

    const record = value as Record<string, unknown>;
    const requested = record.requested_qty;
    const available = record.available_qty;
    const shortfall = record.shortfall_qty;

    if (
        typeof requested !== 'string' ||
        typeof available !== 'string' ||
        typeof shortfall !== 'string'
    ) {
        return null;
    }

    const alternates = Array.isArray(record.alternate_bins_lots)
        ? record.alternate_bins_lots.flatMap((candidate) => {
              if (
                  candidate === null ||
                  typeof candidate !== 'object' ||
                  Array.isArray(candidate)
              ) {
                  return [];
              }

              const row = candidate as Record<string, unknown>;
              const binId = row.warehouse_bin_id;
              const binCode = row.bin_code;

              if (typeof binId !== 'number' || typeof binCode !== 'string') {
                  return [];
              }

              return [
                  {
                      warehouse_bin_id: binId,
                      bin_code: binCode,
                      product_lot_id:
                          typeof row.product_lot_id === 'number'
                              ? row.product_lot_id
                              : null,
                      lot_number:
                          typeof row.lot_number === 'string'
                              ? row.lot_number
                              : null,
                      expiry_date:
                          typeof row.expiry_date === 'string'
                              ? row.expiry_date
                              : null,
                      unreserved_available_qty:
                          typeof row.unreserved_available_qty === 'string'
                              ? row.unreserved_available_qty
                              : '0',
                  },
              ];
          })
        : [];

    return {
        requested_qty: requested,
        available_qty: available,
        shortfall_qty: shortfall,
        warehouse_bin_id:
            typeof record.warehouse_bin_id === 'number'
                ? record.warehouse_bin_id
                : 0,
        product_id:
            typeof record.product_id === 'number' ? record.product_id : 0,
        product_lot_id:
            typeof record.product_lot_id === 'number'
                ? record.product_lot_id
                : null,
        alternate_bins_lots: alternates,
    };
}

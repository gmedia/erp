import { ViewField } from '@/components/common/ViewField';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { Badge } from '@/components/ui/badge';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import React from 'react';

import { GoodsReceipt } from '@/types/goods-receipt';

interface GoodsReceiptViewModalProps {
    open: boolean;
    onClose: () => void;
    item: GoodsReceipt | null;
}

export const GoodsReceiptViewModal = React.memo(
    ({ item, open, onClose }: GoodsReceiptViewModalProps) => {
        if (!item) return null;

        return (
            <ViewModalShell
                open={open}
                onClose={onClose}
                title="Goods Receipt Details"
                description="View GR summary and item lines"
                contentClassName="flex max-h-[90vh] max-w-[95vw] flex-col overflow-hidden sm:max-w-7xl"
            >
                <div className="min-h-0 flex-1 overflow-y-auto sm:pr-4">
                    <div className="space-y-6 py-2">
                        <div className="grid grid-cols-1 gap-6 sm:grid-cols-2">
                            <ViewField
                                label="GR Number"
                                value={item.gr_number}
                            />
                            <ViewField
                                label="PO Number"
                                value={item.purchase_order?.po_number}
                            />
                            <ViewField
                                label="Supplier"
                                value={item.purchase_order?.supplier?.name}
                            />
                            <ViewField
                                label="Warehouse"
                                value={item.warehouse?.name}
                            />
                            <ViewField
                                label="Receipt Date"
                                value={formatDateByRegionalSettings(
                                    item.receipt_date,
                                )}
                            />
                            <ViewField
                                label="Supplier Delivery Note"
                                value={item.supplier_delivery_note || '-'}
                            />
                            <ViewField
                                label="Status"
                                value={
                                    <Badge variant="outline">
                                        {item.status}
                                    </Badge>
                                }
                            />
                            <ViewField
                                label="Received By"
                                value={item.received_by?.name || '-'}
                            />
                            <ViewField
                                label="Notes"
                                value={item.notes || '-'}
                            />
                        </div>

                        <div className="space-y-2">
                            <h4 className="text-sm font-semibold">Items</h4>
                            <div className="min-w-0 rounded-md border">
                                <Table className="min-w-[840px]">
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>Product</TableHead>
                                            <TableHead>Unit</TableHead>
                                            <TableHead className="text-right">
                                                Qty Received
                                            </TableHead>
                                            <TableHead className="text-right">
                                                Qty Accepted
                                            </TableHead>
                                            <TableHead className="text-right">
                                                Qty Rejected
                                            </TableHead>
                                            <TableHead className="text-right">
                                                Unit Price
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {(item.items || []).map((it) => (
                                            <TableRow key={it.id}>
                                                <TableCell>
                                                    {it.product?.name || '-'}
                                                </TableCell>
                                                <TableCell>
                                                    {it.unit?.name || '-'}
                                                </TableCell>
                                                <TableCell className="text-right">
                                                    {it.quantity_received}
                                                </TableCell>
                                                <TableCell className="text-right">
                                                    {it.quantity_accepted}
                                                </TableCell>
                                                <TableCell className="text-right">
                                                    {it.quantity_rejected}
                                                </TableCell>
                                                <TableCell className="text-right">
                                                    {it.unit_price}
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            </div>
                        </div>
                    </div>
                </div>
            </ViewModalShell>
        );
    },
);

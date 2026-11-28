import { Building2 } from 'lucide-react';
import { memo, useMemo } from 'react';
import type { TopOverdueSupplier } from '../../hooks/useAgingDashboard';
import { TopOverdueTable, type TopOverdueRow } from './TopOverdueTable';

interface TopOverdueSuppliersProps {
    readonly suppliers: TopOverdueSupplier[];
    readonly isLoading?: boolean;
}

export const TopOverdueSuppliers = memo<TopOverdueSuppliersProps>(
    function TopOverdueSuppliers({ suppliers, isLoading }) {
        const rows = useMemo<TopOverdueRow[]>(
            () =>
                suppliers.map((supplier) => ({
                    id: supplier.supplier_id,
                    name: supplier.supplier_name,
                    outstanding_amount: supplier.outstanding_amount,
                    overdue_amount: supplier.overdue_amount,
                    document_count: supplier.bill_count,
                    oldest_due_date: supplier.oldest_due_date,
                    max_days_overdue: supplier.max_days_overdue,
                })),
            [suppliers],
        );

        return (
            <TopOverdueTable
                rows={rows}
                isLoading={isLoading}
                titleKey="agingDashboard.top_overdue_suppliers"
                entityHeaderKey="agingDashboard.supplier"
                countHeaderKey="agingDashboard.bills"
                emptyMessageKey="agingDashboard.no_overdue_suppliers"
                emptyIcon={Building2}
            />
        );
    },
);

import { Users } from 'lucide-react';
import { memo, useMemo } from 'react';
import type { TopOverdueCustomer } from '../../hooks/useAgingDashboard';
import { TopOverdueTable, type TopOverdueRow } from './TopOverdueTable';

interface TopOverdueCustomersProps {
    readonly customers: TopOverdueCustomer[];
    readonly isLoading?: boolean;
}

export const TopOverdueCustomers = memo<TopOverdueCustomersProps>(
    function TopOverdueCustomers({ customers, isLoading }) {
        const rows = useMemo<TopOverdueRow[]>(
            () =>
                customers.map((customer) => ({
                    id: customer.customer_id,
                    name: customer.customer_name,
                    outstanding_amount: customer.outstanding_amount,
                    overdue_amount: customer.overdue_amount,
                    document_count: customer.invoice_count,
                    oldest_due_date: customer.oldest_due_date,
                    max_days_overdue: customer.max_days_overdue,
                })),
            [customers],
        );

        return (
            <TopOverdueTable
                rows={rows}
                isLoading={isLoading}
                titleKey="agingDashboard.top_overdue_customers"
                entityHeaderKey="agingDashboard.customer"
                countHeaderKey="agingDashboard.invoices"
                emptyMessageKey="agingDashboard.no_overdue_customers"
                emptyIcon={Users}
            />
        );
    },
);

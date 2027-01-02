'use client';

import { BudgetInsightsToolbar } from '@/components/budgets/BudgetInsightsToolbar';
import { createEntityCrudPage } from '@/components/common/EntityCrudPage';
import { budgetConfig } from '@/utils/entity-configs/budget';

const BudgetCrudPage = createEntityCrudPage({
    ...budgetConfig,
    toolbarActions: <BudgetInsightsToolbar />,
});

export default function BudgetsPage() {
    return <BudgetCrudPage />;
}

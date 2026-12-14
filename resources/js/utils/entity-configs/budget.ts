import { budgetColumns } from '@/components/budgets/BudgetColumns';
import { createBudgetFilterFields } from '@/components/budgets/BudgetFilters';
import { BudgetForm } from '@/components/budgets/BudgetForm';
import { BudgetViewModal } from '@/components/budgets/BudgetViewModal';
import { type Budget } from '@/types/budget';
import { createComplexEntityConfig } from './shared';

export const budgetConfig = createComplexEntityConfig<Budget>({
    entityName: 'Budget',
    entityNameKey: 'crud_entity.budget',
    entityNamePlural: 'Budgets',
    description: 'Budget plans per account with period breakdown.',
    apiEndpoint: '/api/budgets',
    permissionPrefix: 'budget',
    exportEndpoint: '/api/budgets/export',
    queryKey: ['budgets'],
    identifierKey: 'ulid',
    titleKey: 'menu.budget',
    descriptionKey: 'page.budgets.description',
    breadcrumbs: [
        { title: 'Budgets', titleKey: 'menu.budget', href: '/budgets' },
    ],
    initialFilters: {
        search: '',
        status: '',
        fiscal_year_id: '',
        budget_type: '',
    },
    columns: budgetColumns,
    filterFields: createBudgetFilterFields(),
    formComponent: BudgetForm,
    formType: 'complex',
    entityNameForSearch: 'budget',
    viewModalComponent: BudgetViewModal,
    getDeleteMessage: (item: { name?: string }) =>
        `This action cannot be undone. This will permanently delete budget "${item.name}".`,
});

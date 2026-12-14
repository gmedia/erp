import { bankReconciliationColumns } from '@/components/bank-reconciliations/BankReconciliationColumns';
import { createBankReconciliationFilterFields } from '@/components/bank-reconciliations/BankReconciliationFilters';
import { BankReconciliationForm } from '@/components/bank-reconciliations/BankReconciliationForm';
import { BankReconciliationViewModal } from '@/components/bank-reconciliations/BankReconciliationViewModal';
import { type BankReconciliation } from '@/types/bank-reconciliation';
import { createComplexEntityConfig } from './shared';

export const bankReconciliationConfig =
    createComplexEntityConfig<BankReconciliation>({
        entityName: 'Bank Reconciliation',
        entityNameKey: 'crud_entity.bank_reconciliation',
        entityNamePlural: 'Bank Reconciliations',
        description:
            'Match bank statement balances with the books for each account.',
        apiEndpoint: '/api/bank-reconciliations',
        permissionPrefix: 'bank_reconciliation',
        exportEndpoint: '/api/bank-reconciliations/export',
        queryKey: ['bank-reconciliations'],
        identifierKey: 'ulid',
        titleKey: 'menu.bank_reconciliation',
        descriptionKey: 'page.bank_reconciliations.description',
        breadcrumbs: [
            {
                title: 'Bank Reconciliations',
                titleKey: 'menu.bank_reconciliation',
                href: '/bank-reconciliations',
            },
        ],
        initialFilters: { search: '', status: '', account_id: '' },
        columns: bankReconciliationColumns,
        filterFields: createBankReconciliationFilterFields(),
        formComponent: BankReconciliationForm,
        formType: 'complex',
        entityNameForSearch: 'bank reconciliation',
        viewModalComponent: BankReconciliationViewModal,
        getDeleteMessage: () =>
            'This action cannot be undone. This will permanently delete this bank reconciliation.',
    });

import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import {
    createAsyncSelectFilterField,
    createSelectFilterField,
    createTextFilterField,
    type FieldDescriptor,
    type SelectOption,
} from '@/components/common/filters';
import { entityTypeTranslationKey, formatClassName } from '@/lib/status-badge';

// Model yang memakai `LogsFinancialActivity` di backend. Nilai opsi tetap
// memakai nama kelas internal agar filter API tidak berubah, sedangkan label
// memakai kunci `entity_type.*` yang sudah dipakai modul lain.
const AUDIT_LOG_SUBJECT_TYPES = [
    'Account',
    'ApPayment',
    'ArReceipt',
    'CreditNote',
    'CustomerInvoice',
    'FiscalYear',
    'JournalEntry',
    'JournalEntryLine',
    'PeriodClosing',
    'Setting',
    'SupplierBill',
    'User',
] as const;

function auditLogSubjectTypeOptions(): SelectOption[] {
    return AUDIT_LOG_SUBJECT_TYPES.map((value) => {
        const key = entityTypeTranslationKey(value);

        return {
            value,
            label: key
                ? { key, fallback: formatClassName(value) }
                : formatClassName(value),
        };
    });
}

export function createAuditLogFilterFields(
    t: (key: string) => string,
): FieldDescriptor[] {
    return [
        createTextFilterField(
            'search',
            { key: 'common.search', fallback: 'Search' },
            {
                key: 'page.audit_logs.search_placeholder',
                fallback: 'Search summary, document ID...',
            },
        ),
        createSelectFilterField(
            'subject_type',
            { key: 'page.audit_logs.column_module', fallback: 'Module' },
            auditLogSubjectTypeOptions(),
            {
                key: 'page.audit_logs.select_module',
                fallback: 'Select module',
            },
        ),
        createAsyncSelectFilterField(
            'causer_id',
            { key: 'page.audit_logs.column_user', fallback: 'User' },
            '/api/users',
            t('page.audit_logs.select_user'),
        ),
        {
            name: 'start_date',
            label: t('page.audit_logs.start_date'),
            component: (
                <FilterDatePicker
                    placeholder={t('page.audit_logs.start_date')}
                />
            ),
        },
        {
            name: 'end_date',
            label: t('page.audit_logs.end_date'),
            component: (
                <FilterDatePicker placeholder={t('page.audit_logs.end_date')} />
            ),
        },
    ];
}

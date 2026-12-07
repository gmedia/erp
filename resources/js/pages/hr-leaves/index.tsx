'use client';

import {
    createAsyncSelectFilterField,
    createBranchFilterField,
    createEmployeeLookupFilterField,
    createSelectFilterField,
    createSimpleEntityFilterFields,
    type FieldDescriptor,
    type SelectOption,
} from '@/components/common/filters';
import { PageHeader } from '@/components/common/PageHeader';
import {
    useTranslatableText,
    type TranslatableLabel,
} from '@/components/common/TranslatedText';
import { EmployeeLeaveBalanceFormDialog } from '@/components/hr-leaves/EmployeeLeaveBalanceFormDialog';
import {
    employeeLeaveBalanceColumns,
    hrLeaveLabel,
    leaveRequestColumns,
    leaveTypeColumns,
    toBalanceRow,
    toLeaveRequestRow,
    toLeaveTypeRow,
    type EmployeeLeaveBalanceRow,
    type LeaveRequestRow,
    type LeaveTypeRow,
} from '@/components/hr-leaves/hrLeaveColumns';
import { HrLeaveTabPanel } from '@/components/hr-leaves/HrLeaveTabPanel';
import { LeaveRequestDetailDialog } from '@/components/hr-leaves/LeaveRequestDetailDialog';
import { LeaveRequestFormDialog } from '@/components/hr-leaves/LeaveRequestFormDialog';
import { LeaveTypeFormDialog } from '@/components/hr-leaves/LeaveTypeFormDialog';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';
import {
    type EmployeeLeaveBalance,
    type EmployeeLeaveBalanceFormData,
    type LeaveRequest,
    type LeaveRequestFormData,
    type LeaveType,
    type LeaveTypeFormData,
} from '@/types/hr-leave';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';

const requestStatusOptions: SelectOption[] = [
    { value: 'draft', label: { key: 'status.draft', fallback: 'Draft' } },
    {
        value: 'pending_approval',
        label: { key: 'status.pending_approval', fallback: 'Pending Approval' },
    },
    {
        value: 'approved',
        label: { key: 'status.approved', fallback: 'Approved' },
    },
    {
        value: 'rejected',
        label: { key: 'status.rejected', fallback: 'Rejected' },
    },
    {
        value: 'cancelled',
        label: { key: 'status.cancelled', fallback: 'Cancelled' },
    },
];

const leaveTypeLookup = (): FieldDescriptor =>
    createAsyncSelectFilterField(
        'leave_type_id',
        hrLeaveLabel('filter_leave_type', 'Leave type'),
        '/api/leave-types',
        hrLeaveLabel('filter_all', 'All'),
    );

const requestFilterFields = (search: TranslatableLabel): FieldDescriptor[] => [
    ...createSimpleEntityFilterFields(search),
    createBranchFilterField(),
    createEmployeeLookupFilterField('employee_id'),
    leaveTypeLookup(),
    createSelectFilterField(
        'status',
        hrLeaveLabel('filter_status', 'Status'),
        requestStatusOptions,
        hrLeaveLabel('filter_all', 'All'),
    ),
];

const balanceFilterFields = (search: TranslatableLabel): FieldDescriptor[] => [
    ...createSimpleEntityFilterFields(search),
    createBranchFilterField(),
    createEmployeeLookupFilterField('employee_id'),
    leaveTypeLookup(),
];

export default function HrLeavesPage() {
    const { t } = useTranslation();
    const pageTitle = useTranslatableText(
        hrLeaveLabel('title', 'Leave Management'),
    );
    const [detailTarget, setDetailTarget] = useState<LeaveRequest | null>(null);

    const requestColumns = useMemo(() => leaveRequestColumns, []);
    const balanceColumns = useMemo(() => employeeLeaveBalanceColumns, []);
    const typeColumns = useMemo(() => leaveTypeColumns, []);

    const requestSearch: TranslatableLabel = {
        key: 'page.hr_leaves.search_placeholder',
        fallback: 'Search request number or reason...',
    };
    const balanceSearch: TranslatableLabel = {
        key: 'page.hr_leaves.search_balance_placeholder',
        fallback: 'Search employee...',
    };
    const typeSearch: TranslatableLabel = {
        key: 'page.hr_leaves.search_type_placeholder',
        fallback: 'Search code or name...',
    };

    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: pageTitle, href: '/hr/leaves' },
                ]}
            >
                <div className="flex w-full flex-col gap-3 overflow-x-auto p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={pageTitle}
                        description={t('page.hr_leaves.description')}
                    />
                    <Tabs defaultValue="requests">
                        <TabsList className="max-w-full justify-start overflow-x-auto">
                            <TabsTrigger value="requests">
                                {t('page.hr_leaves.tab_requests')}
                            </TabsTrigger>
                            <TabsTrigger value="balances">
                                {t('page.hr_leaves.tab_balances')}
                            </TabsTrigger>
                            <TabsTrigger value="types">
                                {t('page.hr_leaves.tab_types')}
                            </TabsTrigger>
                        </TabsList>
                        <TabsContent value="requests">
                            <HrLeaveTabPanel<
                                LeaveRequest,
                                LeaveRequestRow,
                                LeaveRequestFormData
                            >
                                columns={requestColumns}
                                mapRow={toLeaveRequestRow}
                                apiEndpoint="/api/leave-requests"
                                queryKey={['leave-requests']}
                                entityName={t('page.hr_leaves.tab_requests')}
                                searchPlaceholder={requestSearch}
                                filterFields={requestFilterFields(
                                    requestSearch,
                                )}
                                FormComponent={LeaveRequestFormDialog}
                                createPermission="hr_leave.create"
                                editPermission="hr_leave.edit"
                                deletePermission="hr_leave.delete"
                                getDeleteMessage={() =>
                                    t('page.hr_leaves.delete_message')
                                }
                                onView={setDetailTarget}
                            />
                        </TabsContent>
                        <TabsContent value="balances">
                            <HrLeaveTabPanel<
                                EmployeeLeaveBalance,
                                EmployeeLeaveBalanceRow,
                                EmployeeLeaveBalanceFormData
                            >
                                columns={balanceColumns}
                                mapRow={toBalanceRow}
                                apiEndpoint="/api/employee-leave-balances"
                                queryKey={['employee-leave-balances']}
                                entityName={t('page.hr_leaves.tab_balances')}
                                searchPlaceholder={balanceSearch}
                                filterFields={balanceFilterFields(
                                    balanceSearch,
                                )}
                                FormComponent={EmployeeLeaveBalanceFormDialog}
                                createPermission="hr_leave.create"
                                editPermission="hr_leave.edit"
                                deletePermission="hr_leave.delete"
                                getDeleteMessage={() =>
                                    t('page.hr_leaves.delete_message')
                                }
                            />
                        </TabsContent>
                        <TabsContent value="types">
                            <HrLeaveTabPanel<
                                LeaveType,
                                LeaveTypeRow,
                                LeaveTypeFormData
                            >
                                columns={typeColumns}
                                mapRow={(item) =>
                                    toLeaveTypeRow(item, {
                                        yes: t('page.hr_leaves.yes'),
                                        no: t('page.hr_leaves.no'),
                                        active: t('page.hr_leaves.active'),
                                        inactive: t('page.hr_leaves.inactive'),
                                    })
                                }
                                apiEndpoint="/api/leave-types"
                                queryKey={['leave-types']}
                                entityName={t('page.hr_leaves.tab_types')}
                                searchPlaceholder={typeSearch}
                                FormComponent={LeaveTypeFormDialog}
                                createPermission="hr_leave.create"
                                editPermission="hr_leave.edit"
                                deletePermission="hr_leave.delete"
                                getDeleteMessage={() =>
                                    t('page.hr_leaves.delete_message')
                                }
                            />
                        </TabsContent>
                    </Tabs>
                </div>
            </AppLayout>

            <LeaveRequestDetailDialog
                open={detailTarget !== null}
                item={detailTarget}
                onClose={() => setDetailTarget(null)}
            />
        </>
    );
}

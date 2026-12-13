import { reportConfigurationColumns } from '@/components/report-configurations/ReportConfigurationColumns';
import { createReportConfigurationFilterFields } from '@/components/report-configurations/ReportConfigurationFilters';
import { ReportConfigurationForm } from '@/components/report-configurations/ReportConfigurationForm';
import { ReportConfigurationViewModal } from '@/components/report-configurations/ReportConfigurationViewModal';
import { type ReportConfiguration } from '@/types/report-configuration';
import { createComplexEntityConfig } from './shared';

export const reportConfigurationConfig =
    createComplexEntityConfig<ReportConfiguration>({
        entityName: 'Report Configuration',
        entityNameKey: 'menu.report_configuration',
        entityNamePlural: 'Report Configurations',
        description:
            'Settings that define how each report is generated and displayed.',
        apiEndpoint: '/api/report-configurations',
        permissionPrefix: 'report_configuration',
        exportEndpoint: '/api/report-configurations/export',
        queryKey: ['report-configurations'],
        identifierKey: 'ulid',
        titleKey: 'page.report_configurations.title',
        descriptionKey: 'page.report_configurations.description',
        breadcrumbs: [
            {
                title: 'Report Configurations',
                titleKey: 'page.report_configurations.title',
                href: '/report-configurations',
            },
        ],
        initialFilters: { search: '', report_type: '', is_active: '' },
        columns: reportConfigurationColumns,
        filterFields: createReportConfigurationFilterFields(),
        formComponent: ReportConfigurationForm,
        formType: 'complex',
        entityNameForSearch: 'report configuration',
        viewModalComponent: ReportConfigurationViewModal,
        getDeleteMessage: (item: { name?: string }) =>
            `This action cannot be undone. This will permanently delete report configuration ${item.name}.`,
    });

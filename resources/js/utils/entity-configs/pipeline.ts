import { pipelineColumns } from '@/components/pipelines/PipelineColumns';
import { createPipelineFilterFields } from '@/components/pipelines/PipelineFilters';
import { PipelineForm } from '@/components/pipelines/PipelineForm';
import { PipelineViewModal } from '@/components/pipelines/PipelineViewModal';
import { type Pipeline } from '@/types/entity';
import { createComplexEntityConfig } from './shared';

export const pipelineConfig = createComplexEntityConfig<Pipeline>({
    entityName: 'Pipeline',
    entityNameKey: 'menu.pipeline',
    entityNamePlural: 'Pipelines',
    description: 'Workflow pipelines and the states entities move through.',
    titleKey: 'page.pipelines.title',
    descriptionKey: 'page.pipelines.description',
    apiEndpoint: '/api/pipelines',
    permissionPrefix: 'pipeline',
    exportEndpoint: '/api/pipelines/export',
    queryKey: ['pipelines'],
    identifierKey: 'ulid',
    breadcrumbs: [
        {
            title: 'Pipelines',
            titleKey: 'page.pipelines.title',
            href: '/pipelines',
        },
    ],
    initialFilters: { search: '', entity_type: '', is_active: '' },
    columns: pipelineColumns,
    filterFields: createPipelineFilterFields(),
    formComponent: PipelineForm,
    formType: 'complex',
    entityNameForSearch: 'pipeline',
    viewModalComponent: PipelineViewModal,
    getDeleteMessage: (item: { name?: string }) =>
        `This action cannot be undone. This will permanently delete the pipeline "${item.name}".`,
});

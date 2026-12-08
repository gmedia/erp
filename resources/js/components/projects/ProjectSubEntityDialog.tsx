'use client';

import EntityForm from '@/components/common/EntityForm';
import { PageBanner } from '@/components/common/PageBanner';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { useEffect, useState, type ReactNode } from 'react';
import type { FieldValues } from 'react-hook-form';
import {
    extractApiErrorMessage,
    useProjectChildMutations,
} from './project-mutations';

type ProjectChildResource = Parameters<typeof useProjectChildMutations>[1];

const SUB_ENTITY_I18N: Record<
    ProjectChildResource,
    {
        addTitle: string;
        editTitle: string;
        errorTitle: string;
        saveFailed: string;
    }
> = {
    members: {
        addTitle: 'page.projects.member.add_title',
        editTitle: 'page.projects.member.edit_title',
        errorTitle: 'page.projects.member.error_title',
        saveFailed: 'page.projects.member.save_failed',
    },
    milestones: {
        addTitle: 'page.projects.milestone.add_title',
        editTitle: 'page.projects.milestone.edit_title',
        errorTitle: 'page.projects.milestone.error_title',
        saveFailed: 'page.projects.milestone.save_failed',
    },
    tasks: {
        addTitle: 'page.projects.task.add_title',
        editTitle: 'page.projects.task.edit_title',
        errorTitle: 'page.projects.task.error_title',
        saveFailed: 'page.projects.task.save_failed',
    },
};

export interface ProjectSubEntityDialogProps<
    TFormData extends FieldValues,
    TEntity extends { ulid: string },
> {
    projectUlid: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity: TEntity | null;
    resource: ProjectChildResource;
    schema: unknown;
    getDefaults: (entity?: TEntity | null) => TFormData;
    buildPayload: (values: TFormData) => Record<string, unknown>;
    className?: string;
    errorTestId?: string;
    children: ReactNode;
}

/** Pembungkus dialog form sub-entitas proyek (anggota, milestone, tugas) beserta state error dan submit mutasi. */
export function ProjectSubEntityDialog<
    TFormData extends FieldValues,
    TEntity extends { ulid: string },
>({
    projectUlid,
    open,
    onOpenChange,
    entity,
    resource,
    schema,
    getDefaults,
    buildPayload,
    className,
    errorTestId,
    children,
}: Readonly<ProjectSubEntityDialogProps<TFormData, TEntity>>) {
    const { t } = useTranslation();
    const { save } = useProjectChildMutations(projectUlid, resource);
    const [apiError, setApiError] = useState<string | null>(null);
    const isEdit = entity !== null;
    const keys = SUB_ENTITY_I18N[resource];

    const form = useEntityForm<TFormData, TEntity>({
        schema,
        getDefaults,
        entity,
    });

    useEffect(() => {
        if (open) {
            setApiError(null);
            form.reset(getDefaults(entity));
        }
    }, [open, entity, form, getDefaults]);

    const handleSave = async (values: TFormData) => {
        setApiError(null);
        const payload = buildPayload(values);

        try {
            await save.mutateAsync({ ulid: entity?.ulid, payload });
            onOpenChange(false);
        } catch (error: unknown) {
            setApiError(extractApiErrorMessage(error) ?? t(keys.saveFailed));
        }
    };

    return (
        <EntityForm
            form={form}
            onSubmit={handleSave}
            open={open}
            onOpenChange={onOpenChange}
            title={isEdit ? t(keys.editTitle) : t(keys.addTitle)}
            submitLabel={isEdit ? t('common.update') : t('common.add')}
            isLoading={save.isPending}
            className={className}
        >
            {apiError ? (
                <div role="alert" data-testid={errorTestId}>
                    <PageBanner tone="destructive" title={t(keys.errorTitle)}>
                        {apiError}
                    </PageBanner>
                </div>
            ) : null}
            {children}
        </EntityForm>
    );
}

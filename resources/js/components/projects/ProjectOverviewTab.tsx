'use client';

import { ViewField } from '@/components/common/ViewField';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { formatDate } from '@/lib/utils';
import { handleApiError } from '@/utils/errorHandling';
import { useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { toast } from 'sonner';
import {
    attachmentFileName,
    ProjectAttachmentField,
} from './ProjectAttachmentField';
import { ProjectSection } from './ProjectChildParts';
import { ProjectMoney } from './ProjectMoney';
import { PROJECTS_ENDPOINT, PROJECTS_QUERY_KEY } from './project-api';
import type { ProjectItem, ProjectPermissions } from './project-types';

const dash = (value: string | null | undefined) => value || '-';
const date = (value: string | null) => (value ? formatDate(value) : '-');

/** Tab Dokumen & Ringkasan: detail kontrak + unggah lampiran (chunk upload, purpose `project_attachment`). */
export function ProjectOverviewTab({
    project,
    permissions,
}: Readonly<{ project: ProjectItem; permissions: ProjectPermissions }>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [uploadId, setUploadId] = useState('');
    const [saving, setSaving] = useState(false);

    const saveAttachment = async () => {
        setSaving(true);
        try {
            await axios.put(`${PROJECTS_ENDPOINT}/${project.ulid}`, {
                attachment_upload_id: uploadId,
            });
            await queryClient.invalidateQueries({
                queryKey: [...PROJECTS_QUERY_KEY, project.ulid],
            });
            setUploadId('');
            toast.success(t('page.projects.attachment.saved'));
        } catch (error: unknown) {
            handleApiError(error, t('page.projects.attachment.save_failed'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <div className="grid gap-4 lg:grid-cols-2">
            <ProjectSection
                testId="project-overview-card"
                title={t('page.projects.overview.title')}
                addLabel=""
            >
                <div className="grid gap-3 sm:grid-cols-2">
                    <ViewField
                        label={t('page.projects.form.customer')}
                        value={dash(project.customer?.name)}
                    />
                    <ViewField
                        label={t('page.projects.form.branch')}
                        value={dash(project.branch?.name)}
                    />
                    <ViewField
                        label={t('page.projects.form.project_manager')}
                        value={dash(project.project_manager?.name)}
                    />
                    <ViewField
                        label={t('page.projects.form.billing_type')}
                        value={t(
                            `page.projects.billing.${project.billing_type}`,
                        )}
                    />
                    <ViewField
                        label={t('page.projects.form.contract_value')}
                        value={
                            <ProjectMoney
                                value={project.contract_value}
                                currency={project.currency?.code}
                            />
                        }
                    />
                    <ViewField
                        label={t('page.projects.form.budget_amount')}
                        value={
                            <ProjectMoney
                                value={project.budget_amount}
                                currency={project.currency?.code}
                            />
                        }
                    />
                    <ViewField
                        label={t('page.projects.form.start_date')}
                        value={date(project.start_date)}
                    />
                    <ViewField
                        label={t('page.projects.form.target_end_date')}
                        value={date(project.target_end_date)}
                    />
                    <ViewField
                        label={t('page.projects.overview.sales_order')}
                        value={dash(project.sales_order?.order_number)}
                    />
                    <ViewField
                        label={t('page.projects.form.description')}
                        value={dash(project.description)}
                    />
                </div>
            </ProjectSection>

            <ProjectSection
                testId="project-documents-card"
                title={t('page.projects.attachment.title')}
                addLabel=""
            >
                <div className="space-y-3">
                    <ViewField
                        label={t('page.projects.attachment.current')}
                        value={dash(
                            attachmentFileName(project.attachment_path),
                        )}
                    />
                    {permissions.canEdit ? (
                        <>
                            <ProjectAttachmentField
                                key={project.attachment_path ?? 'none'}
                                onTokenChange={setUploadId}
                            />
                            <Button
                                size="sm"
                                disabled={uploadId === '' || saving}
                                onClick={() => void saveAttachment()}
                            >
                                {saving
                                    ? t('common.saving')
                                    : t('page.projects.attachment.save')}
                            </Button>
                        </>
                    ) : null}
                </div>
            </ProjectSection>
        </div>
    );
}

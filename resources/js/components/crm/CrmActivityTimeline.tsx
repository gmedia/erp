'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useForm } from 'react-hook-form';
import { toast } from 'sonner';
import * as z from 'zod';

import { DatePickerField } from '@/components/common/DatePickerField';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { TextareaField } from '@/components/common/TextareaField';
import { LabelText } from '@/components/common/TranslatedText';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Form } from '@/components/ui/form';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';

import {
    CRM_ACTIVITY_TYPES,
    crmEnumLabel,
    formatCrmDateTime,
    type CrmActivity,
    type CrmSubjectType,
} from './crm-helpers';
import { CrmStatusBadge } from './CrmStatusBadge';

const ACTIVITY_QUERY_KEY = 'crm-activities';

const activityFormSchema = z.object({
    activity_type: z.enum(CRM_ACTIVITY_TYPES),
    title: z.string().trim().min(1).max(255),
    description: z.string().max(5000).optional(),
    scheduled_at: z.string().optional(),
});

type ActivityFormValues = z.infer<typeof activityFormSchema>;

const activityTypeOptions = CRM_ACTIVITY_TYPES.map((type) => ({
    value: type,
    label: crmEnumLabel('activity_type', type),
}));

type CrmActivityTimelineProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    subjectType: CrmSubjectType;
    subjectUlid: string;
    subjectId: number;
    subjectTitle: string;
};

type ActivityListResponse = { data: CrmActivity[] };

/**
 * Linimasa aktivitas bersama untuk Lead & Peluang: daftar, tambah, dan tandai selesai.
 */
export function CrmActivityTimeline({
    open,
    onOpenChange,
    subjectType,
    subjectUlid,
    subjectId,
    subjectTitle,
}: Readonly<CrmActivityTimelineProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const [addOpen, setAddOpen] = useState(false);

    const { data, isLoading } = useQuery<ActivityListResponse>({
        queryKey: [ACTIVITY_QUERY_KEY, subjectType, subjectId],
        enabled: open,
        queryFn: async () => {
            const response = await axios.get('/api/crm-activities', {
                params: {
                    subject_type: subjectType,
                    subject_id: subjectId,
                    per_page: 100,
                },
            });

            return response.data;
        },
    });

    const refresh = () =>
        queryClient.invalidateQueries({ queryKey: [ACTIVITY_QUERY_KEY] });

    const completeMutation = useMutation({
        mutationFn: async (activity: CrmActivity) => {
            const response = await axios.post(
                `/api/crm-activities/${activity.ulid}/complete`,
            );

            return response.data;
        },
        onSuccess: () => {
            toast.success(t('page.crm_activities.completed_success'));
            void refresh();
        },
        onError: (error) => {
            handleApiError(error, t('page.crm_activities.complete_failed'));
        },
    });

    const activities = data?.data ?? [];

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="flex max-h-[90dvh] flex-col sm:max-w-[640px]">
                <DialogHeader>
                    <DialogTitle>
                        {t('page.crm_activities.timeline_title')}:{' '}
                        {subjectTitle}
                    </DialogTitle>
                </DialogHeader>

                <div className="flex items-center justify-between gap-2">
                    <p className="text-sm text-muted-foreground">
                        <LabelText
                            label={{
                                key: 'page.crm_activities.timeline_hint',
                                fallback:
                                    'Calls, meetings, emails, and tasks for this record.',
                            }}
                        />
                    </p>
                    {can('crm_activity.create') && (
                        <Button size="sm" onClick={() => setAddOpen(true)}>
                            <LabelText
                                label={{
                                    key: 'page.crm_activities.add',
                                    fallback: 'Add Activity',
                                }}
                            />
                        </Button>
                    )}
                </div>

                <div className="flex-1 space-y-2 overflow-y-auto">
                    {isLoading && (
                        <p className="text-sm text-muted-foreground">
                            <LabelText
                                label={{
                                    key: 'page.crm_activities.loading',
                                    fallback: 'Loading activities...',
                                }}
                            />
                        </p>
                    )}
                    {!isLoading && activities.length === 0 && (
                        <p className="text-sm text-muted-foreground">
                            <LabelText
                                label={{
                                    key: 'page.crm_activities.empty',
                                    fallback: 'No activities recorded yet.',
                                }}
                            />
                        </p>
                    )}
                    <ol className="space-y-2">
                        {activities.map((activity) => (
                            <li
                                key={activity.ulid}
                                className="rounded-md border p-3"
                            >
                                <div className="flex flex-wrap items-center gap-2">
                                    <CrmStatusBadge
                                        group="activity_type"
                                        value={activity.activity_type}
                                    />
                                    <CrmStatusBadge
                                        group="activity_status"
                                        value={activity.status}
                                    />
                                    <span className="font-medium">
                                        {activity.title}
                                    </span>
                                </div>
                                {activity.description && (
                                    <p className="mt-1 text-sm whitespace-pre-line">
                                        {activity.description}
                                    </p>
                                )}
                                <div className="mt-2 flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
                                    <span>
                                        {formatCrmDateTime(
                                            activity.scheduled_at,
                                        )}
                                        {' · '}
                                        {activity.assignee?.name ?? '-'}
                                    </span>
                                    {activity.status === 'planned' &&
                                        can('crm_activity.edit') && (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                disabled={
                                                    completeMutation.isPending
                                                }
                                                onClick={() =>
                                                    completeMutation.mutate(
                                                        activity,
                                                    )
                                                }
                                            >
                                                <LabelText
                                                    label={{
                                                        key: 'page.crm_activities.complete',
                                                        fallback:
                                                            'Mark Complete',
                                                    }}
                                                />
                                            </Button>
                                        )}
                                </div>
                            </li>
                        ))}
                    </ol>
                </div>

                <DialogFooter>
                    <Button
                        variant="outline"
                        onClick={() => onOpenChange(false)}
                    >
                        <LabelText
                            label={{ key: 'common.close', fallback: 'Close' }}
                        />
                    </Button>
                </DialogFooter>

                {addOpen && (
                    <CrmActivityFormDialog
                        open={addOpen}
                        onOpenChange={setAddOpen}
                        subjectType={subjectType}
                        subjectUlid={subjectUlid}
                        onSaved={refresh}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}

type CrmActivityFormDialogProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    subjectType: CrmSubjectType;
    subjectUlid: string;
    onSaved: () => Promise<unknown>;
};

function CrmActivityFormDialog({
    open,
    onOpenChange,
    subjectType,
    subjectUlid,
    onSaved,
}: Readonly<CrmActivityFormDialogProps>) {
    const { t } = useTranslation();
    const form = useForm<ActivityFormValues>({
        resolver: zodResolver(activityFormSchema),
        defaultValues: {
            activity_type: 'call',
            title: '',
            description: '',
            scheduled_at: '',
        },
    });

    const createMutation = useMutation({
        mutationFn: async (values: ActivityFormValues) => {
            const response = await axios.post('/api/crm-activities', {
                subject_type: subjectType,
                subject_ulid: subjectUlid,
                activity_type: values.activity_type,
                title: values.title,
                description: values.description || null,
                scheduled_at: values.scheduled_at || null,
            });

            return response.data;
        },
        onSuccess: () => {
            toast.success(t('page.crm_activities.created_success'));
            form.reset();
            onOpenChange(false);
            void onSaved();
        },
        onError: (error) => {
            handleApiError(error, t('page.crm_activities.create_failed'));
        },
    });

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-[520px]">
                <DialogHeader>
                    <DialogTitle>
                        <LabelText
                            label={{
                                key: 'page.crm_activities.add',
                                fallback: 'Add Activity',
                            }}
                        />
                    </DialogTitle>
                </DialogHeader>
                <Form {...form}>
                    <form
                        className="space-y-3"
                        onSubmit={form.handleSubmit((values) =>
                            createMutation.mutate(values),
                        )}
                    >
                        <SelectField
                            name="activity_type"
                            label={{
                                key: 'form_fields.crm_activities.activity_type',
                                fallback: 'Activity Type',
                            }}
                            options={activityTypeOptions}
                        />
                        <InputField
                            name="title"
                            label={{
                                key: 'form_fields.crm_activities.title',
                                fallback: 'Title',
                            }}
                            placeholder={{
                                key: 'form_fields.crm_activities.title_placeholder',
                                fallback: 'Follow-up call on quotation',
                            }}
                        />
                        <TextareaField
                            name="description"
                            label={{
                                key: 'form_fields.crm_activities.description',
                                fallback: 'Description',
                            }}
                            rows={3}
                        />
                        <DatePickerField
                            name="scheduled_at"
                            label={{
                                key: 'form_fields.crm_activities.scheduled_at',
                                fallback: 'Scheduled Date',
                            }}
                        />
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => onOpenChange(false)}
                            >
                                <LabelText
                                    label={{
                                        key: 'common.cancel',
                                        fallback: 'Cancel',
                                    }}
                                />
                            </Button>
                            <Button
                                type="submit"
                                disabled={createMutation.isPending}
                            >
                                <LabelText
                                    label={{
                                        key: 'common.save',
                                        fallback: 'Save',
                                    }}
                                />
                            </Button>
                        </DialogFooter>
                    </form>
                </Form>
            </DialogContent>
        </Dialog>
    );
}

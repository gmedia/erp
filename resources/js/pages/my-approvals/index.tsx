import { notifyBudgetWarnings } from '@/components/budgets/BudgetCommitmentBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import { useVehicleLoanPageText } from '@/components/vehicle-loans/useVehicleLoanPageText';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { cn } from '@/lib/utils';
import { ApprovalRequest, ApprovalRequestStep } from '@/types/approval';
import { formatDateTimeByRegionalSettings } from '@/utils/date-format';
import { useToastTranslator } from '@/utils/i18nFallback';
import { vehicleTypeLabel } from '@/utils/vehicle-loan-vehicle-type';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { formatDistanceToNow, isValid, parseISO } from 'date-fns';
import { enUS, id as idLocale } from 'date-fns/locale';
import { Check, Clock, Eye, Loader2, UserRoundCheck, X } from 'lucide-react';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { Link } from 'react-router-dom';
import { toast } from 'sonner';

interface MyApprovalsResponse {
    pending: ApprovalRequestStep[];
    approved: ApprovalRequestStep[];
    rejected: ApprovalRequestStep[];
    all: ApprovalRequestStep[];
}

function shortApprovableType(approvableType: string): string {
    return approvableType.split('\\').pop() ?? approvableType;
}

function toSnakeCase(value: string): string {
    return value.replaceAll(/([a-z0-9])([A-Z])/g, '$1_$2').toLowerCase();
}

function formatApprovableTypeLabel(
    approvableType: string,
    t: (key: string) => string,
): string {
    const short = shortApprovableType(approvableType);
    const key = `entity_type.${toSnakeCase(short)}`;
    const translated = t(key);

    return translated === key
        ? short.replaceAll(/([a-z])([A-Z])/g, '$1 $2')
        : translated;
}

function documentTitle(
    step: ApprovalRequestStep,
    t: (key: string) => string,
): string {
    const approvable = step.request.approvable;
    if (approvable) {
        const name =
            (typeof approvable.name === 'string' && approvable.name.trim()) ||
            (typeof approvable.description === 'string' &&
                approvable.description.trim()) ||
            '';
        const code =
            (typeof approvable.asset_code === 'string' &&
                approvable.asset_code.trim()) ||
            (typeof approvable.pr_number === 'string' &&
                approvable.pr_number.trim()) ||
            (typeof approvable.po_number === 'string' &&
                approvable.po_number.trim()) ||
            '';
        if (code && name) {
            return `${code} · ${name}`;
        }
        if (name) {
            return name;
        }
        if (code) {
            return code;
        }
    }

    const stepName =
        step.flow_step?.name?.trim() || step.flowStep?.name?.trim();
    if (stepName) {
        return stepName;
    }

    return `${formatApprovableTypeLabel(
        step.request.approvable_type,
        t,
    )} #${step.request.approvable_id}`;
}

function formatSubmittedAt(
    submittedAt: string | null | undefined,
    locale: string,
): {
    relative: string;
    absolute: string;
} | null {
    if (!submittedAt) {
        return null;
    }
    const date = parseISO(submittedAt);
    if (!isValid(date)) {
        return null;
    }
    return {
        relative: formatDistanceToNow(date, {
            addSuffix: true,
            locale: locale === 'id' ? idLocale : enUS,
        }),
        absolute: formatDateTimeByRegionalSettings(date),
    };
}

function StatusBadge({ status }: Readonly<{ status: string }>) {
    const { t } = useTranslation();

    switch (status) {
        case 'pending':
            return (
                <Badge variant="warning" className="gap-1 font-normal">
                    <Clock className="h-3 w-3" />{' '}
                    {t('my_approvals.status_pending')}
                </Badge>
            );
        case 'approved':
            return (
                <Badge
                    variant="default"
                    className="gap-1 bg-success font-normal hover:bg-success"
                >
                    <Check className="h-3 w-3" />{' '}
                    {t('my_approvals.status_approved')}
                </Badge>
            );
        case 'rejected':
            return (
                <Badge variant="destructive" className="gap-1 font-normal">
                    <X className="h-3 w-3" />{' '}
                    {t('my_approvals.status_rejected')}
                </Badge>
            );
        default:
            return (
                <Badge variant="outline" className="font-normal">
                    {status}
                </Badge>
            );
    }
}

function DelegatedBadge() {
    const { t } = useTranslation();

    return (
        <Badge variant="outline" className="h-5 gap-1 px-1.5 font-normal">
            <UserRoundCheck className="h-3 w-3" />
            {t('my_approvals.delegated_badge')}
        </Badge>
    );
}

function TabCount({ count }: Readonly<{ count: number }>) {
    return (
        <span
            className={cn(
                'inline-flex min-w-5 shrink-0 items-center justify-center rounded-full px-1.5 py-0.5 text-[10px] font-semibold tabular-nums',
                'bg-muted text-muted-foreground group-data-[state=active]:bg-primary/15 group-data-[state=active]:text-primary',
            )}
        >
            {count}
        </span>
    );
}

interface AssignmentOption {
    id: number;
    label: string;
}

interface AssignmentOptions {
    drivers: AssignmentOption[];
    units: AssignmentOption[];
}

function RequestNumber({
    id,
    documentNumber,
}: Readonly<{ id: number | string; documentNumber?: string | null }>) {
    const { t } = useTranslation();

    return (
        <span className="font-mono text-[11px] text-muted-foreground tabular-nums">
            {documentNumber
                ? documentNumber
                : t('my_approvals.request_number', { id: String(id) })}
        </span>
    );
}

function LoadFailedAlert() {
    const { t } = useTranslation();

    return (
        <div className="rounded-md border border-destructive/30 bg-destructive/5 px-3 py-2.5 text-sm text-destructive">
            {t('my_approvals.load_failed')}
        </div>
    );
}

function DelegatedCount({ count }: Readonly<{ count: number }>) {
    const { t } = useTranslation();

    return (
        <span
            className="inline-flex items-center gap-0.5 text-[10px] text-muted-foreground"
            title={t('my_approvals.delegated_tooltip')}
        >
            <UserRoundCheck className="h-3 w-3" />
            {t('my_approvals.delegated_count', { count: String(count) })}
        </span>
    );
}

// Ponsel: tab berukuran konten, padding konsisten, target 44px, scroll lokal
// hanya bila perlu. Gelap: `bg-accent` = track `bg-secondary`, jadi tab aktif
// memakai `bg-input`; `sm:` mengembalikan `bg-accent` agar desktop tak berubah.
const MY_APPROVALS_TABS_LIST_CLASS =
    'flex w-full flex-nowrap justify-start gap-1 overflow-x-auto p-1 group-data-[orientation=horizontal]/tabs:h-auto sm:grid sm:grid-cols-4 sm:gap-0 sm:overflow-visible sm:p-[3px] sm:group-data-[orientation=horizontal]/tabs:h-8 lg:w-[28rem]';

const MY_APPROVALS_TAB_TRIGGER_CLASS =
    'group min-h-11 flex-none gap-1.5 px-3 text-xs sm:min-h-0 sm:flex-1 sm:text-sm dark:data-[state=active]:bg-input sm:dark:data-[state=active]:bg-accent';

export default function MyApprovalsPage() {
    const { t, locale } = useTranslation();
    const tPage = useVehicleLoanPageText();
    const tToast = useToastTranslator('page_toast');
    const queryClient = useQueryClient();
    const [actionDialog, setActionDialog] = useState<{
        open: boolean;
        type: 'approve' | 'reject' | null;
        requestStep: ApprovalRequestStep | null;
        driverId: string;
        unitId: string;
        reviewNotes: string;
    }>({
        open: false,
        type: null,
        requestStep: null,
        driverId: '',
        unitId: '',
        reviewNotes: '',
    });
    const [comments, setComments] = useState('');
    const [processing, setProcessing] = useState(false);

    const { data, isLoading, error } = useQuery<MyApprovalsResponse>({
        queryKey: ['my-approvals'],
        queryFn: async () => {
            const response = await axios.get('/api/my-approvals');
            return response.data;
        },
    });

    const { data: assignmentOptions } = useQuery<AssignmentOptions>({
        queryKey: ['vehicle-loans', 'assignment-options'],
        queryFn: async () => {
            const response = await axios.get<{
                drivers: Array<{ id: number; name: string }>;
                units: Array<{
                    id: number;
                    plate_number: string;
                    vehicle_type: string;
                }>;
            }>('/api/vehicle-loans/assignment-options');
            return {
                drivers: response.data.drivers.map((d) => ({
                    id: d.id,
                    label: d.name,
                })),
                units: response.data.units.map((u) => ({
                    id: u.id,
                    label: `${u.plate_number} (${vehicleTypeLabel(
                        u.vehicle_type,
                        tPage,
                    )})`,
                })),
            };
        },
        staleTime: 5 * 60 * 1000,
    });

    const pending = data?.pending ?? [];
    const approved = data?.approved ?? [];
    const rejected = data?.rejected ?? [];
    const all = data?.all ?? [];
    const delegatedPendingCount = pending.filter(
        (step) => step.is_delegated,
    ).length;

    const isVehicleLoan = (step: ApprovalRequestStep | null): boolean =>
        shortApprovableType(step?.request.approvable_type ?? '') ===
        'VehicleLoan';

    const openActionDialog = (
        type: 'approve' | 'reject',
        step: ApprovalRequestStep,
    ) => {
        const approvable = step.request.approvable as
            { driver_id?: number; vehicle_unit_id?: number } | undefined;
        // Rejection must never touch vehicle/driver assignment, so only an
        // approval prefills (and later submits) the assignment review.
        const isApprove = type === 'approve';
        setActionDialog({
            open: true,
            type,
            requestStep: step,
            driverId:
                isApprove && approvable?.driver_id
                    ? String(approvable.driver_id)
                    : '',
            unitId:
                isApprove && approvable?.vehicle_unit_id
                    ? String(approvable.vehicle_unit_id)
                    : '',
            reviewNotes: '',
        });
        setComments('');
    };

    const handleAction = () => {
        if (!actionDialog.requestStep || !actionDialog.type) return;

        setProcessing(true);
        const approvalId = actionDialog.requestStep.request.ulid;
        const loanId =
            actionDialog.requestStep.request.approvable?.ulid ??
            actionDialog.requestStep.request.approvable_id;

        const submitDecision = async (): Promise<void> => {
            if (
                actionDialog.type === 'approve' &&
                isVehicleLoan(actionDialog.requestStep)
            ) {
                await axios.post(
                    `/api/vehicle-loans/${loanId}/review-assignment`,
                    {
                        driver_id: actionDialog.driverId
                            ? Number(actionDialog.driverId)
                            : null,
                        vehicle_unit_id: actionDialog.unitId
                            ? Number(actionDialog.unitId)
                            : null,
                        review_notes: actionDialog.reviewNotes || null,
                    },
                );
            }

            const response = await axios.post(
                `/api/my-approvals/${approvalId}/${actionDialog.type}`,
                { comments },
            );

            return response.data;
        };

        void submitDecision()
            .then((responseData) => {
                setActionDialog({
                    open: false,
                    type: null,
                    requestStep: null,
                    driverId: '',
                    unitId: '',
                    reviewNotes: '',
                });
                void queryClient.invalidateQueries({
                    queryKey: ['my-approvals'],
                });
                const isApprove = actionDialog.type === 'approve';
                toast.success(
                    tToast(
                        isApprove
                            ? 'approval_request_approved'
                            : 'approval_request_rejected',
                        isApprove
                            ? 'Request approved successfully'
                            : 'Request rejected successfully',
                    ),
                );
                if (isApprove) {
                    notifyBudgetWarnings(responseData);
                }
            })
            .catch((err) => {
                const isApprove = actionDialog.type === 'approve';
                toast.error(
                    tToast(
                        isApprove
                            ? 'approval_request_action_failed_approve'
                            : 'approval_request_action_failed_reject',
                        isApprove
                            ? 'Failed to approve request'
                            : 'Failed to reject request',
                    ),
                );
                console.error(err);
            })
            .finally(() => {
                setProcessing(false);
            });
    };

    const getDocUrl = (request: ApprovalRequest) => {
        const type = shortApprovableType(request.approvable_type);
        const id = request.approvable_id;
        const ulid = request.approvable?.ulid;

        if (type === 'Asset') {
            return `/assets/${ulid || id}`;
        }
        if (type === 'VehicleLoan') {
            return `/vehicle-loans/${ulid || id}`;
        }

        return '#';
    };

    let actionConfirmText = t('my_approvals.confirm_reject');
    if (processing) {
        actionConfirmText = t('my_approvals.processing');
    } else if (actionDialog.type === 'approve') {
        actionConfirmText = t('my_approvals.confirm_approve');
    }

    const showAssignmentReview =
        actionDialog.type === 'approve' &&
        isVehicleLoan(actionDialog.requestStep);

    const renderList = (
        items: ApprovalRequestStep[],
        isPendingTab: boolean = false,
    ) => {
        if (!items || items.length === 0) {
            return (
                <div className="flex flex-col items-center justify-center rounded-md border border-dashed bg-muted/15 px-4 py-8 text-center">
                    <Clock className="mb-2 h-8 w-8 text-muted-foreground/40" />
                    <h3 className="text-sm font-medium">
                        {t('my_approvals.empty_title')}
                    </h3>
                    <p className="mt-0.5 text-xs text-muted-foreground">
                        {t('my_approvals.empty_hint')}
                    </p>
                </div>
            );
        }

        return (
            <div className="space-y-2">
                {items.map((step: ApprovalRequestStep) => {
                    const typeLabel = formatApprovableTypeLabel(
                        step.request.approvable_type,
                        t,
                    );
                    const title = documentTitle(step, t);
                    const stepLabel =
                        step.flow_step?.name?.trim() ||
                        step.flowStep?.name?.trim() ||
                        null;
                    const submitted = formatSubmittedAt(
                        step.request.submitted_at,
                        locale,
                    );
                    const showStepUnderTitle =
                        Boolean(stepLabel) && stepLabel !== title;

                    return (
                        <Card
                            key={step.id}
                            className="border-border/80 shadow-none transition-colors hover:bg-muted/20"
                        >
                            <CardContent className="p-3 sm:p-3.5">
                                <div className="flex flex-col gap-2.5">
                                    <div className="flex flex-col items-start justify-between gap-2 sm:flex-row sm:items-start">
                                        <div className="min-w-0 flex-1 space-y-1">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <Badge
                                                    variant="outline"
                                                    className="h-5 border-border/70 px-1.5 text-[11px] font-medium tracking-normal text-foreground"
                                                >
                                                    {typeLabel}
                                                </Badge>
                                                <RequestNumber
                                                    id={
                                                        step.request
                                                            .approvable_id
                                                    }
                                                    documentNumber={
                                                        step.request
                                                            .document_number
                                                    }
                                                />
                                                <StatusBadge
                                                    status={step.status}
                                                />
                                                {step.is_delegated ? (
                                                    <DelegatedBadge />
                                                ) : null}
                                            </div>
                                            <h4 className="text-sm leading-snug font-semibold tracking-tight text-foreground">
                                                {title}
                                            </h4>
                                            {showStepUnderTitle ? (
                                                <p className="text-xs text-muted-foreground">
                                                    {t(
                                                        'my_approvals.step_prefix',
                                                        {
                                                            name:
                                                                stepLabel ?? '',
                                                        },
                                                    )}
                                                </p>
                                            ) : null}
                                            <div className="flex flex-wrap items-center gap-x-1.5 gap-y-0.5 text-xs text-muted-foreground">
                                                <span>
                                                    {t(
                                                        'my_approvals.submitted_by',
                                                        {
                                                            name:
                                                                step.request
                                                                    .submitter
                                                                    ?.name ||
                                                                t(
                                                                    'my_approvals.unknown',
                                                                ),
                                                        },
                                                    )}
                                                </span>
                                                {submitted ? (
                                                    <>
                                                        <span
                                                            aria-hidden
                                                            className="text-border"
                                                        >
                                                            ·
                                                        </span>
                                                        <time
                                                            dateTime={
                                                                step.request
                                                                    .submitted_at
                                                            }
                                                            title={
                                                                submitted.absolute
                                                            }
                                                        >
                                                            {submitted.relative}
                                                            <span className="text-muted-foreground/70">
                                                                {' '}
                                                                (
                                                                {
                                                                    submitted.absolute
                                                                }
                                                                )
                                                            </span>
                                                        </time>
                                                    </>
                                                ) : null}
                                            </div>
                                        </div>
                                        <div className="w-full sm:w-auto sm:shrink-0">
                                            <Button
                                                size="sm"
                                                variant="ghost"
                                                className="min-h-11 w-full px-2 sm:min-h-8 sm:w-auto"
                                                asChild
                                            >
                                                <Link
                                                    to={getDocUrl(step.request)}
                                                >
                                                    <Eye className="mr-1.5 h-3.5 w-3.5" />
                                                    {t('my_approvals.view_doc')}
                                                </Link>
                                            </Button>
                                        </div>
                                    </div>

                                    {isPendingTab && (
                                        <div className="flex w-full flex-wrap items-center gap-1.5 border-t border-border/60 pt-2">
                                            <Button
                                                size="sm"
                                                className="min-h-11 w-full rounded-full sm:min-h-8 sm:w-auto"
                                                onClick={() =>
                                                    openActionDialog(
                                                        'approve',
                                                        step,
                                                    )
                                                }
                                            >
                                                <Check className="mr-1 h-3.5 w-3.5" />
                                                {t(
                                                    'my_approvals.approve_button',
                                                )}
                                            </Button>
                                            <Button
                                                size="sm"
                                                variant="destructive-soft"
                                                className="min-h-11 w-full rounded-full text-foreground sm:min-h-8 sm:w-auto"
                                                onClick={() =>
                                                    openActionDialog(
                                                        'reject',
                                                        step,
                                                    )
                                                }
                                            >
                                                <X className="mr-1 h-3.5 w-3.5" />
                                                {t(
                                                    'my_approvals.reject_button',
                                                )}
                                            </Button>
                                        </div>
                                    )}
                                </div>
                            </CardContent>
                        </Card>
                    );
                })}
            </div>
        );
    };

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Dashboard', href: '/dashboard' },
                { title: t('menu.my_approvals'), href: '/my-approvals' },
            ]}
        >
            <Helmet>
                <title>
                    {t('menu.my_approvals')} -{' '}
                    {import.meta.env.VITE_APP_NAME || 'ERP'}
                </title>
            </Helmet>

            <div className="flex w-full flex-col gap-4 p-4 sm:p-5">
                <PageHeader
                    title={t('menu.my_approvals')}
                    description={t('page.my_approvals.description')}
                    meta={
                        !isLoading && !error ? (
                            <span>
                                {t('my_approvals.meta_summary', {
                                    pending: String(pending.length),
                                    approved: String(approved.length),
                                    rejected: String(rejected.length),
                                })}
                            </span>
                        ) : undefined
                    }
                />

                {isLoading && (
                    <div className="flex items-center gap-2 rounded-md border bg-card px-3 py-2.5 text-sm text-muted-foreground">
                        <Loader2 className="h-4 w-4 animate-spin" />
                        {t('my_approvals.loading')}
                    </div>
                )}

                {error && <LoadFailedAlert />}

                <Tabs defaultValue="pending" className="w-full gap-3">
                    <TabsList
                        scrollHint
                        className={MY_APPROVALS_TABS_LIST_CLASS}
                    >
                        <TabsTrigger
                            value="pending"
                            className={MY_APPROVALS_TAB_TRIGGER_CLASS}
                        >
                            {t('my_approvals.pending_tab')}
                            <TabCount count={pending.length} />
                            {delegatedPendingCount > 0 ? (
                                <DelegatedCount count={delegatedPendingCount} />
                            ) : null}
                        </TabsTrigger>
                        <TabsTrigger
                            value="approved"
                            className={MY_APPROVALS_TAB_TRIGGER_CLASS}
                        >
                            {t('my_approvals.approved_tab')}
                            <TabCount count={approved.length} />
                        </TabsTrigger>
                        <TabsTrigger
                            value="rejected"
                            className={MY_APPROVALS_TAB_TRIGGER_CLASS}
                        >
                            {t('my_approvals.rejected_tab')}
                            <TabCount count={rejected.length} />
                        </TabsTrigger>
                        <TabsTrigger
                            value="all"
                            className={MY_APPROVALS_TAB_TRIGGER_CLASS}
                        >
                            {t('my_approvals.all_tab')}
                            <TabCount count={all.length} />
                        </TabsTrigger>
                    </TabsList>

                    <TabsContent value="pending" className="mt-0">
                        {renderList(pending, true)}
                    </TabsContent>
                    <TabsContent value="approved" className="mt-0">
                        {renderList(approved, false)}
                    </TabsContent>
                    <TabsContent value="rejected" className="mt-0">
                        {renderList(rejected, false)}
                    </TabsContent>
                    <TabsContent value="all" className="mt-0">
                        {renderList(all, false)}
                    </TabsContent>
                </Tabs>
            </div>

            <Dialog
                open={actionDialog.open}
                onOpenChange={(open) =>
                    !open && setActionDialog({ ...actionDialog, open: false })
                }
            >
                <DialogContent className="sm:max-w-[425px]">
                    <DialogHeader>
                        <DialogTitle>
                            {actionDialog.type === 'approve'
                                ? t('my_approvals.dialog_approve_title')
                                : t('my_approvals.dialog_reject_title')}
                        </DialogTitle>
                        <DialogDescription>
                            {actionDialog.type === 'approve'
                                ? t('my_approvals.dialog_approve_description')
                                : t('my_approvals.dialog_reject_description')}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-4 py-4">
                        {showAssignmentReview && (
                            <div className="space-y-3 rounded-md border border-border/70 bg-muted/20 p-3">
                                <p className="text-xs font-medium text-muted-foreground">
                                    {t(
                                        'my_approvals.assignment_review_heading',
                                    )}
                                </p>
                                <div className="grid gap-2">
                                    <Label htmlFor="review_driver">
                                        {t('my_approvals.driver_label')}
                                    </Label>
                                    <Select
                                        value={actionDialog.driverId || 'none'}
                                        onValueChange={(value) =>
                                            setActionDialog((current) => ({
                                                ...current,
                                                driverId:
                                                    value === 'none'
                                                        ? ''
                                                        : value,
                                            }))
                                        }
                                    >
                                        <SelectTrigger
                                            id="review_driver"
                                            className="h-11 sm:h-8"
                                        >
                                            <SelectValue
                                                placeholder={t(
                                                    'my_approvals.unassigned_option',
                                                )}
                                            />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="none">
                                                {t(
                                                    'my_approvals.unassigned_option',
                                                )}
                                            </SelectItem>
                                            {assignmentOptions?.drivers.map(
                                                (driver) => (
                                                    <SelectItem
                                                        key={driver.id}
                                                        value={String(
                                                            driver.id,
                                                        )}
                                                    >
                                                        {driver.label}
                                                    </SelectItem>
                                                ),
                                            )}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="review_unit">
                                        {t('my_approvals.unit_label')}
                                    </Label>
                                    <Select
                                        value={actionDialog.unitId || 'none'}
                                        onValueChange={(value) =>
                                            setActionDialog((current) => ({
                                                ...current,
                                                unitId:
                                                    value === 'none'
                                                        ? ''
                                                        : value,
                                            }))
                                        }
                                    >
                                        <SelectTrigger
                                            id="review_unit"
                                            className="h-11 sm:h-8"
                                        >
                                            <SelectValue
                                                placeholder={t(
                                                    'my_approvals.unassigned_option',
                                                )}
                                            />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="none">
                                                {t(
                                                    'my_approvals.unassigned_option',
                                                )}
                                            </SelectItem>
                                            {assignmentOptions?.units.map(
                                                (unit) => (
                                                    <SelectItem
                                                        key={unit.id}
                                                        value={String(unit.id)}
                                                    >
                                                        {unit.label}
                                                    </SelectItem>
                                                ),
                                            )}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="review_notes">
                                        {t('my_approvals.review_notes_label')}
                                    </Label>
                                    <Textarea
                                        id="review_notes"
                                        value={actionDialog.reviewNotes}
                                        onChange={(e) =>
                                            setActionDialog((current) => ({
                                                ...current,
                                                reviewNotes: e.target.value,
                                            }))
                                        }
                                        rows={2}
                                    />
                                </div>
                            </div>
                        )}
                        <div className="grid gap-2">
                            <Label htmlFor="comments">
                                {t('my_approvals.comments_label')}{' '}
                                {actionDialog.type === 'reject' && (
                                    <span className="text-destructive">*</span>
                                )}
                            </Label>
                            <Textarea
                                id="comments"
                                placeholder={
                                    actionDialog.type === 'approve'
                                        ? t(
                                              'my_approvals.comments_optional_placeholder',
                                          )
                                        : t(
                                              'my_approvals.comments_reject_placeholder',
                                          )
                                }
                                value={comments}
                                onChange={(e) => setComments(e.target.value)}
                                className="col-span-3"
                            />
                        </div>
                    </div>

                    <DialogFooter>
                        <Button
                            variant="outline"
                            className="min-h-11 sm:min-h-8"
                            onClick={() =>
                                setActionDialog({
                                    ...actionDialog,
                                    open: false,
                                })
                            }
                            disabled={processing}
                        >
                            {t('my_approvals.cancel')}
                        </Button>
                        <Button
                            variant={
                                actionDialog.type === 'approve'
                                    ? 'default'
                                    : 'destructive'
                            }
                            className="min-h-11 sm:min-h-8"
                            onClick={handleAction}
                            disabled={
                                processing ||
                                (actionDialog.type === 'reject' &&
                                    comments.trim() === '')
                            }
                        >
                            {actionConfirmText}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}

'use client';

import { Link } from 'react-router-dom';

import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useTranslation } from '@/contexts/i18n-context';

import { StageBadge } from './RecruitmentBadges';
import {
    APPLICANT_TRANSITIONS,
    type ApplicantStage,
    type JobApplicant,
} from './types';

// Backend menolak `hired` lewat transisi; tahap itu hanya tercapai lewat konversi.
export function manualStageTargets(stage: ApplicantStage): ApplicantStage[] {
    return APPLICANT_TRANSITIONS[stage].filter((target) => target !== 'hired');
}

export function canConvertApplicant(applicant: JobApplicant): boolean {
    return (
        applicant.converted_employee_id === null &&
        applicant.stage !== 'rejected' &&
        applicant.stage !== 'withdrawn' &&
        applicant.stage !== 'hired'
    );
}

export function ApplicantDetailDialog({
    applicant,
    canEdit,
    isBusy,
    onClose,
    onTransition,
    convertOpen,
    onConvertOpenChange,
    onConfirmConvert,
}: Readonly<{
    applicant: JobApplicant;
    canEdit: boolean;
    isBusy: boolean;
    onClose: () => void;
    onTransition: (stage: ApplicantStage) => void;
    convertOpen: boolean;
    onConvertOpenChange: (open: boolean) => void;
    onConfirmConvert: () => void;
}>) {
    const { t } = useTranslation();
    const targets = manualStageTargets(applicant.stage);
    const convertible = canConvertApplicant(applicant);

    return (
        <>
            <Dialog open onOpenChange={(open) => !open && onClose()}>
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>{applicant.name}</DialogTitle>
                        <DialogDescription>{applicant.email}</DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-3 text-sm">
                        <div className="flex items-center gap-2">
                            <span className="text-muted-foreground">
                                {t('page.recruitment.stage')}:
                            </span>
                            <StageBadge stage={applicant.stage} />
                        </div>

                        <div>
                            <span className="text-muted-foreground">
                                {t('page.recruitment.resume')}:{' '}
                            </span>
                            <span>
                                {applicant.has_resume
                                    ? t('page.recruitment.has_resume')
                                    : t('page.recruitment.no_resume')}
                            </span>
                        </div>

                        {applicant.converted_employee_id !== null && (
                            <div data-testid="applicant-converted-employee">
                                <span className="text-muted-foreground">
                                    {t('page.recruitment.converted_employee')}
                                    :{' '}
                                </span>
                                <Link
                                    className="underline underline-offset-4"
                                    to="/employees"
                                >
                                    {t('page.recruitment.view_employee')}
                                </Link>
                            </div>
                        )}
                    </div>

                    {canEdit && targets.length > 0 && (
                        <div className="grid gap-2">
                            <span className="text-sm font-medium">
                                {t('page.recruitment.transition_title')}
                            </span>
                            <div className="flex flex-wrap gap-2">
                                {targets.map((target) => (
                                    <Button
                                        key={target}
                                        variant="outline"
                                        size="sm"
                                        disabled={isBusy}
                                        onClick={() => onTransition(target)}
                                    >
                                        {t('page.recruitment.move_to', {
                                            stage: t(
                                                `page.recruitment.stage_${target}`,
                                            ),
                                        })}
                                    </Button>
                                ))}
                            </div>
                        </div>
                    )}

                    <DialogFooter>
                        {canEdit && convertible && (
                            <Button
                                disabled={isBusy}
                                onClick={() => onConvertOpenChange(true)}
                            >
                                {t('page.recruitment.convert_to_employee')}
                            </Button>
                        )}
                        <Button variant="outline" onClick={onClose}>
                            {t('common.close')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <AlertDialog open={convertOpen} onOpenChange={onConvertOpenChange}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('page.recruitment.convert_title')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t('page.recruitment.convert_confirm', {
                                name: applicant.name,
                            })}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>
                            {t('common.cancel')}
                        </AlertDialogCancel>
                        <AlertDialogAction
                            onClick={onConfirmConvert}
                            disabled={isBusy}
                        >
                            {t('page.recruitment.convert_to_employee')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </>
    );
}

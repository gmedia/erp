'use client';

import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';

import { manualStageTargets } from './ApplicantDetailDialog';
import { StageBadge } from './RecruitmentBadges';
import { BOARD_STAGES, type ApplicantStage, type JobApplicant } from './types';

export function groupApplicantsByStage(
    applicants: readonly JobApplicant[],
): Record<ApplicantStage, JobApplicant[]> {
    const groups = Object.fromEntries(
        BOARD_STAGES.map((stage) => [stage, [] as JobApplicant[]]),
    ) as Record<ApplicantStage, JobApplicant[]>;

    for (const applicant of applicants) {
        groups[applicant.stage].push(applicant);
    }

    return groups;
}

export function PipelineBoard({
    applicants,
    canEdit,
    isBusy,
    onOpen,
    onTransition,
}: Readonly<{
    applicants: readonly JobApplicant[];
    canEdit: boolean;
    isBusy: boolean;
    onOpen: (applicant: JobApplicant) => void;
    onTransition: (applicant: JobApplicant, stage: ApplicantStage) => void;
}>) {
    const { t } = useTranslation();
    const groups = groupApplicantsByStage(applicants);

    return (
        <div
            className="flex gap-3 overflow-x-auto pb-2"
            data-testid="pipeline-board"
        >
            {BOARD_STAGES.map((stage) => (
                <section
                    key={stage}
                    className="flex w-64 shrink-0 flex-col gap-2 rounded-lg border bg-muted/30 p-3"
                    aria-label={t(`page.recruitment.stage_${stage}`)}
                    data-testid={`pipeline-column-${stage}`}
                >
                    <header className="flex items-center justify-between">
                        <StageBadge stage={stage} />
                        <span className="text-xs text-muted-foreground">
                            {groups[stage].length}
                        </span>
                    </header>

                    {groups[stage].map((applicant) => (
                        <article
                            key={applicant.ulid}
                            className="grid gap-2 rounded-md border bg-background p-3"
                            data-testid="pipeline-card"
                        >
                            <Button
                                variant="link"
                                className="h-auto justify-start p-0 text-left text-sm font-medium"
                                onClick={() => onOpen(applicant)}
                            >
                                {applicant.name}
                            </Button>

                            {canEdit && (
                                <div className="flex flex-wrap gap-1">
                                    {manualStageTargets(applicant.stage).map(
                                        (target) => (
                                            <Button
                                                key={target}
                                                variant="outline"
                                                size="sm"
                                                disabled={isBusy}
                                                onClick={() =>
                                                    onTransition(
                                                        applicant,
                                                        target,
                                                    )
                                                }
                                            >
                                                {t(
                                                    `page.recruitment.stage_${target}`,
                                                )}
                                            </Button>
                                        ),
                                    )}
                                </div>
                            )}
                        </article>
                    ))}
                </section>
            ))}
        </div>
    );
}

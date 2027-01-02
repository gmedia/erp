'use client';

import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { type BudgetRevision } from '@/types/budget';
import { handleApiError } from '@/utils/errorHandling';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';

interface BudgetRevisionReviewDialogProps {
    revision: BudgetRevision | null;
    mode: 'approve' | 'reject';
    onClose: () => void;
    onDone: () => void;
}

export function BudgetRevisionReviewDialog({
    revision,
    mode,
    onClose,
    onDone,
}: Readonly<BudgetRevisionReviewDialogProps>) {
    const { t } = useTranslation();
    const [notes, setNotes] = useState('');
    const [submitting, setSubmitting] = useState(false);

    useEffect(() => {
        if (revision === null) {
            setNotes('');
            setSubmitting(false);
        }
    }, [revision]);

    const handleSubmit = async () => {
        const budgetUlid = revision?.budget?.ulid ?? '';
        if (!revision || budgetUlid === '') {
            return;
        }

        setSubmitting(true);

        try {
            await axios.post(
                `/api/budgets/${budgetUlid}/revisions/${revision.ulid}/${mode}`,
                { review_notes: notes.trim() === '' ? null : notes.trim() },
            );
            toast.success(
                t(
                    mode === 'approve'
                        ? 'budgets.revision.approved'
                        : 'budgets.revision.rejected',
                ),
            );
            onDone();
            onClose();
        } catch (error) {
            handleApiError(error, t('budgets.revision.action_failed'));
        } finally {
            setSubmitting(false);
        }
    };

    const number = revision?.revision_number ?? '';
    const budgetName = revision?.budget?.name ?? '';

    return (
        <Dialog
            open={revision !== null}
            onOpenChange={(next) => {
                if (!next && !submitting) {
                    onClose();
                }
            }}
        >
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        {t(
                            mode === 'approve'
                                ? 'budgets.revision.approve_title'
                                : 'budgets.revision.reject_title',
                        )}
                    </DialogTitle>
                    <DialogDescription>
                        {t(
                            mode === 'approve'
                                ? 'budgets.revision.approve_description'
                                : 'budgets.revision.reject_description',
                            {
                                number: String(number),
                                budget: budgetName,
                            },
                        )}
                    </DialogDescription>
                </DialogHeader>

                <div className="grid gap-1.5">
                    <Label htmlFor="budget-revision-review-notes">
                        {t('budgets.revision.review_notes')}
                    </Label>
                    <Textarea
                        id="budget-revision-review-notes"
                        value={notes}
                        onChange={(event) => setNotes(event.target.value)}
                        placeholder={t(
                            'budgets.revision.review_notes_placeholder',
                        )}
                    />
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={onClose}
                        disabled={submitting}
                    >
                        {t('common.cancel')}
                    </Button>
                    <Button
                        type="button"
                        variant={
                            mode === 'approve' ? 'default' : 'destructive-soft'
                        }
                        onClick={() => void handleSubmit()}
                        disabled={submitting}
                    >
                        {submitting
                            ? t('common.saving')
                            : t(
                                  mode === 'approve'
                                      ? 'budgets.revision.confirm_approve'
                                      : 'budgets.revision.confirm_reject',
                              )}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

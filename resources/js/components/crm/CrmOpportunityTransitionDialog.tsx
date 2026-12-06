'use client';

import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { toast } from 'sonner';

import { LabelText } from '@/components/common/TranslatedText';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';

import {
    crmEnumLabel,
    type CrmOpportunity,
    type CrmOpportunityStage,
} from './crm-helpers';
import { CrmStatusBadge } from './CrmStatusBadge';

type CrmOpportunityTransitionDialogProps = {
    opportunity: CrmOpportunity;
    toStage: CrmOpportunityStage | null;
    onOpenChange: (open: boolean) => void;
};

/**
 * Pindah tahap. Target `lost` mewajibkan `lost_reason` (dikirim ke endpoint transition).
 */
export function CrmOpportunityTransitionDialog({
    opportunity,
    toStage,
    onOpenChange,
}: Readonly<CrmOpportunityTransitionDialogProps>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [lostReason, setLostReason] = useState('');

    const requiresReason = toStage === 'lost';
    const reasonMissing = requiresReason && lostReason.trim() === '';

    const transitionMutation = useMutation({
        mutationFn: async () => {
            const { data } = await axios.post(
                `/api/crm-opportunities/${opportunity.ulid}/transition`,
                {
                    to_stage: toStage,
                    lost_reason: requiresReason ? lostReason.trim() : null,
                },
            );

            return data;
        },
        onSuccess: () => {
            toast.success(t('page.crm_opportunities.transition_success'));
            setLostReason('');
            void queryClient.invalidateQueries({
                queryKey: ['crm-opportunities'],
            });
            onOpenChange(false);
        },
        onError: (error) => {
            handleApiError(
                error,
                t('page.crm_opportunities.transition_failed'),
            );
        },
    });

    return (
        <Dialog open={toStage !== null} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-[440px]">
                <DialogHeader>
                    <DialogTitle>
                        <LabelText
                            label={{
                                key: 'page.crm_opportunities.transition_title',
                                fallback: 'Move Stage',
                            }}
                        />
                    </DialogTitle>
                </DialogHeader>

                {toStage && (
                    <div className="space-y-4">
                        <p className="flex flex-wrap items-center gap-2 text-sm">
                            <span>{opportunity.title}</span>
                            <CrmStatusBadge group="stage" value={toStage} />
                        </p>
                        {requiresReason && (
                            <div className="space-y-2">
                                <Label htmlFor="crm-lost-reason">
                                    <LabelText
                                        label={{
                                            key: 'form_fields.crm_opportunities.lost_reason',
                                            fallback: 'Lost Reason',
                                        }}
                                    />
                                </Label>
                                <Input
                                    id="crm-lost-reason"
                                    maxLength={255}
                                    value={lostReason}
                                    onChange={(event) =>
                                        setLostReason(event.target.value)
                                    }
                                />
                            </div>
                        )}
                    </div>
                )}

                <DialogFooter>
                    <Button
                        variant="outline"
                        onClick={() => onOpenChange(false)}
                    >
                        <LabelText
                            label={{ key: 'common.cancel', fallback: 'Cancel' }}
                        />
                    </Button>
                    <Button
                        disabled={transitionMutation.isPending || reasonMissing}
                        onClick={() => transitionMutation.mutate()}
                    >
                        <LabelText label={crmEnumLabel('stage', toStage)} />
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

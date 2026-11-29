import { HelpHint } from '@/components/common/HelpHint';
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
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { Textarea } from '@/components/ui/textarea';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useTranslation } from '@/contexts/i18n-context';
import {
    PipelineState,
    PipelineTransition,
    useEntityPipeline,
} from '@/hooks/useEntityPipeline';
import * as LucideIcons from 'lucide-react';
import { Loader2 } from 'lucide-react';
import { useEffect, useState } from 'react';

interface Props {
    readonly entityType: string;
    readonly entityId: string | number;
    readonly onStateChange?: () => void; // Optional callback when state changes to refresh parent data
}

export function EntityStateActions({
    entityType,
    entityId,
    onStateChange,
}: Props) {
    const { stateData, loading, fetchState, executeTransition } =
        useEntityPipeline(entityType, entityId);
    const { t } = useTranslation();

    // Nama state/transisi berasal dari data pipeline (seeder), sehingga
    // diterjemahkan berdasarkan `code` dengan fallback ke nama data. State
    // memakai namespace `pipeline_state.*` agar tidak bertabrakan dengan
    // `status.*` umum (mis. status.maintenance ≠ pipeline "In Maintenance").
    const translateState = (state: PipelineState) => {
        const key = `pipeline_state.${state.code}`;
        const translated = t(key);

        return translated === key ? state.name : translated;
    };

    const translateTransition = (transition: PipelineTransition) => {
        const key = `pipeline_transition.${transition.code}`;
        const translated = t(key);

        return translated === key ? transition.name : translated;
    };

    const [selectedTransition, setSelectedTransition] =
        useState<PipelineTransition | null>(null);
    const [showConfirm, setShowConfirm] = useState(false);
    const [showCommentModal, setShowCommentModal] = useState(false);
    const [comment, setComment] = useState('');
    const [processing, setProcessing] = useState(false);

    useEffect(() => {
        void fetchState();
    }, [fetchState]);

    const handleActionClick = (transition: PipelineTransition) => {
        setSelectedTransition(transition);
        setComment('');

        if (transition.requires_comment) {
            setShowCommentModal(true);
        } else if (transition.requires_confirmation) {
            setShowConfirm(true);
        } else {
            void handleExecute(transition);
        }
    };

    const handleExecute = async (
        transition: PipelineTransition,
        confirmComment?: string,
    ) => {
        setProcessing(true);
        const success = await executeTransition(transition.id, confirmComment);
        setProcessing(false);

        if (success) {
            setShowConfirm(false);
            setShowCommentModal(false);
            if (onStateChange) onStateChange();
        }
    };

    if (loading && !stateData) {
        return <Skeleton className="h-8 w-64" />;
    }

    if (!stateData) {
        return null; // Don't render if no pipeline is configured for this entity
    }

    const { current_state, available_transitions } = stateData;

    // Dynamically render the icon
    const IconComponent =
        current_state.icon && current_state.icon in LucideIcons
            ? (
                  LucideIcons as unknown as Record<
                      string,
                      LucideIcons.LucideIcon
                  >
              )[current_state.icon]
            : null;

    return (
        <div className="flex flex-wrap items-center gap-3">
            <Badge
                variant="outline"
                className="rounded-md border px-3 font-medium md:py-1 md:text-sm"
                style={{
                    backgroundColor: `${current_state.color}15`,
                    color: current_state.color,
                    borderColor: `${current_state.color}40`,
                }}
            >
                <div className="flex items-center gap-1.5">
                    {IconComponent && <IconComponent className="h-3.5 w-3.5" />}
                    {translateState(current_state)}
                </div>
            </Badge>
            <HelpHint term="pipeline.state" className="max-sm:size-11" />

            {available_transitions && available_transitions.length > 0 && (
                <div className="ml-1 flex flex-wrap items-center gap-2 border-l pl-3">
                    <TooltipProvider>
                        {available_transitions.map((transition) => (
                            <Tooltip key={transition.id}>
                                <TooltipTrigger asChild>
                                    <div>
                                        <Button
                                            size="sm"
                                            variant={
                                                transition.is_allowed
                                                    ? 'default'
                                                    : 'secondary'
                                            }
                                            disabled={
                                                !transition.is_allowed ||
                                                processing
                                            }
                                            onClick={() =>
                                                handleActionClick(transition)
                                            }
                                            style={
                                                transition.is_allowed &&
                                                transition.to_state.color
                                                    ? {
                                                          backgroundColor:
                                                              transition
                                                                  .to_state
                                                                  .color,
                                                          color: 'white',
                                                      }
                                                    : undefined
                                            }
                                            className="h-11 min-h-11 cursor-pointer shadow-sm sm:h-8 sm:min-h-8"
                                        >
                                            {processing &&
                                                selectedTransition?.id ===
                                                    transition.id && (
                                                    <Loader2 className="mr-2 h-3.5 w-3.5 animate-spin" />
                                                )}
                                            {translateTransition(transition)}
                                        </Button>
                                    </div>
                                </TooltipTrigger>
                                {!transition.is_allowed && (
                                    <TooltipContent className="max-w-xs border-destructive/30 bg-destructive-soft text-xs text-destructive-foreground">
                                        <div className="mb-1 font-semibold text-destructive-foreground">
                                            Cannot execute:
                                        </div>
                                        <ul className="list-disc pl-3">
                                            {transition.rejection_reasons.map(
                                                (reason) => (
                                                    <li key={reason}>
                                                        {reason}
                                                    </li>
                                                ),
                                            )}
                                        </ul>
                                    </TooltipContent>
                                )}
                            </Tooltip>
                        ))}
                    </TooltipProvider>
                </div>
            )}

            {/* Confirmation Dialog */}
            <AlertDialog open={showConfirm} onOpenChange={setShowConfirm}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Confirm Action</AlertDialogTitle>
                        <AlertDialogDescription>
                            Are you sure you want to execute "
                            {selectedTransition?.name}"? This will change the
                            status to {selectedTransition?.to_state.name}.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel disabled={processing}>
                            Cancel
                        </AlertDialogCancel>
                        <AlertDialogAction
                            onClick={(e) => {
                                e.preventDefault();
                                if (selectedTransition)
                                    void handleExecute(selectedTransition);
                            }}
                            disabled={processing}
                            style={
                                selectedTransition?.to_state.color
                                    ? {
                                          backgroundColor:
                                              selectedTransition?.to_state
                                                  .color,
                                          color: 'white',
                                      }
                                    : undefined
                            }
                        >
                            {processing ? (
                                <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                            ) : null}
                            Confirm
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>

            {/* Comment Dialog */}
            <Dialog open={showCommentModal} onOpenChange={setShowCommentModal}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{selectedTransition?.name}</DialogTitle>
                        <DialogDescription>
                            Please provide a reason or comment for this action.
                            This is required.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-4 py-4">
                        <Textarea
                            placeholder="Enter your comment here..."
                            value={comment}
                            onChange={(e) => setComment(e.target.value)}
                            rows={4}
                            autoFocus
                        />
                    </div>
                    <DialogFooter>
                        <Button
                            variant="outline"
                            onClick={() => setShowCommentModal(false)}
                            disabled={processing}
                        >
                            Cancel
                        </Button>
                        <Button
                            disabled={comment.trim().length === 0 || processing}
                            onClick={() =>
                                selectedTransition &&
                                handleExecute(selectedTransition, comment)
                            }
                            style={
                                selectedTransition?.to_state.color
                                    ? {
                                          backgroundColor:
                                              selectedTransition?.to_state
                                                  .color,
                                          color: 'white',
                                      }
                                    : undefined
                            }
                        >
                            {processing ? (
                                <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                            ) : null}
                            Submit
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}

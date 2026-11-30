import {
    AuditTrailField,
    AuditTrailMetadataSnapshot,
} from '@/components/common/AuditTrailDetail';
import { EntityTypeLabel } from '@/components/common/EntityTypeLabel';
import { TranslatedText } from '@/components/common/TranslatedText';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { Badge } from '@/components/ui/badge';
import { ScrollArea } from '@/components/ui/scroll-area';
import {
    pipelineStateTranslationKey,
    pipelineTransitionTranslationKey,
} from '@/lib/status-badge';
import { formatDateTimeByRegionalSettings } from '@/utils/date-format';
import { PipelineAuditTrailItem } from './Columns';

interface DetailModalProps {
    item: PipelineAuditTrailItem | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}

export function DetailModal({
    item,
    open,
    onOpenChange,
}: Readonly<DetailModalProps>) {
    if (!item) return null;

    const fromStateKey = pipelineStateTranslationKey(item.from_state_code);
    const toStateKey = pipelineStateTranslationKey(item.to_state_code);
    const transitionKey = pipelineTransitionTranslationKey(
        item.transition_code,
    );

    const fromStateStyle = item.from_state_color
        ? {
              backgroundColor: item.from_state_color,
              color: '#fff',
              borderColor: item.from_state_color,
          }
        : undefined;
    const toStateStyle = item.to_state_color
        ? {
              backgroundColor: item.to_state_color,
              color: '#fff',
              borderColor: item.to_state_color,
          }
        : undefined;

    return (
        <ViewModalShell
            open={open}
            onClose={() => onOpenChange(false)}
            title="Audit Trail Detail"
            description="View complete transition details and metadata for this audit trail record."
            contentClassName="flex max-h-[90vh] max-w-3xl flex-col"
            hideFooter
        >
            <ScrollArea className="flex-1 pr-4">
                <div className="space-y-6">
                    <div className="flex items-center space-x-4 rounded-lg bg-muted/50 p-4">
                        <div className="flex-1 space-y-1">
                            <p className="text-sm font-medium text-muted-foreground">
                                From State
                            </p>
                            {item.from_state_name ? (
                                <Badge
                                    style={fromStateStyle}
                                    variant="outline"
                                    className="px-3 py-1 text-sm"
                                >
                                    {fromStateKey ? (
                                        <TranslatedText
                                            k={fromStateKey}
                                            fallback={item.from_state_name}
                                        />
                                    ) : (
                                        item.from_state_name
                                    )}
                                </Badge>
                            ) : (
                                <Badge
                                    variant="outline"
                                    className="px-3 py-1 text-sm"
                                >
                                    Initial
                                </Badge>
                            )}
                        </div>

                        <div className="flex-none px-4 text-center">
                            <div className="mb-1 text-sm font-medium text-muted-foreground">
                                {item.transition_name && transitionKey ? (
                                    <TranslatedText
                                        k={transitionKey}
                                        fallback={item.transition_name}
                                    />
                                ) : (
                                    item.transition_name || 'Direct Change'
                                )}
                            </div>
                            <div className="flex items-center justify-center">
                                <div className="relative h-[2px] w-24 bg-border">
                                    <div className="absolute top-1/2 right-0 translate-x-1/2 -translate-y-1/2 border-y-4 border-r-0 border-l-4 border-solid border-y-transparent border-l-border"></div>
                                </div>
                            </div>
                        </div>

                        <div className="flex-1 space-y-1">
                            <p className="text-sm font-medium text-muted-foreground">
                                To State
                            </p>
                            {item.to_state_name ? (
                                <Badge
                                    style={toStateStyle}
                                    variant="outline"
                                    className="px-3 py-1 text-sm"
                                >
                                    {toStateKey ? (
                                        <TranslatedText
                                            k={toStateKey}
                                            fallback={item.to_state_name}
                                        />
                                    ) : (
                                        item.to_state_name
                                    )}
                                </Badge>
                            ) : (
                                <span className="text-sm text-muted-foreground">
                                    -
                                </span>
                            )}
                        </div>
                    </div>

                    <div className="grid grid-cols-2 gap-4">
                        <AuditTrailField
                            label="Entity Type"
                            value={
                                <EntityTypeLabel
                                    entityType={item.entity_type_short}
                                />
                            }
                            helperText={item.entity_type}
                        />
                        <AuditTrailField
                            label="Entity ID"
                            value={item.entity_id}
                        />
                        {item.pipeline_name && (
                            <AuditTrailField
                                className="col-span-2 space-y-1"
                                label="Pipeline"
                                value={item.pipeline_name}
                            />
                        )}
                        <AuditTrailField
                            label="Performed By"
                            value={item.performed_by_name}
                        />
                        <AuditTrailField
                            label="Date & Time"
                            value={formatDateTimeByRegionalSettings(
                                item.created_at,
                            )}
                        />
                        <AuditTrailField
                            label="IP Address"
                            value={item.ip_address || '-'}
                        />
                        <AuditTrailField
                            label="User Agent"
                            value={item.user_agent || '-'}
                            valueClassName="truncate text-sm font-medium"
                        />
                        <AuditTrailField
                            className="col-span-2 space-y-1"
                            label="Comment"
                            value={item.comment || '-'}
                            valueClassName="text-sm font-medium whitespace-pre-wrap"
                        />
                    </div>

                    <AuditTrailMetadataSnapshot metadata={item.metadata} />
                </div>
            </ScrollArea>
        </ViewModalShell>
    );
}

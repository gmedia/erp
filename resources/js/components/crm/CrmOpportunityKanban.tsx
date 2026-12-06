'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatCurrency, formatNumber } from '@/utils/formatters';

import {
    CRM_OPPORTUNITY_STAGES,
    crmEnumLabel,
    type CrmOpportunity,
    type CrmOpportunityStage,
} from './crm-helpers';

type CrmOpportunityKanbanProps = {
    items: CrmOpportunity[];
    canEdit: boolean;
    canActivity: boolean;
    onTransition: (
        opportunity: CrmOpportunity,
        toStage: CrmOpportunityStage,
    ) => void;
    onActivity: (opportunity: CrmOpportunity) => void;
};

/** Papan tahap peluang. Tombol pindah tahap hanya untuk tahap berikutnya yang sah dari server. */
export function CrmOpportunityKanban({
    items,
    canEdit,
    canActivity,
    onTransition,
    onActivity,
}: Readonly<CrmOpportunityKanbanProps>) {
    return (
        <div className="grid w-full min-w-0 grid-cols-1 gap-3 md:flex md:w-full md:max-w-full md:min-w-0 md:overflow-x-auto md:pb-2">
            {CRM_OPPORTUNITY_STAGES.map((stage) => {
                const columnItems = items.filter(
                    (item) => item.stage === stage,
                );

                return (
                    <Card
                        key={stage}
                        className="w-full gap-2 py-3 md:w-[270px] md:shrink-0"
                    >
                        <CardHeader className="px-3">
                            <CardTitle className="flex items-center justify-between text-sm">
                                <LabelText
                                    label={crmEnumLabel('stage', stage)}
                                />
                                <span className="text-muted-foreground tabular-nums">
                                    {formatNumber(columnItems.length)}
                                </span>
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-2 px-3">
                            {columnItems.length === 0 && (
                                <p className="text-xs text-muted-foreground">
                                    <LabelText
                                        label={{
                                            key: 'page.crm_opportunities.kanban_empty',
                                            fallback:
                                                'No opportunities in this stage.',
                                        }}
                                    />
                                </p>
                            )}
                            {columnItems.map((item) => (
                                <div
                                    key={item.ulid}
                                    className="space-y-2 rounded-md border bg-card p-3 text-sm"
                                >
                                    <div className="font-medium">
                                        {item.opportunity_number ?? '-'}
                                    </div>
                                    <div>{item.title}</div>
                                    <div className="text-xs text-muted-foreground">
                                        {item.customer?.name ??
                                            item.lead?.company_name ??
                                            '-'}
                                    </div>
                                    <div className="flex items-center justify-between text-xs">
                                        <span className="tabular-nums">
                                            {formatCurrency(
                                                item.expected_amount,
                                                {
                                                    currency: item.currency,
                                                },
                                            )}
                                        </span>
                                        <span className="tabular-nums">
                                            {formatNumber(item.probability)}%
                                        </span>
                                    </div>
                                    <div className="flex flex-wrap gap-1">
                                        {canEdit &&
                                            item.available_stages.map(
                                                (next) => (
                                                    <Button
                                                        key={next}
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() =>
                                                            onTransition(
                                                                item,
                                                                next,
                                                            )
                                                        }
                                                    >
                                                        <LabelText
                                                            label={crmEnumLabel(
                                                                'stage',
                                                                next,
                                                            )}
                                                        />
                                                    </Button>
                                                ),
                                            )}
                                        {canActivity && (
                                            <Button
                                                size="sm"
                                                variant="ghost"
                                                onClick={() => onActivity(item)}
                                            >
                                                <LabelText
                                                    label={{
                                                        key: 'page.crm_activities.open',
                                                        fallback:
                                                            'Activity Timeline',
                                                    }}
                                                />
                                            </Button>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </CardContent>
                    </Card>
                );
            })}
        </div>
    );
}

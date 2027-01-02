'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import { Plus, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { TARGET_TYPES, type SalesPromotion, type TargetType } from './types';

interface SalesPromotionTargetsSectionProps {
    promotion: SalesPromotion;
    canEdit: boolean;
    isSaving: boolean;
    onSaveTargets: (
        targets: Array<{ target_type: TargetType; target_id: number }>,
    ) => void;
}

export function SalesPromotionTargetsSection({
    promotion,
    canEdit,
    isSaving,
    onSaveTargets,
}: Readonly<SalesPromotionTargetsSectionProps>) {
    const { t } = useTranslation();
    const targets = promotion.targets ?? [];
    const defaultType: TargetType =
        promotion.applies_to === 'category' ? 'category' : 'product';
    const [addType, setAddType] = useState<TargetType>(defaultType);
    const [addTargetId, setAddTargetId] = useState('');
    const [addTargetLabel, setAddTargetLabel] = useState<string | undefined>();

    useEffect(() => {
        setAddType(defaultType);
        setAddTargetId('');
        setAddTargetLabel(undefined);
    }, [defaultType, promotion.ulid]);

    const matchingTargetCount =
        promotion.applies_to === 'all'
            ? targets.length
            : targets.filter(
                  (target) => target.target_type === promotion.applies_to,
              ).length;

    const removeTarget = (index: number) => {
        const next = targets
            .filter((_target, targetIndex) => targetIndex !== index)
            .map((target) => ({
                target_type: target.target_type,
                target_id: target.target_id,
            }));

        onSaveTargets(next);
    };

    const addTarget = () => {
        const targetId = Number.parseInt(addTargetId, 10);

        if (!Number.isFinite(targetId) || targetId <= 0) {
            return;
        }

        if (
            targets.some(
                (target) =>
                    target.target_type === addType &&
                    target.target_id === targetId,
            )
        ) {
            return;
        }

        onSaveTargets([
            ...targets.map((target) => ({
                target_type: target.target_type,
                target_id: target.target_id,
            })),
            { target_type: addType, target_id: targetId },
        ]);
        setAddTargetId('');
        setAddTargetLabel(undefined);
    };

    return (
        <Card className="gap-3 py-4">
            <CardHeader className="px-4">
                <CardTitle className="text-base">
                    {t('sales_promotions.targets.title')}
                </CardTitle>
                <CardDescription>
                    {t('sales_promotions.targets.description')}
                </CardDescription>
            </CardHeader>
            <CardContent className="space-y-4 px-4">
                {targets.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('sales_promotions.targets.empty')}
                    </p>
                ) : (
                    <ul className="space-y-2">
                        {targets.map((target, index) => {
                            const isLastMatching =
                                promotion.applies_to !== 'all' &&
                                target.target_type === promotion.applies_to &&
                                matchingTargetCount <= 1;

                            return (
                                <li
                                    key={`${target.target_type}-${target.target_id}`}
                                    className="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-secondary px-3 py-2"
                                >
                                    <div className="flex min-w-0 items-center gap-2">
                                        <Badge variant="info">
                                            {t(
                                                `sales_promotions.form.target_${target.target_type}`,
                                            )}
                                        </Badge>
                                        <span className="truncate text-sm font-medium">
                                            {target.target_name ??
                                                `#${target.target_id}`}
                                        </span>
                                        <span className="text-xs text-muted-foreground">
                                            #{target.target_id}
                                        </span>
                                    </div>
                                    {canEdit ? (
                                        <Button
                                            type="button"
                                            variant="destructive-soft"
                                            size="icon"
                                            disabled={
                                                isSaving || isLastMatching
                                            }
                                            aria-label={t(
                                                'sales_promotions.action.remove',
                                            )}
                                            title={
                                                isLastMatching
                                                    ? t(
                                                          'sales_promotions.form.target_required',
                                                      )
                                                    : undefined
                                            }
                                            onClick={() => removeTarget(index)}
                                        >
                                            <Trash2 className="size-3.5" />
                                        </Button>
                                    ) : null}
                                </li>
                            );
                        })}
                    </ul>
                )}

                {canEdit ? (
                    <div className="space-y-2 rounded-lg bg-secondary p-3">
                        <p className="text-sm font-medium">
                            {t('sales_promotions.targets.add_title')}
                        </p>
                        <div className="grid gap-2 sm:grid-cols-[10rem_1fr_auto] sm:items-end">
                            <div className="space-y-1">
                                <Label>
                                    {t('sales_promotions.targets.type')}
                                </Label>
                                <Select
                                    value={addType}
                                    onValueChange={(value) => {
                                        setAddType(value as TargetType);
                                        setAddTargetId('');
                                        setAddTargetLabel(undefined);
                                    }}
                                >
                                    <SelectTrigger>
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {TARGET_TYPES.map((type) => (
                                            <SelectItem key={type} value={type}>
                                                {t(
                                                    `sales_promotions.form.target_${type}`,
                                                )}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="min-w-0 space-y-1">
                                <Label>
                                    {t('sales_promotions.targets.target')}
                                </Label>
                                <AsyncSelect<{ id: number; name: string }>
                                    key={addType}
                                    label={t('sales_promotions.targets.target')}
                                    value={
                                        addTargetId === ''
                                            ? undefined
                                            : addTargetId
                                    }
                                    onValueChange={setAddTargetId}
                                    onItemSelect={(item) =>
                                        setAddTargetLabel(item.name)
                                    }
                                    initialLabel={addTargetLabel}
                                    url={
                                        addType === 'category'
                                            ? '/api/product-categories'
                                            : '/api/products'
                                    }
                                    placeholder={t(
                                        addType === 'category'
                                            ? 'sales_promotions.form.select_category'
                                            : 'sales_promotions.form.select_product',
                                    )}
                                />
                            </div>
                            <Button
                                type="button"
                                variant="secondary"
                                disabled={isSaving || addTargetId === ''}
                                onClick={addTarget}
                            >
                                <Plus className="size-3.5" />
                                {t('sales_promotions.action.add')}
                            </Button>
                        </div>
                    </div>
                ) : null}
            </CardContent>
        </Card>
    );
}

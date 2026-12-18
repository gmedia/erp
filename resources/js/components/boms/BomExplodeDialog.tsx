'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { LabelText } from '@/components/common/TranslatedText';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { JointOutputsPanel } from '@/components/manufacturing/JointOutputsPanel';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import { useDebounce } from '@/hooks/useDebounce';
import axiosInstance from '@/lib/axios';
import type {
    BomExplodeResult,
    BomItem,
    BomVersionItem,
} from '@/types/manufacturing-bom';
import { parseApiError } from '@/utils/errorHandling';
import { useQuery } from '@tanstack/react-query';
import { useMemo, useState } from 'react';
import { BomCostSummary } from './BomCostSummary';
import { BomExplodeTree } from './BomExplodeTree';
import { BomVersionStatusBadge } from './BomVersionBadge';
import {
    BOM_API_ENDPOINT,
    QUANTITY_PATTERN,
    findActiveVersion,
    findDisplayVersion,
    sortedVersions,
} from './bom-helpers';
import type { BomVersionActions } from './useBomVersionActions';

interface BomExplodeDialogProps {
    bom: BomItem | null;
    actions: BomVersionActions;
    canCreate: boolean;
    canEdit: boolean;
    onClose: () => void;
}

interface WarehouseOption {
    id: number;
    name: string;
}

function ExplodeBody({
    bom,
    actions,
    canCreate,
    canEdit,
}: Readonly<
    Omit<BomExplodeDialogProps, 'bom' | 'onClose'> & { bom: BomItem }
>) {
    const { t } = useTranslation();
    const [versionUlid, setVersionUlid] = useState<string | null>(null);
    const [quantity, setQuantity] = useState('1');
    const [warehouseId, setWarehouseId] = useState('');
    const debouncedQuantity = useDebounce(quantity, 400);

    const versions = useMemo(() => sortedVersions(bom), [bom]);
    const version: BomVersionItem | null =
        versions.find((item) => item.ulid === versionUlid) ??
        findDisplayVersion(bom);
    const quantityValid =
        QUANTITY_PATTERN.test(quantity) && Number(quantity) > 0;
    const debouncedValid =
        QUANTITY_PATTERN.test(debouncedQuantity) &&
        Number(debouncedQuantity) > 0;
    const queryQuantity =
        quantityValid && debouncedValid ? debouncedQuantity : null;

    const query = useQuery<BomExplodeResult>({
        queryKey: [
            'boms',
            'explode',
            bom.ulid,
            version?.ulid,
            queryQuantity,
            warehouseId,
            version?.lines.length,
            version?.status,
        ],
        enabled: version !== null && queryQuantity !== null,
        retry: false,
        queryFn: async () => {
            const response = await axiosInstance.get(
                `${BOM_API_ENDPOINT}/${bom.ulid}/explode`,
                {
                    params: {
                        version_ulid: version?.ulid,
                        quantity: queryQuantity,
                        ...(warehouseId ? { warehouse_id: warehouseId } : {}),
                    },
                },
            );

            return response.data.data as BomExplodeResult;
        },
    });

    const errorMessage = query.error
        ? parseApiError(query.error).message
        : null;
    const activeVersion = findActiveVersion(bom);

    return (
        <div className="space-y-3" data-testid="bom-explode">
            <div className="grid gap-3 md:grid-cols-3">
                <div className="space-y-1.5">
                    <Label htmlFor="bom-version-select">
                        {t('page.boms.explode.version')}
                    </Label>
                    <Select
                        value={version?.ulid ?? ''}
                        onValueChange={setVersionUlid}
                    >
                        <SelectTrigger
                            id="bom-version-select"
                            aria-label={t('page.boms.explode.version')}
                            className="w-full"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {versions.map((item) => (
                                <SelectItem key={item.ulid} value={item.ulid}>
                                    {`v${item.version_number} · ${t(`page.boms.status.${item.status}`)}`}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>
                <div className="space-y-1.5">
                    <Label htmlFor="bom-target-quantity">
                        {t('page.boms.explode.target_quantity')}
                    </Label>
                    <Input
                        id="bom-target-quantity"
                        inputMode="decimal"
                        value={quantity}
                        aria-invalid={!quantityValid}
                        onChange={(event) => setQuantity(event.target.value)}
                    />
                    {quantityValid ? null : (
                        <p className="text-xs text-destructive">
                            {t('validation.bom.quantity_invalid')}
                        </p>
                    )}
                </div>
                <div className="space-y-1.5">
                    <Label>{t('page.boms.explode.warehouse')}</Label>
                    <AsyncSelect<WarehouseOption>
                        url="/api/warehouses"
                        value={warehouseId || undefined}
                        onValueChange={setWarehouseId}
                        label={t('page.boms.explode.warehouse')}
                        placeholder={t('page.boms.explode.any_warehouse')}
                        leadingOption={{
                            value: '',
                            label: t('page.boms.explode.any_warehouse'),
                        }}
                    />
                </div>
            </div>

            {version ? (
                <div className="flex flex-wrap items-center gap-2">
                    <BomVersionStatusBadge status={version.status} />
                    {canCreate ? (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={actions.busy}
                            onClick={() => {
                                void actions.run('clone', bom, version);
                            }}
                        >
                            {t('page.boms.action.clone')}
                        </Button>
                    ) : null}
                    {canEdit && version.status !== 'active' ? (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={
                                actions.busy || version.lines.length === 0
                            }
                            onClick={() =>
                                actions.request('activate', bom, version)
                            }
                        >
                            {t('page.boms.action.activate')}
                        </Button>
                    ) : null}
                    {canEdit && version.status === 'active' ? (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={actions.busy}
                            onClick={() =>
                                actions.request('archive', bom, version)
                            }
                        >
                            {t('page.boms.action.archive')}
                        </Button>
                    ) : null}
                    {activeVersion === null && version.status !== 'active' ? (
                        <span className="text-xs text-muted-foreground">
                            {t('page.boms.explode.no_active_hint')}
                        </span>
                    ) : null}
                </div>
            ) : null}

            {errorMessage ? (
                <Alert
                    variant="destructive"
                    role="alert"
                    data-testid="bom-explode-error"
                >
                    <AlertDescription>{errorMessage}</AlertDescription>
                </Alert>
            ) : null}

            {query.isLoading ? <Skeleton className="h-40 w-full" /> : null}

            {query.data && !errorMessage ? (
                <>
                    <BomExplodeTree tree={query.data.tree} />
                    <BomCostSummary result={query.data} />
                </>
            ) : null}

            {version ? (
                <JointOutputsPanel mode="bom-version" ulid={version.ulid} />
            ) : null}
        </div>
    );
}

/** Dialog penguraian komponen BOM multi-level + roll-up biaya, dengan pemilih versi dan aksi versi. */
export function BomExplodeDialog({
    bom,
    actions,
    canCreate,
    canEdit,
    onClose,
}: Readonly<BomExplodeDialogProps>) {
    if (!bom) {
        return null;
    }

    return (
        <ViewModalShell
            open
            onClose={onClose}
            contentClassName="sm:max-w-5xl"
            title={
                <>
                    {bom.code} · {bom.finished_product.name}
                </>
            }
            description={
                <LabelText
                    label={{
                        key: 'page.boms.explode.description',
                        fallback:
                            'Multi-level component explosion and cost roll-up.',
                    }}
                />
            }
        >
            <ExplodeBody
                key={bom.ulid}
                bom={bom}
                actions={actions}
                canCreate={canCreate}
                canEdit={canEdit}
            />
        </ViewModalShell>
    );
}

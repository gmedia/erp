'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Loader2, PackagePlus } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { toast } from 'sonner';

export type LowStockAlert = {
    id: number;
    ulid: string;
    branch_id: number | null;
    warehouse_id: number;
    product_id: number;
    min_qty: string;
    branch: { id: number; name: string } | null;
    warehouse: { id: number; name: string; code: string } | null;
    product: { id: number; name: string; code: string } | null;
    on_hand_qty: string;
    reserved_qty: string;
    available_to_promise: string;
    shortfall_qty: string;
    suggested_reorder_qty: string;
};

type GeneratePurchaseRequestResponse = {
    data: { id: number; pr_number: string };
};

const LOW_STOCK_KEY = ['warehouse-reorder-points', 'low-stock'];

export function useLowStockAlerts(enabled = true) {
    return useQuery<LowStockAlert[]>({
        queryKey: LOW_STOCK_KEY,
        enabled,
        retry: false,
        queryFn: async () => {
            const response = await axios.get(
                '/api/warehouse-reorder-points/low-stock',
            );
            return (response.data.data ?? []) as LowStockAlert[];
        },
    });
}

export function LowStockTab() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const navigate = useNavigate();
    const canCreatePr = can('purchase_request.create');
    const { data: alerts = [], isLoading } = useLowStockAlerts();

    const [selected, setSelected] = useState<Record<string, boolean>>({});
    const [quantities, setQuantities] = useState<Record<string, string>>({});

    const selectedAlerts = useMemo(
        () => alerts.filter((alert) => selected[alert.ulid]),
        [alerts, selected],
    );
    const selectedBranchIds = new Set(
        selectedAlerts.map((alert) => alert.branch_id ?? 0),
    );
    const isMultiBranch = selectedBranchIds.size > 1;
    const canSubmit =
        canCreatePr && selectedAlerts.length > 0 && !isMultiBranch;

    const generateMutation = useMutation({
        mutationFn: async () => {
            const response = await axios.post<GeneratePurchaseRequestResponse>(
                '/api/warehouse-reorder-points/generate-purchase-request',
                {
                    items: selectedAlerts.map((alert) => ({
                        reorder_point_ulid: alert.ulid,
                        quantity:
                            quantities[alert.ulid] ??
                            alert.suggested_reorder_qty,
                    })),
                },
            );
            return response.data.data;
        },
        onSuccess: (purchaseRequest) => {
            toast.success(
                t('page.reorder_points.generate_pr_success', {
                    pr_number: purchaseRequest.pr_number,
                }),
                {
                    action: {
                        label: t('page.reorder_points.view_purchase_requests'),
                        onClick: () => {
                            void navigate('/purchase-requests');
                        },
                    },
                },
            );
            setSelected({});
            setQuantities({});
            void queryClient.invalidateQueries({ queryKey: LOW_STOCK_KEY });
        },
        onError: (error) => {
            toast.error(handleApiError(error, 'Create Draft PR').message);
        },
    });

    const toggle = (ulid: string, checked: boolean) =>
        setSelected((prev) => ({ ...prev, [ulid]: checked }));

    if (isLoading) {
        return (
            <div className="flex items-center justify-center py-10">
                <Loader2 className="h-6 w-6 animate-spin text-muted-foreground" />
            </div>
        );
    }

    if (alerts.length === 0) {
        return (
            <p className="py-10 text-center text-sm text-muted-foreground">
                <LabelText
                    label={{
                        key: 'page.reorder_points.no_low_stock',
                        fallback: 'No low-stock alerts.',
                    }}
                />
            </p>
        );
    }

    return (
        <div className="flex flex-col gap-3">
            <p className="text-sm text-muted-foreground">
                <LabelText
                    label={{
                        key: 'page.reorder_points.low_stock_description',
                        fallback:
                            'Products whose available-to-promise stock is at or below the minimum. Select items to create a draft purchase request.',
                    }}
                />
            </p>

            {isMultiBranch && (
                <p className="text-sm text-warning">
                    <LabelText
                        label={{
                            key: 'page.reorder_points.single_branch_only',
                            fallback:
                                'Select items from one branch only. Each purchase request covers a single branch.',
                        }}
                    />
                </p>
            )}

            <div className="hidden md:block">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead className="w-10" />
                            <TableHead>
                                <LabelText
                                    label={{
                                        key: 'page.reorder_points.product',
                                        fallback: 'Product',
                                    }}
                                />
                            </TableHead>
                            <TableHead>
                                <LabelText
                                    label={{
                                        key: 'page.reorder_points.warehouse',
                                        fallback: 'Warehouse',
                                    }}
                                />
                            </TableHead>
                            <TableHead className="text-right">
                                <LabelText
                                    label={{
                                        key: 'page.reorder_points.on_hand',
                                        fallback: 'On Hand',
                                    }}
                                />
                            </TableHead>
                            <TableHead className="text-right">
                                <LabelText
                                    label={{
                                        key: 'page.reorder_points.reserved',
                                        fallback: 'Reserved',
                                    }}
                                />
                            </TableHead>
                            <TableHead className="text-right">
                                <LabelText
                                    label={{
                                        key: 'page.reorder_points.atp',
                                        fallback: 'Available to Promise',
                                    }}
                                />
                            </TableHead>
                            <TableHead className="text-right">
                                <LabelText
                                    label={{
                                        key: 'page.reorder_points.min_qty',
                                        fallback: 'Min Qty',
                                    }}
                                />
                            </TableHead>
                            <TableHead className="text-right">
                                <LabelText
                                    label={{
                                        key: 'page.reorder_points.shortfall',
                                        fallback: 'Shortfall',
                                    }}
                                />
                            </TableHead>
                            <TableHead className="w-32">
                                <LabelText
                                    label={{
                                        key: 'page.reorder_points.quantity',
                                        fallback: 'Quantity',
                                    }}
                                />
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {alerts.map((alert) => (
                            <TableRow key={alert.ulid}>
                                <TableCell>
                                    <Checkbox
                                        aria-label={t(
                                            'page.reorder_points.select_item',
                                        )}
                                        checked={Boolean(selected[alert.ulid])}
                                        onCheckedChange={(value) =>
                                            toggle(alert.ulid, value === true)
                                        }
                                    />
                                </TableCell>
                                <TableCell>
                                    <div className="font-medium">
                                        {alert.product?.name}
                                    </div>
                                    <div className="text-xs text-muted-foreground">
                                        {alert.product?.code}
                                    </div>
                                </TableCell>
                                <TableCell>
                                    <div>{alert.warehouse?.name}</div>
                                    <div className="text-xs text-muted-foreground">
                                        {alert.branch?.name}
                                    </div>
                                </TableCell>
                                <TableCell className="text-right">
                                    {alert.on_hand_qty}
                                </TableCell>
                                <TableCell className="text-right">
                                    {alert.reserved_qty}
                                </TableCell>
                                <TableCell className="text-right">
                                    {alert.available_to_promise}
                                </TableCell>
                                <TableCell className="text-right">
                                    {alert.min_qty}
                                </TableCell>
                                <TableCell className="text-right">
                                    <Badge variant="destructive">
                                        {alert.shortfall_qty}
                                    </Badge>
                                </TableCell>
                                <TableCell>
                                    <Input
                                        type="number"
                                        min="0"
                                        step="0.0001"
                                        aria-label={t(
                                            'page.reorder_points.quantity',
                                        )}
                                        disabled={!selected[alert.ulid]}
                                        value={
                                            quantities[alert.ulid] ??
                                            alert.suggested_reorder_qty
                                        }
                                        onChange={(event) =>
                                            setQuantities((prev) => ({
                                                ...prev,
                                                [alert.ulid]:
                                                    event.target.value,
                                            }))
                                        }
                                    />
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </div>

            <div className="flex flex-col gap-2 md:hidden">
                {alerts.map((alert) => (
                    <Card key={alert.ulid}>
                        <CardContent className="flex flex-col gap-2 p-3">
                            <div className="flex items-start gap-3">
                                <Checkbox
                                    aria-label={t(
                                        'page.reorder_points.select_item',
                                    )}
                                    checked={Boolean(selected[alert.ulid])}
                                    onCheckedChange={(value) =>
                                        toggle(alert.ulid, value === true)
                                    }
                                />
                                <div className="min-w-0 flex-1">
                                    <div className="truncate font-medium">
                                        {alert.product?.name}
                                    </div>
                                    <div className="truncate text-xs text-muted-foreground">
                                        {alert.warehouse?.name} ·{' '}
                                        {alert.branch?.name}
                                    </div>
                                </div>
                                <Badge variant="destructive">
                                    {alert.shortfall_qty}
                                </Badge>
                            </div>
                            <dl className="grid grid-cols-3 gap-2 text-xs">
                                <div>
                                    <dt className="text-muted-foreground">
                                        <LabelText
                                            label={{
                                                key: 'page.reorder_points.on_hand',
                                                fallback: 'On Hand',
                                            }}
                                        />
                                    </dt>
                                    <dd>{alert.on_hand_qty}</dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">
                                        <LabelText
                                            label={{
                                                key: 'page.reorder_points.atp',
                                                fallback:
                                                    'Available to Promise',
                                            }}
                                        />
                                    </dt>
                                    <dd>{alert.available_to_promise}</dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">
                                        <LabelText
                                            label={{
                                                key: 'page.reorder_points.min_qty',
                                                fallback: 'Min Qty',
                                            }}
                                        />
                                    </dt>
                                    <dd>{alert.min_qty}</dd>
                                </div>
                            </dl>
                            <Input
                                type="number"
                                min="0"
                                step="0.0001"
                                aria-label={t('page.reorder_points.quantity')}
                                disabled={!selected[alert.ulid]}
                                value={
                                    quantities[alert.ulid] ??
                                    alert.suggested_reorder_qty
                                }
                                onChange={(event) =>
                                    setQuantities((prev) => ({
                                        ...prev,
                                        [alert.ulid]: event.target.value,
                                    }))
                                }
                            />
                        </CardContent>
                    </Card>
                ))}
            </div>

            <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="text-sm text-muted-foreground">
                    {t('page.reorder_points.selected_count', {
                        count: String(selectedAlerts.length),
                    })}
                </span>
                <div className="flex items-center gap-2">
                    <Button asChild variant="ghost">
                        <Link to="/purchase-requests">
                            <LabelText
                                label={{
                                    key: 'page.reorder_points.view_purchase_requests',
                                    fallback: 'View Purchase Requests',
                                }}
                            />
                        </Link>
                    </Button>
                    <Button
                        type="button"
                        disabled={!canSubmit || generateMutation.isPending}
                        onClick={() => generateMutation.mutate()}
                    >
                        {generateMutation.isPending ? (
                            <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                        ) : (
                            <PackagePlus className="mr-2 h-4 w-4" />
                        )}
                        <LabelText
                            label={{
                                key: 'page.reorder_points.generate_pr',
                                fallback: 'Create Draft PR',
                            }}
                        />
                    </Button>
                </div>
            </div>
        </div>
    );
}

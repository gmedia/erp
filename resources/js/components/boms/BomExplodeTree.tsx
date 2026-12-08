'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import { cn } from '@/lib/utils';
import type { BomExplodeNode } from '@/types/manufacturing-bom';
import {
    formatCurrencyByRegionalSettings,
    formatNumberByRegionalSettings,
} from '@/utils/number-format';

const GRID =
    'grid grid-cols-2 gap-x-3 gap-y-1 md:grid-cols-[minmax(0,2.4fr)_repeat(5,minmax(0,1fr))]';

const qty = (value: string) =>
    formatNumberByRegionalSettings(value, { maximumFractionDigits: 4 });
const money = (value: string | null) =>
    value === null ? '-' : formatCurrencyByRegionalSettings(value);

function CellLabel({ k, fallback }: Readonly<{ k: string; fallback: string }>) {
    return (
        <span className="mr-1 text-xs text-muted-foreground md:hidden">
            <LabelText label={{ key: k, fallback }} />
        </span>
    );
}

function TreeRow({ node }: Readonly<{ node: BomExplodeNode }>) {
    return (
        <>
            <li
                data-testid="bom-tree-row"
                data-level={node.level}
                className={cn(GRID, 'items-start border-b px-2 py-2 text-sm')}
            >
                <div
                    className="col-span-2 min-w-0 md:col-span-1"
                    style={{
                        paddingLeft: `${Math.min(Math.max(0, node.level - 1), 5) * 1.25}rem`,
                    }}
                >
                    <div className="flex flex-wrap items-center gap-1.5">
                        <Badge variant="outline" className="tabular-nums">
                            L{node.level}
                        </Badge>
                        <span className="font-medium break-words">
                            {node.product_name}
                        </span>
                        {node.is_sub_assembly ? (
                            <Badge variant="info">
                                <LabelText
                                    label={{
                                        key: 'page.boms.explode.sub_assembly',
                                        fallback: 'Sub-assembly',
                                    }}
                                />
                            </Badge>
                        ) : null}
                    </div>
                    <div className="text-xs text-muted-foreground">
                        {node.product_code}
                    </div>
                </div>
                <div className="tabular-nums md:text-right">
                    <CellLabel
                        k="page.boms.explode.base_qty"
                        fallback="Base Qty"
                    />
                    {qty(node.base_quantity)}
                </div>
                <div className="tabular-nums md:text-right">
                    <CellLabel k="page.boms.explode.waste" fallback="Waste" />
                    {qty(node.waste_percentage)}%
                </div>
                <div className="font-medium tabular-nums md:text-right">
                    <CellLabel
                        k="page.boms.explode.required_qty"
                        fallback="Required Qty"
                    />
                    {qty(node.required_quantity)}
                </div>
                <div className="tabular-nums md:text-right">
                    <CellLabel
                        k="page.boms.explode.unit_cost"
                        fallback="Unit Cost"
                    />
                    {money(node.unit_cost)}
                </div>
                <div className="col-span-2 font-medium tabular-nums md:col-span-1 md:text-right">
                    <CellLabel
                        k="page.boms.explode.line_cost"
                        fallback="Line Cost"
                    />
                    {money(node.material_cost)}
                </div>
            </li>
            {node.children.map((child, index) => (
                <TreeRow key={`${child.product_id}-${index}`} node={child} />
            ))}
        </>
    );
}

/** Pohon komponen multi-level dengan indentasi per level (kartu bertumpuk di ponsel). */
export function BomExplodeTree({ tree }: Readonly<{ tree: BomExplodeNode[] }>) {
    if (tree.length === 0) {
        return (
            <p
                className="rounded-md border border-dashed p-3 text-sm text-muted-foreground"
                data-testid="bom-explode-empty"
            >
                <LabelText
                    label={{
                        key: 'page.boms.explode.empty',
                        fallback: 'This version has no components.',
                    }}
                />
            </p>
        );
    }

    return (
        <div className="rounded-md border" data-testid="bom-explode-tree">
            <div
                className={cn(
                    GRID,
                    'hidden border-b bg-muted/50 px-2 py-2 text-xs font-medium text-muted-foreground md:grid',
                )}
            >
                <div>
                    <LabelText
                        label={{
                            key: 'page.boms.explode.material',
                            fallback: 'Material',
                        }}
                    />
                </div>
                <div className="text-right">
                    <LabelText
                        label={{
                            key: 'page.boms.explode.base_qty',
                            fallback: 'Base Qty',
                        }}
                    />
                </div>
                <div className="text-right">
                    <LabelText
                        label={{
                            key: 'page.boms.explode.waste',
                            fallback: 'Waste',
                        }}
                    />
                </div>
                <div className="text-right">
                    <LabelText
                        label={{
                            key: 'page.boms.explode.required_qty',
                            fallback: 'Required Qty',
                        }}
                    />
                </div>
                <div className="text-right">
                    <LabelText
                        label={{
                            key: 'page.boms.explode.unit_cost',
                            fallback: 'Unit Cost',
                        }}
                    />
                </div>
                <div className="text-right">
                    <LabelText
                        label={{
                            key: 'page.boms.explode.line_cost',
                            fallback: 'Line Cost',
                        }}
                    />
                </div>
            </div>
            <ul>
                {tree.map((node, index) => (
                    <TreeRow key={`${node.product_id}-${index}`} node={node} />
                ))}
            </ul>
        </div>
    );
}

import type { BomItem } from '@/types/manufacturing-bom';

export type BomLineOption = {
    id: number;
    label: string;
};

/** Flatten active BOM versions into selectable BOM lines for routing forms and tables. */
export function buildBomLineOptions(boms: BomItem[]): BomLineOption[] {
    return boms.flatMap((bom) =>
        bom.versions
            .filter((version) => version.status === 'active')
            .flatMap((version) =>
                version.lines.map((line) => ({
                    id: line.id,
                    label: `${bom.code} v${version.version_number} — ${line.raw_material.code} ${line.raw_material.name}`,
                })),
            ),
    );
}

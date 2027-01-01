export interface FinancialReportPdfFilterInput {
    readonly selectedYearId: number;
    readonly comparisonYearId?: number;
    readonly branchId?: string | null;
    readonly departmentId?: string | null;
    readonly departmentIds?: readonly string[];
    readonly presentation?: string;
}

/**
 * Menyusun payload filter untuk endpoint `POST /api/reports/{report}/export/pdf`.
 */
export function buildFinancialReportPdfFilters({
    selectedYearId,
    comparisonYearId,
    branchId,
    departmentId,
    departmentIds,
    presentation,
}: FinancialReportPdfFilterInput): Record<string, string | string[]> {
    return {
        fiscal_year_id: String(selectedYearId),
        ...(comparisonYearId && {
            comparison_year_id: String(comparisonYearId),
        }),
        ...(branchId && { branch_id: branchId }),
        ...(departmentId && { department_id: departmentId }),
        ...(departmentIds &&
            departmentIds.length > 0 && {
                department_ids: [...departmentIds],
            }),
        ...(presentation && { presentation }),
    };
}

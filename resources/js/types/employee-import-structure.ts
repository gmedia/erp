export type EmployeeImportStructureSeverity = 'error' | 'warning';

export interface EmployeeImportStructureIssue {
    severity: EmployeeImportStructureSeverity;
    code: string;
    message: string;
    row?: number;
    column?: string;
}

export interface EmployeeImportStructureHeader {
    expected: string[];
    found: string[];
    missing: string[];
    unexpected: string[];
    order_matches: boolean;
}

export interface EmployeeImportStructureRows {
    data_rows: number;
    max_columns: number;
    columns_consistent: boolean;
}

export interface EmployeeImportStructureLimits {
    max_bytes: number;
    max_rows: number;
    max_columns: number;
    max_issues: number;
    truncated: boolean;
    issues_truncated: boolean;
}

/**
 * Advisory response from POST /api/employees/import/structure-check.
 *
 * The endpoint never changes or blocks the import. Unsupported formats return
 * a reduced payload, so the detailed sections are optional.
 */
export interface EmployeeImportStructureReport {
    available: boolean;
    engine: string;
    supported: boolean;
    ok: boolean;
    format: string;
    encoding?: string;
    delimiter?: string;
    header?: EmployeeImportStructureHeader;
    rows?: EmployeeImportStructureRows;
    issues?: EmployeeImportStructureIssue[];
    limits?: EmployeeImportStructureLimits;
    duration_ms?: number;
    message?: string;
}

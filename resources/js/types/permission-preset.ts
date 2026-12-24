export interface PermissionPresetItem {
    id: number;
    name: string;
    display_name: string;
}

export interface PermissionPreset {
    id: number;
    ulid: string;
    company_id: number | null;
    code: string;
    name: string;
    description: string | null;
    is_system: boolean;
    permission_count: number;
    permissions: PermissionPresetItem[];
    created_at: string | null;
    updated_at: string | null;
}

export interface PermissionPresetPayload {
    code: string;
    name: string;
    description: string | null;
    permissions: number[];
}

export interface ApplyPermissionPresetResponse {
    message: string;
    data: {
        permission_ids: number[];
        added_count: number;
        removed_count: number;
    };
}

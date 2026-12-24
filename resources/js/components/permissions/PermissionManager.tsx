import { TreeView } from '@/components/tree/tree-view';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { Permission } from '@/types/permission';
import { Zap } from 'lucide-react';

interface PermissionManagerProps {
    permissions: Permission[];
    selectedPermissions: number[];
    onSelectionChange: (ids: number[]) => void;
    onSave: () => void;
    loading: boolean;
    canEdit?: boolean;
    onApplyPreset?: () => void;
    applyPresetDisabled?: boolean;
}

export function PermissionManager({
    permissions,
    selectedPermissions,
    onSelectionChange,
    onSave,
    loading,
    canEdit = true,
    onApplyPreset,
    applyPresetDisabled = false,
}: Readonly<PermissionManagerProps>) {
    const { t } = useTranslation();

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="text-lg font-medium">Permissions</h3>
                {canEdit && (
                    <div className="flex flex-wrap items-center gap-2">
                        {onApplyPreset && (
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={onApplyPreset}
                                disabled={applyPresetDisabled}
                                data-testid="apply-preset-btn"
                            >
                                {t('permission_presets.ui.apply_button')}
                            </Button>
                        )}
                        <Button
                            onClick={onSave}
                            disabled={loading}
                            data-testid="save-permissions-btn"
                        >
                            {loading && (
                                <Zap className="mr-2 h-4 w-4 animate-spin" />
                            )}
                            Save Changes
                        </Button>
                    </div>
                )}
            </div>
            <div className="rounded-md border p-4">
                <TreeView
                    data={permissions}
                    selectedIds={selectedPermissions}
                    onSelectionChange={onSelectionChange}
                />
            </div>
        </div>
    );
}

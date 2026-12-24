import { GenericActions } from '@/components/common/ActionsDropdown';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import { PageBanner } from '@/components/common/PageBanner';
import { PresetFormDialog } from '@/components/permissions/PresetFormDialog';
import { PresetTypeBadge } from '@/components/permissions/PresetTypeBadge';
import { PresetViewDialog } from '@/components/permissions/PresetViewDialog';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import {
    useDeletePermissionPreset,
    usePermissionPresets,
    usePresetText,
} from '@/hooks/permissions/usePermissionPresets';
import { Permission } from '@/types/permission';
import { PermissionPreset } from '@/types/permission-preset';
import { Plus } from 'lucide-react';
import { useCallback, useState } from 'react';

interface PermissionPresetsPanelProps {
    permissions: Permission[];
    canManage: boolean;
}

export function PermissionPresetsPanel({
    permissions,
    canManage,
}: Readonly<PermissionPresetsPanelProps>) {
    const { t } = useTranslation();
    const presetText = usePresetText();
    const deletePreset = useDeletePermissionPreset();
    const {
        data: presets,
        isError,
        refetch,
    } = usePermissionPresets({ enabled: true });
    const [viewing, setViewing] = useState<PermissionPreset | null>(null);
    const [deleting, setDeleting] = useState<PermissionPreset | null>(null);
    const [formDialog, setFormDialog] = useState<{
        open: boolean;
        preset: PermissionPreset | null;
    }>({ open: false, preset: null });

    const openForm = (preset: PermissionPreset | null) =>
        setFormDialog({ open: true, preset });
    const closeView = useCallback(() => setViewing(null), []);

    let content;
    if (presets?.length) {
        content = (
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>
                            {t('permission_presets.ui.column_name')}
                        </TableHead>
                        <TableHead className="text-right">
                            {t('permission_presets.ui.column_permissions')}
                        </TableHead>
                        <TableHead className="max-sm:hidden">
                            {t('permission_presets.ui.column_type')}
                        </TableHead>
                        <TableHead className="w-12">
                            <span className="sr-only">
                                {t('common.actions')}
                            </span>
                        </TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {presets.map((preset) => {
                        const { name, description } = presetText(preset);
                        const editable = canManage && !preset.is_system;

                        return (
                            <TableRow key={preset.ulid}>
                                <TableCell className="whitespace-normal">
                                    <div className="font-medium">{name}</div>
                                    {description && (
                                        <div className="text-xs text-muted-foreground">
                                            {description}
                                        </div>
                                    )}
                                    <div className="mt-1 sm:hidden">
                                        <PresetTypeBadge
                                            isSystem={preset.is_system}
                                        />
                                    </div>
                                </TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {preset.permission_count}
                                </TableCell>
                                <TableCell className="max-sm:hidden">
                                    <PresetTypeBadge
                                        isSystem={preset.is_system}
                                    />
                                </TableCell>
                                <TableCell className="text-right">
                                    <GenericActions
                                        item={preset}
                                        onView={setViewing}
                                        onEdit={editable ? openForm : undefined}
                                        onDelete={
                                            editable ? setDeleting : undefined
                                        }
                                    />
                                </TableCell>
                            </TableRow>
                        );
                    })}
                </TableBody>
            </Table>
        );
    } else if (presets) {
        content = (
            <div className="flex flex-col items-center justify-center gap-2 rounded-md border border-dashed p-8 text-center">
                <p className="font-medium text-foreground">
                    {t('permission_presets.ui.empty_title')}
                </p>
                <p className="text-sm text-muted-foreground">
                    {t('permission_presets.ui.empty_description')}
                </p>
            </div>
        );
    } else if (isError) {
        content = (
            <PageBanner
                tone="destructive"
                title={t('common.load_error')}
                action={
                    <Button variant="link" onClick={() => void refetch()}>
                        {t('common.retry')}
                    </Button>
                }
            />
        );
    } else {
        content = (
            <div
                role="status"
                aria-label={t('common.loading')}
                className="space-y-2"
            >
                <Skeleton className="h-10 w-full" />
                <Skeleton className="h-10 w-full" />
                <Skeleton className="h-10 w-full" />
            </div>
        );
    }

    return (
        <Card>
            <CardContent className="space-y-4 pt-6">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="space-y-1">
                        <h3 className="text-lg font-medium">
                            {t('permission_presets.ui.tab_presets')}
                        </h3>
                        <p className="text-sm text-muted-foreground">
                            {t('permission_presets.ui.panel_description')}
                        </p>
                    </div>
                    {canManage && (
                        <Button
                            onClick={() => openForm(null)}
                            data-testid="create-preset-btn"
                        >
                            <Plus />
                            {t('permission_presets.ui.create_button')}
                        </Button>
                    )}
                </div>

                {content}
            </CardContent>

            <PresetViewDialog preset={viewing} onClose={closeView} />
            {canManage && (
                <>
                    <PresetFormDialog
                        open={formDialog.open}
                        onOpenChange={(open) =>
                            setFormDialog((current) => ({ ...current, open }))
                        }
                        preset={formDialog.preset}
                        permissions={permissions}
                    />
                    <DeleteConfirmationDialog
                        open={deleting !== null}
                        onOpenChange={(open) => {
                            if (!open) {
                                setDeleting(null);
                            }
                        }}
                        item={deleting}
                        title={t('permission_presets.ui.delete_title')}
                        getDeleteMessage={(preset) =>
                            t('permission_presets.ui.delete_message', {
                                name: preset.name,
                            })
                        }
                        onConfirm={() => {
                            if (deleting) {
                                deletePreset.mutate(deleting.ulid);
                            }
                        }}
                        isLoading={deletePreset.isPending}
                    />
                </>
            )}
        </Card>
    );
}

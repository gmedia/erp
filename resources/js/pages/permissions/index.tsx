import { PageHeader } from '@/components/common/PageHeader';
import { ApplyPresetDialog } from '@/components/permissions/ApplyPresetDialog';
import { EmployeeSelector } from '@/components/permissions/EmployeeSelector';
import { PermissionManager } from '@/components/permissions/PermissionManager';
import { PermissionPresetsPanel } from '@/components/permissions/PermissionPresetsPanel';
import { Card, CardContent } from '@/components/ui/card';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { useEmployeePermissions } from '@/hooks/permissions/useEmployeePermissions';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { BreadcrumbItem } from '@/types';
import { Permission } from '@/types/permission';
import { haveSamePermissionIds } from '@/utils/permissionPresets';
import { useEffect, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { FormProvider, useForm } from 'react-hook-form';

function PermissionsEmptyState() {
    const { t } = useTranslation();

    return (
        <div className="flex flex-col items-center justify-center gap-2 rounded-md border border-dashed p-8 text-center">
            <p className="font-medium text-foreground">
                {t('permissions.empty_title')}
            </p>
            <p className="text-sm text-muted-foreground">
                {t('permissions.empty_description')}
            </p>
        </div>
    );
}

export default function PermissionsIndex() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canEdit = can('user.edit');
    const canViewPresets = can('permission');
    const canManagePresets = canViewPresets && canEdit;
    const [permissions, setPermissions] = useState<Permission[]>([]);
    const [applyPresetOpen, setApplyPresetOpen] = useState(false);

    useEffect(() => {
        axios
            .get('/api/permissions')
            .then((res) => setPermissions(res.data))
            .catch(console.error);
    }, []);
    const breadcrumbs: BreadcrumbItem[] = [
        {
            title: 'Dashboard',
            href: '/dashboard',
        },
        {
            title: 'Permissions',
            href: '/permissions',
        },
    ];

    const {
        loading,
        selectedPermissions,
        setSelectedPermissions,
        savedPermissions,
        fetchPermissions,
        updatePermissions,
    } = useEmployeePermissions();

    const form = useForm({
        defaultValues: {
            employee_id: '',
        },
    });

    const selectedEmployeeId = form.watch('employee_id');
    const savedIds =
        savedPermissions?.employeeId === selectedEmployeeId
            ? savedPermissions.ids
            : null;

    useEffect(() => {
        if (selectedEmployeeId) {
            void fetchPermissions(selectedEmployeeId);
        } else {
            setSelectedPermissions([]);
        }
    }, [selectedEmployeeId, fetchPermissions, setSelectedPermissions]);

    const handleSave = () => {
        void updatePermissions(selectedEmployeeId, selectedPermissions);
    };

    const handlePresetApplied = () => {
        setApplyPresetOpen(false);
        void fetchPermissions(selectedEmployeeId);
    };

    const employeePermissions = (
        <div className="grid auto-rows-min gap-4 md:grid-cols-1">
            <Card>
                <CardContent className="space-y-6 pt-6">
                    <div className="max-w-md space-y-4">
                        <FormProvider {...form}>
                            <form className="space-y-4">
                                <EmployeeSelector />
                            </form>
                        </FormProvider>
                    </div>

                    {selectedEmployeeId ? (
                        <PermissionManager
                            permissions={permissions}
                            selectedPermissions={selectedPermissions}
                            onSelectionChange={setSelectedPermissions}
                            onSave={handleSave}
                            loading={loading}
                            canEdit={canEdit}
                            onApplyPreset={
                                canManagePresets
                                    ? () => setApplyPresetOpen(true)
                                    : undefined
                            }
                            applyPresetDisabled={loading || !savedIds}
                        />
                    ) : (
                        <PermissionsEmptyState />
                    )}
                </CardContent>
            </Card>
        </div>
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Helmet>
                <title>Permissions</title>
            </Helmet>
            <div className="flex h-full flex-1 flex-col gap-4 p-4">
                <PageHeader
                    title="Permissions"
                    description="Manage system permissions for employees."
                />
                {canViewPresets ? (
                    <Tabs defaultValue="employees" className="gap-4">
                        <TabsList>
                            <TabsTrigger value="employees">
                                {t('permission_presets.ui.tab_employees')}
                            </TabsTrigger>
                            <TabsTrigger value="presets">
                                {t('permission_presets.ui.tab_presets')}
                            </TabsTrigger>
                        </TabsList>
                        <TabsContent value="employees">
                            {employeePermissions}
                        </TabsContent>
                        <TabsContent value="presets">
                            <PermissionPresetsPanel
                                permissions={permissions}
                                canManage={canManagePresets}
                            />
                        </TabsContent>
                    </Tabs>
                ) : (
                    employeePermissions
                )}
            </div>
            {canManagePresets && (
                <ApplyPresetDialog
                    open={applyPresetOpen}
                    onOpenChange={setApplyPresetOpen}
                    employeeUlid={selectedEmployeeId}
                    currentIds={savedIds ?? []}
                    hasUnsavedChanges={
                        !!savedIds &&
                        !haveSamePermissionIds(savedIds, selectedPermissions)
                    }
                    onApplied={handlePresetApplied}
                />
            )}
        </AppLayout>
    );
}

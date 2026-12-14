'use client';

import { CustomFieldImportDialog } from '@/components/custom-fields/CustomFieldImportDialog';
import { CUSTOM_FIELD_QUERY_KEY } from '@/components/custom-fields/useCustomFieldMutations';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import { useQueryClient } from '@tanstack/react-query';
import { Download, Upload } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';

const DEFINITIONS_EXPORT = '/api/custom-field-definitions/export';
const DEFINITIONS_IMPORT = '/api/custom-field-definitions/import';

interface ExportResponse {
    url: string;
    filename: string;
}

/**
 * Aksi ekspor/impor pada halaman `/settings/custom-fields` (T6A-PR7, #1419).
 * Tombol hanya tampil bila izin terkait ada (sama dengan middleware route di backend).
 */
export function CustomFieldTransferActions() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const [exporting, setExporting] = useState(false);
    const [importOpen, setImportOpen] = useState(false);

    const canExport = can('custom_field');
    const canImport = can('custom_field.definition.create');

    const handleExport = async () => {
        setExporting(true);

        try {
            const response =
                await axios.get<ExportResponse>(DEFINITIONS_EXPORT);
            // URL unduhan dibuat backend (disk ekspor / URL bertanda tangan); cukup buka tautannya.
            globalThis.open(response.data.url, '_blank', 'noopener');
            toast.success(t('page.custom_fields.export_started'));
        } catch {
            toast.error(t('page.custom_fields.export_failed'));
        } finally {
            setExporting(false);
        }
    };

    if (!canExport && !canImport) return null;

    return (
        <div className="flex flex-wrap items-center gap-2">
            {canExport && (
                <Button
                    type="button"
                    variant="outline"
                    onClick={handleExport}
                    disabled={exporting}
                    className="max-md:h-11"
                >
                    <Download className="mr-2 h-4 w-4" />
                    {t('page.custom_fields.export')}
                </Button>
            )}
            {canImport && (
                <Button
                    type="button"
                    variant="outline"
                    onClick={() => setImportOpen(true)}
                    className="max-md:h-11"
                >
                    <Upload className="mr-2 h-4 w-4" />
                    {t('page.custom_fields.import')}
                </Button>
            )}
            <CustomFieldImportDialog
                open={importOpen}
                onOpenChange={setImportOpen}
                importRoute={DEFINITIONS_IMPORT}
                title={t('page.custom_fields.import_title')}
                onImported={() => {
                    void queryClient.invalidateQueries({
                        queryKey: CUSTOM_FIELD_QUERY_KEY,
                    });
                }}
            />
        </div>
    );
}

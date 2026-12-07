'use client';

import axios from '@/lib/axios';
import { useHookToast } from '@/utils/i18nFallback';
import { useState } from 'react';
import { toast } from 'sonner';

interface UseExportOptions {
    endpoint?: string;
    filename?: string;
    /** `get` mengirim filter sebagai query string (mis. export konsolidasi). */
    method?: 'get' | 'post';
}

export function useExport({
    endpoint = '/api/export',
    filename,
    method = 'post',
}: UseExportOptions = {}) {
    const [exporting, setExporting] = useState(false);
    const tToast = useHookToast();

    const exportData = async (
        filters: Record<string, string | undefined> = {},
    ) => {
        if (!endpoint) return;

        setExporting(true);
        try {
            const cleanFilters = Object.fromEntries(
                Object.entries(filters).filter(
                    ([, v]) => v !== null && v !== '',
                ),
            );

            const headers = {
                'Content-Type': 'application/json',
                Accept: 'application/json',
            };
            const response =
                method === 'get'
                    ? await axios.get(endpoint, {
                          params: cleanFilters,
                          headers,
                      })
                    : await axios.post(endpoint, cleanFilters, { headers });

            let downloadUrl = response.data.url;
            try {
                // Convert absolute URL to relative path if it's the same hostname.
                // This prevents cross-origin issues in testing (Playwright) while keeping it working locally on different ports.
                const urlObj = new URL(downloadUrl);
                if (urlObj.hostname === globalThis.window.location.hostname) {
                    downloadUrl = urlObj.pathname + urlObj.search;
                }
            } catch {
                // Ignore if it's already a relative URL or parse fails
            }

            const a = document.createElement('a');
            a.href = downloadUrl;
            a.download = response.data.filename || filename || 'export.xlsx';
            document.body.appendChild(a);
            a.click();
            a.remove();

            toast.success(
                tToast('export_completed', 'Export completed successfully'),
            );
        } catch (error) {
            console.error('Export failed:', error);
            toast.error(
                tToast(
                    'export_failed',
                    'Failed to export data. Please try again.',
                ),
            );
        } finally {
            setExporting(false);
        }
    };

    return {
        exporting,
        exportData,
    };
}

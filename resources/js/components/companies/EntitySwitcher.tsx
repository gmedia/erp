'use client';

import { companyOptionLabel } from '@/components/companies/company-helpers';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import { useAccessibleCompanies } from '@/hooks/useAccessibleCompanies';
import {
    ACTIVE_COMPANY_CHANGED_EVENT,
    getActiveCompanyId,
    setActiveCompanyId,
} from '@/lib/active-company';
import { useQueryClient } from '@tanstack/react-query';
import { Building2 } from 'lucide-react';
import { useEffect, useState } from 'react';

/**
 * Pemilih entitas aktif di header. Otomatis tersembunyi (tidak merender apa pun) bila pengguna
 * hanya punya akses ke satu perusahaan atau tidak punya izin `view_all_companies`, sehingga
 * instalasi single-company tidak berubah. Pilihan disimpan di localStorage dan dikirim sebagai
 * `X-Company-Id` oleh klien API (tanpa state server, aman untuk Octane).
 */
export function EntitySwitcher() {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const { companies, isSuccess } = useAccessibleCompanies();
    const [activeId, setActiveId] = useState<string | null>(() =>
        getActiveCompanyId(),
    );

    const multi = companies.length > 1;

    // Entitas aktif bisa berganti dari luar (mis. create record untuk perusahaan lain).
    useEffect(() => {
        const sync = () => setActiveId(getActiveCompanyId());
        window.addEventListener(ACTIVE_COMPANY_CHANGED_EVENT, sync);

        return () =>
            window.removeEventListener(ACTIVE_COMPANY_CHANGED_EVENT, sync);
    }, []);

    // Pilihan tersimpan yang sudah tidak valid (perusahaan dihapus/nonaktif, atau tinggal satu) dibuang
    // agar header `X-Company-Id` tidak membawa ID basi.
    useEffect(() => {
        if (!isSuccess || activeId === null) return;
        if (!multi || !companies.some((c) => String(c.id) === activeId)) {
            setActiveCompanyId(null);
            setActiveId(null);
            // Query yang sempat gagal (403 karena ID basi) dimuat ulang tanpa header.
            void queryClient.invalidateQueries();
        }
    }, [isSuccess, multi, companies, activeId, queryClient]);

    const current =
        companies.find((c) => String(c.id) === activeId) ??
        companies.find((c) => c.is_default) ??
        companies[0];

    if (!multi || !current) {
        return null;
    }

    const currentId = String(current.id);

    const handleChange = (value: string) => {
        setActiveCompanyId(value);
        setActiveId(value);
        // Seluruh data terbuka dimuat ulang untuk entitas yang baru dipilih.
        void queryClient.invalidateQueries();
    };

    return (
        <Select value={currentId} onValueChange={handleChange}>
            <SelectTrigger
                data-testid="entity-switcher"
                title={current.name}
                aria-label={t('page.companies.switcher_label')}
                className="h-8 w-auto max-w-44 gap-1.5 sm:max-w-64"
            >
                <Building2 className="size-4 shrink-0 text-muted-foreground" />
                <SelectValue
                    placeholder={t('page.companies.switcher_placeholder')}
                >
                    {current.code}
                </SelectValue>
            </SelectTrigger>
            <SelectContent align="end">
                {companies.map((company) => (
                    <SelectItem key={company.id} value={String(company.id)}>
                        {companyOptionLabel(company)}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

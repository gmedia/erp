'use client';

import axiosInstance from '@/lib/axios';
import { Download, Loader2, Search } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { Helmet } from 'react-helmet-async';

import {
    AccountForm,
    type AccountFormData,
} from '@/components/accounts/AccountForm';
import { AccountTree } from '@/components/accounts/AccountTree';
import ImportDialog from '@/components/common/ImportDialog';
import { PageHeader } from '@/components/common/PageHeader';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import { useExport } from '@/hooks/useExport';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { type Account } from '@/types/account';
import { type CoaVersion } from '@/types/coa-version';
import { useToastTranslator } from '@/utils/i18nFallback';
import axios from 'axios';
import { toast } from 'sonner';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Master Data', href: '#' },
    {
        title: 'Chart of Accounts',
        titleKey: 'menu.chart_of_accounts',
        href: '/accounts',
    },
];

// useTranslation requires AppI18nProvider, which wraps AppLayout. Keep the
// translated input as a child component so it renders inside that provider.
function AccountSearchInput({
    value,
    onChange,
    onEnter,
}: Readonly<{
    value: string;
    onChange: (value: string) => void;
    onEnter: () => void;
}>) {
    const { t } = useTranslation();

    return (
        <Input
            placeholder={t('accounts.searchPlaceholder')}
            className="pl-8"
            value={value}
            onChange={(e) => onChange(e.target.value)}
            onKeyDown={(e) => e.key === 'Enter' && onEnter()}
        />
    );
}

function AccountImportAction({
    coaVersion,
    onImported,
}: Readonly<{
    coaVersion: CoaVersion;
    onImported: () => void;
}>) {
    const { t } = useTranslation();

    return (
        <ImportDialog
            permission="account.create"
            title={t('page.accounts.import_title', {
                version: coaVersion.name,
            })}
            importRoute="/api/accounts/import"
            payload={{ coa_version_id: String(coaVersion.id) }}
            template={{
                route: '/api/accounts/import/template',
                filename: 'accounts-import-template.xlsx',
            }}
            onSuccess={onImported}
        />
    );
}

export default function AccountIndex() {
    const { t } = useTranslation();
    const tToast = useToastTranslator('accounts_toast');
    const [coaVersions, setCoaVersions] = useState<CoaVersion[]>([]);
    const [selectedVersionId, setSelectedVersionId] = useState<string | null>(
        null,
    );
    const [accounts, setAccounts] = useState<Account[]>([]);
    const [search, setSearch] = useState('');
    const [isLoading, setIsLoading] = useState(false);
    const [isActionLoading, setIsActionLoading] = useState(false);
    const { exporting, exportData } = useExport({
        endpoint: '/api/accounts/export',
    });

    // Form states
    const [isFormOpen, setIsFormOpen] = useState(false);
    const [selectedAccount, setSelectedAccount] = useState<Account | null>(
        null,
    );
    const [parentAccount, setParentAccount] = useState<Account | null>(null);

    // Delete states
    const [isDeleteDialogOpen, setIsDeleteDialogOpen] = useState(false);
    const [accountToDelete, setAccountToDelete] = useState<Account | null>(
        null,
    );

    const fetchCoaVersions = useCallback(async () => {
        try {
            const response = await axiosInstance.get(
                '/api/coa-versions?per_page=100',
            );
            const data = response.data.data;
            setCoaVersions(data);
            if (data.length > 0 && !selectedVersionId) {
                // Pilih COA aktif tahun berjalan (fiscal year = tahun ini) saat rollover
                // ketika tahun lalu juga masih aktif; fallback ke COA aktif pertama.
                const currentYear = String(new Date().getFullYear());
                const activeVersions = data.filter(
                    (v: CoaVersion) => v.status === 'active',
                );
                const activeVersion =
                    activeVersions.find(
                        (v: CoaVersion) => v.fiscal_year?.name === currentYear,
                    ) ?? activeVersions[0];
                setSelectedVersionId((activeVersion || data[0]).id.toString());
            }
        } catch {
            toast.error(
                tToast(
                    'coa_versions_fetch_failed',
                    'Failed to fetch COA versions',
                ),
            );
        }
    }, [selectedVersionId, tToast]);

    const fetchAccounts = useCallback(
        async (searchTerm = search) => {
            if (!selectedVersionId) return;
            setIsLoading(true);
            try {
                const response = await axiosInstance.get('/api/accounts', {
                    params: {
                        coa_version_id: selectedVersionId,
                        search: searchTerm,
                    },
                });
                setAccounts(response.data.data);
            } catch {
                toast.error(
                    tToast('accounts_fetch_failed', 'Failed to fetch accounts'),
                );
            } finally {
                setIsLoading(false);
            }
        },
        [selectedVersionId, search, tToast],
    );

    useEffect(() => {
        void fetchCoaVersions();
    }, [fetchCoaVersions]);

    useEffect(() => {
        if (selectedVersionId) {
            void fetchAccounts();
        }
    }, [selectedVersionId, fetchAccounts]);

    const handleAddRoot = () => {
        setSelectedAccount(null);
        setParentAccount(null);
        setIsFormOpen(true);
    };

    const handleAddChild = (parent: Account) => {
        setSelectedAccount(null);
        setParentAccount(parent);
        setIsFormOpen(true);
    };

    const handleEdit = (account: Account) => {
        setSelectedAccount(account);
        setParentAccount(null);
        setIsFormOpen(true);
    };

    const handleDeleteClick = (account: Account) => {
        setAccountToDelete(account);
        setIsDeleteDialogOpen(true);
    };

    const handleSubmit = async (data: AccountFormData) => {
        setIsActionLoading(true);
        try {
            if (selectedAccount) {
                await axiosInstance.put(
                    `/api/accounts/${selectedAccount.ulid}`,
                    data,
                );
                toast.success(
                    tToast('account_updated', 'Account updated successfully'),
                );
            } else {
                await axiosInstance.post('/api/accounts', data);
                toast.success(
                    tToast('account_created', 'Account created successfully'),
                );
            }
            setIsFormOpen(false);
            void fetchAccounts();
        } catch (error: unknown) {
            if (axios.isAxiosError(error)) {
                toast.error(
                    error.response?.data?.message ||
                        tToast('account_save_failed', 'Failed to save account'),
                );
            } else {
                toast.error(
                    tToast('unexpected_error', 'An unexpected error occurred'),
                );
            }
        } finally {
            setIsActionLoading(false);
        }
    };

    const confirmDelete = async () => {
        if (!accountToDelete) return;
        setIsActionLoading(true);
        try {
            await axiosInstance.delete(`/api/accounts/${accountToDelete.ulid}`);
            toast.success(
                tToast('account_deleted', 'Account deleted successfully'),
            );
            setIsDeleteDialogOpen(false);
            void fetchAccounts();
        } catch (error: unknown) {
            if (axios.isAxiosError(error)) {
                toast.error(
                    error.response?.data?.message ||
                        tToast(
                            'account_delete_failed',
                            'Failed to delete account',
                        ),
                );
            } else {
                toast.error(
                    tToast('unexpected_error', 'An unexpected error occurred'),
                );
            }
        } finally {
            setIsActionLoading(false);
        }
    };

    const selectedVersion = coaVersions.find(
        (version) => version.id.toString() === selectedVersionId,
    );

    const handleExport = () => {
        void exportData({
            coa_version_id: selectedVersionId || undefined,
            search: search,
        });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Helmet>
                <title>{t('page.accounts.title')}</title>
            </Helmet>

            <div className="flex h-full flex-col space-y-6 p-4">
                <PageHeader
                    title={t('page.accounts.title')}
                    description={t('page.accounts.description')}
                    actions={
                        <div className="flex flex-wrap items-center gap-2">
                            <Select
                                value={selectedVersionId || ''}
                                onValueChange={setSelectedVersionId}
                            >
                                <SelectTrigger className="w-[320px]">
                                    <SelectValue
                                        placeholder={t(
                                            'accounts.version_placeholder',
                                        )}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    {coaVersions.map((v) => (
                                        <SelectItem
                                            key={v.id}
                                            value={v.id.toString()}
                                        >
                                            {v.name} (
                                            {t(
                                                `form_fields.coa_versions.status_${v.status}`,
                                            )}
                                            )
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>

                            {selectedVersion && (
                                <AccountImportAction
                                    coaVersion={selectedVersion}
                                    onImported={() => void fetchAccounts()}
                                />
                            )}

                            <Button
                                variant="outline"
                                size="icon"
                                onClick={handleExport}
                                disabled={!selectedVersionId || exporting}
                            >
                                {exporting ? (
                                    <Loader2 className="h-4 w-4 animate-spin" />
                                ) : (
                                    <Download className="h-4 w-4" />
                                )}
                            </Button>
                        </div>
                    }
                />

                <div className="flex max-w-md items-center gap-2">
                    <div className="relative flex-1">
                        <Search className="absolute top-2.5 left-2.5 h-4 w-4 text-muted-foreground" />
                        <AccountSearchInput
                            value={search}
                            onChange={setSearch}
                            onEnter={fetchAccounts}
                        />
                    </div>
                    <Button onClick={() => fetchAccounts()}>
                        {t('common.search')}
                    </Button>
                </div>

                {isLoading ? (
                    <div className="flex flex-col items-center justify-center space-y-4 p-20">
                        <Loader2 className="h-8 w-8 animate-spin text-primary" />
                        <p className="text-muted-foreground">
                            {t('accounts.tree.loading')}
                        </p>
                    </div>
                ) : (
                    <AccountTree
                        accounts={accounts}
                        onAddRoot={handleAddRoot}
                        onAddChild={handleAddChild}
                        onEdit={handleEdit}
                        onDelete={handleDeleteClick}
                    />
                )}
            </div>

            <AccountForm
                open={isFormOpen}
                onOpenChange={setIsFormOpen}
                coaVersionId={Number(selectedVersionId)}
                parentAccount={parentAccount}
                account={selectedAccount}
                onSubmit={handleSubmit}
                isLoading={isActionLoading}
            />

            <AlertDialog
                open={isDeleteDialogOpen}
                onOpenChange={setIsDeleteDialogOpen}
            >
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('accounts.delete.title')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t('accounts.delete.description', {
                                account: `${accountToDelete?.code ?? ''} - ${accountToDelete?.name ?? ''}`,
                            })}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>
                            {t('common.cancel')}
                        </AlertDialogCancel>
                        <AlertDialogAction
                            onClick={(e) => {
                                e.preventDefault();
                                void confirmDelete();
                            }}
                            className="bg-destructive text-white hover:bg-destructive/80"
                            disabled={isActionLoading}
                        >
                            {isActionLoading && (
                                <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                            )}
                            {t('common.delete')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </AppLayout>
    );
}

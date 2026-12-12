import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import type { PortalAccount } from '@/types/portal';
import { Building2, LogOut } from 'lucide-react';
import type { ReactNode } from 'react';

interface PortalLayoutProps {
    account: PortalAccount;
    onLogout: () => void;
    children: ReactNode;
}

export default function PortalLayout({
    account,
    onLogout,
    children,
}: Readonly<PortalLayoutProps>) {
    const { t } = useTranslation();
    const companyName =
        account.company?.name ?? t('portal_vendor.portal_title');

    return (
        <div className="min-h-screen bg-background">
            <header className="border-b border-border bg-card">
                <div className="mx-auto flex w-full max-w-6xl flex-wrap items-center justify-between gap-3 px-4 py-3">
                    <div className="flex min-w-0 items-center gap-2">
                        <div className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary text-primary-foreground">
                            <Building2 className="size-4" aria-hidden="true" />
                        </div>
                        <div className="min-w-0">
                            <p className="truncate text-sm font-semibold">
                                {companyName}
                            </p>
                            <p className="text-xs text-muted-foreground">
                                {t('portal_vendor.portal_label')}
                            </p>
                        </div>
                    </div>
                    <div className="flex flex-wrap items-center gap-3">
                        <div className="min-w-0 text-right">
                            <p className="truncate text-sm font-medium">
                                {account.supplier?.name ?? account.name}
                            </p>
                            <p className="truncate text-xs text-muted-foreground">
                                {account.email}
                            </p>
                        </div>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={onLogout}
                        >
                            <LogOut className="size-3.5" aria-hidden="true" />
                            {t('portal_vendor.logout')}
                        </Button>
                    </div>
                </div>
            </header>
            <main className="mx-auto w-full max-w-6xl space-y-4 px-4 py-6">
                {children}
            </main>
        </div>
    );
}

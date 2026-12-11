'use client';

import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/contexts/i18n-context';
import type { PortalAccount } from '@/types/portal';
import { useEffect, useState } from 'react';

interface ResetPortalPasswordDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    account: PortalAccount | null;
    isLoading: boolean;
    onSubmit: (password: string) => void;
}

/** Dialog reset kata sandi akun portal; semua token akun dicabut oleh backend. */
export function ResetPortalPasswordDialog({
    open,
    onOpenChange,
    account,
    isLoading,
    onSubmit,
}: Readonly<ResetPortalPasswordDialogProps>) {
    const { t } = useTranslation();
    const [password, setPassword] = useState('');
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        if (open) {
            setPassword('');
            setError(null);
        }
    }, [open]);

    const submit = (): void => {
        if (password.length < 8) {
            setError(t('validation.portal_accounts.password_min'));

            return;
        }

        setError(null);
        onSubmit(password);
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                className="sm:max-w-md"
                data-testid="portal-account-reset-dialog"
            >
                <DialogHeader>
                    <DialogTitle>
                        {t('portal_ui.accounts.reset_title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('portal_ui.accounts.reset_description', {
                            name: account?.name ?? '',
                        })}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-1.5">
                    <Label htmlFor="portal-account-new-password">
                        {t('portal_ui.accounts.new_password')}
                    </Label>
                    <Input
                        id="portal-account-new-password"
                        type="password"
                        autoComplete="new-password"
                        value={password}
                        onChange={(event) => setPassword(event.target.value)}
                    />
                    {error ? (
                        <p className="text-sm text-destructive-foreground">
                            {error}
                        </p>
                    ) : null}
                </div>

                <DialogFooter className="gap-2 sm:gap-2">
                    <Button
                        type="button"
                        variant="ghost"
                        onClick={() => onOpenChange(false)}
                    >
                        {t('common.cancel')}
                    </Button>
                    <Button
                        type="button"
                        disabled={isLoading}
                        onClick={submit}
                        data-testid="portal-account-reset-submit"
                    >
                        {isLoading
                            ? t('common.saving')
                            : t('portal_ui.accounts.reset_submit')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

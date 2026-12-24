import InputError from '@/components/input-error';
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
import { ErrorType, parseApiError } from '@/utils/errorHandling';
import { Loader2 } from 'lucide-react';
import { useState } from 'react';

interface TwoFactorPasswordDialogProps {
    title: string;
    description: string;
    confirmLabel: string;
    destructive?: boolean;
    /** Runs the protected request; a rejected password is shown in the dialog. */
    onConfirm: (currentPassword: string) => Promise<void>;
    /** Any other failure (network, server, refused by the API). */
    onFailure: (error: unknown) => void;
    onClose: () => void;
}

/** Mount it to open it, so the password never outlives one action. */
export default function TwoFactorPasswordDialog({
    title,
    description,
    confirmLabel,
    destructive = false,
    onConfirm,
    onFailure,
    onClose,
}: Readonly<TwoFactorPasswordDialogProps>) {
    const { t } = useTranslation();
    const [password, setPassword] = useState('');
    const [error, setError] = useState('');
    const [processing, setProcessing] = useState(false);

    const handleSubmit = async (e: React.SubmitEvent<HTMLFormElement>) => {
        e.preventDefault();
        setProcessing(true);
        setError('');

        try {
            await onConfirm(password);
        } catch (requestError: unknown) {
            const { type, message, details } = parseApiError(requestError);

            if (type === ErrorType.VALIDATION) {
                setError(details?.current_password?.[0] ?? message);
                setPassword('');
            } else {
                onFailure(requestError);
            }
        } finally {
            setProcessing(false);
        }
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-md">
                <form onSubmit={handleSubmit} className="space-y-6">
                    <DialogHeader>
                        <DialogTitle>{title}</DialogTitle>
                        <DialogDescription>{description}</DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-2">
                        <Label htmlFor="two-factor-current-password">
                            {t('two_factor.current_password')}
                        </Label>
                        <Input
                            id="two-factor-current-password"
                            type="password"
                            autoComplete="current-password"
                            value={password}
                            onChange={(e) => setPassword(e.target.value)}
                            aria-invalid={error !== ''}
                            autoFocus
                            required
                        />
                        <InputError message={error} />
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="secondary"
                            onClick={onClose}
                            disabled={processing}
                        >
                            {t('common.cancel')}
                        </Button>
                        <Button
                            type="submit"
                            variant={destructive ? 'destructive' : 'default'}
                            disabled={processing || password === ''}
                            data-test="two-factor-password-confirm"
                        >
                            {processing && <Loader2 className="animate-spin" />}
                            {confirmLabel}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

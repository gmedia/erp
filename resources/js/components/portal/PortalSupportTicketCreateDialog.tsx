'use client';

import { PortalDialogShell } from '@/components/portal/PortalDialogShell';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { usePortalCreateSupportTicket } from '@/hooks/usePortalQueries';
import type { PortalSupportTicket } from '@/types/portal';
import { parseApiError } from '@/utils/errorHandling';
import { useState, type FormEvent } from 'react';

const CATEGORIES = [
    'billing',
    'delivery',
    'product',
    'technical',
    'general',
] as const;

const PRIORITIES = ['low', 'normal', 'high', 'urgent'] as const;

interface PortalSupportTicketCreateDialogProps {
    open: boolean;
    onClose: () => void;
    onCreated?: (ticket: PortalSupportTicket) => void;
}

/** Form tiket dukungan portal pelanggan; akun & pelanggan dikunci dari sesi portal. */
export function PortalSupportTicketCreateDialog({
    open,
    onClose,
    onCreated,
}: Readonly<PortalSupportTicketCreateDialogProps>) {
    const { t } = useTranslation();
    const create = usePortalCreateSupportTicket();
    const [subject, setSubject] = useState('');
    const [description, setDescription] = useState('');
    const [category, setCategory] = useState('general');
    const [priority, setPriority] = useState('normal');
    const [error, setError] = useState<string | null>(null);

    const reset = (): void => {
        setSubject('');
        setDescription('');
        setCategory('general');
        setPriority('normal');
        setError(null);
    };

    const close = (): void => {
        if (create.isPending) {
            return;
        }

        reset();
        onClose();
    };

    const submit = async (event: FormEvent<HTMLFormElement>): Promise<void> => {
        event.preventDefault();

        if (subject.trim() === '') {
            setError(t('portal_ui.tickets.subject_required'));
            return;
        }

        if (description.trim() === '') {
            setError(t('portal_ui.tickets.description_required'));
            return;
        }

        setError(null);

        try {
            const ticket = await create.mutateAsync({
                subject: subject.trim(),
                description: description.trim(),
                category,
                priority,
            });
            onCreated?.(ticket);
            reset();
            onClose();
        } catch (mutationError) {
            setError(
                parseApiError(mutationError).message ||
                    t('portal_ui.tickets.create_failed'),
            );
        }
    };

    return (
        <PortalDialogShell
            open={open}
            onClose={close}
            title={t('portal_ui.tickets.create_title')}
            description={t('portal_ui.tickets.create_description')}
            testId="portal-ticket-create-dialog"
            footer={
                <>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={close}
                        disabled={create.isPending}
                    >
                        {t('common.cancel')}
                    </Button>
                    <Button
                        type="submit"
                        form="portal-ticket-create-form"
                        disabled={create.isPending}
                        data-testid="portal-ticket-create-submit"
                    >
                        {create.isPending
                            ? t('portal_ui.tickets.creating')
                            : t('portal_ui.tickets.create_submit')}
                    </Button>
                </>
            }
        >
            <form
                id="portal-ticket-create-form"
                className="space-y-3"
                onSubmit={(event) => {
                    void submit(event);
                }}
            >
                <div className="space-y-1">
                    <Label htmlFor="portal-ticket-subject">
                        {t('portal_ui.tickets.subject')}
                    </Label>
                    <Input
                        id="portal-ticket-subject"
                        value={subject}
                        onChange={(event) => setSubject(event.target.value)}
                        maxLength={200}
                        autoComplete="off"
                    />
                </div>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div className="space-y-1">
                        <Label htmlFor="portal-ticket-category">
                            {t('portal_ui.tickets.category')}
                        </Label>
                        <Select value={category} onValueChange={setCategory}>
                            <SelectTrigger id="portal-ticket-category">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {CATEGORIES.map((value) => (
                                    <SelectItem key={value} value={value}>
                                        {t(
                                            `portal_ui.tickets.category_${value}`,
                                        )}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    <div className="space-y-1">
                        <Label htmlFor="portal-ticket-priority">
                            {t('portal_ui.tickets.priority')}
                        </Label>
                        <Select value={priority} onValueChange={setPriority}>
                            <SelectTrigger id="portal-ticket-priority">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {PRIORITIES.map((value) => (
                                    <SelectItem key={value} value={value}>
                                        {t(
                                            `portal_ui.tickets.priority_${value}`,
                                        )}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                </div>

                <div className="space-y-1">
                    <Label htmlFor="portal-ticket-description">
                        {t('portal_ui.tickets.description')}
                    </Label>
                    <Textarea
                        id="portal-ticket-description"
                        rows={4}
                        maxLength={5000}
                        value={description}
                        onChange={(event) => setDescription(event.target.value)}
                    />
                </div>

                {error ? (
                    <p
                        role="alert"
                        className="text-sm text-destructive-foreground"
                    >
                        {error}
                    </p>
                ) : null}
            </form>
        </PortalDialogShell>
    );
}

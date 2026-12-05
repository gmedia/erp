import { AssistantChatPanel } from '@/components/assistant/AssistantChatPanel';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import {
    type AssistantStatusResponse,
    getAssistantStatus,
} from '@/lib/assistant-api';
import { cn } from '@/lib/utils';
import { Bot, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';

/** Batas layar ponsel (Tailwind `sm` = 640px): di bawahnya Sheet jadi layar penuh. */
const MOBILE_QUERY = '(max-width: 639px)';

function useIsPhone(): boolean {
    const [isPhone, setIsPhone] = useState<boolean>(
        () =>
            typeof window !== 'undefined' &&
            window.matchMedia(MOBILE_QUERY).matches,
    );

    useEffect(() => {
        const mql = window.matchMedia(MOBILE_QUERY);
        const onChange = () => setIsPhone(mql.matches);

        mql.addEventListener('change', onChange);

        return () => mql.removeEventListener('change', onChange);
    }, []);

    return isPhone;
}

/**
 * Tombol "Tanya Asisten" di header AppLayout (docs/ai-assistant-design.md §3.6).
 *
 * - Tidak memanggil API bila user tanpa `assistant.use`.
 * - Tidak dirender bila asisten nonaktif (`enabled === false`) atau mode `off`.
 * - Desktop: Sheet kanan. Ponsel: layar penuh dengan safe area dan tautan riwayat.
 */
export function AssistantDrawerTrigger() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canUse = can('assistant.use');

    const [status, setStatus] = useState<AssistantStatusResponse | null>(null);
    const [open, setOpen] = useState(false);
    const [conversationUlid, setConversationUlid] = useState<string | null>(
        null,
    );
    const isPhone = useIsPhone();

    useEffect(() => {
        if (!canUse) {
            return;
        }

        const controller = new AbortController();

        getAssistantStatus(controller.signal)
            .then((response) => {
                if (!controller.signal.aborted) {
                    setStatus(response);
                }
            })
            .catch(() => {
                // Gagal memuat status: sembunyikan tombol, jangan ganggu halaman.
                if (!controller.signal.aborted) {
                    setStatus(null);
                }
            });

        return () => controller.abort();
    }, [canUse]);

    if (
        !canUse ||
        status === null ||
        !status.enabled ||
        status.mode === 'off'
    ) {
        return null;
    }

    const close = () => setOpen(false);

    return (
        <>
            <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => setOpen(true)}
                data-testid="assistant-drawer-trigger"
                aria-label={t('assistant.drawer.open')}
            >
                <Bot className="size-4" />
                <span className="hidden sm:inline">
                    {t('assistant.drawer.open')}
                </span>
            </Button>

            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent
                    side="right"
                    data-testid="assistant-drawer"
                    className={cn(
                        'flex w-full flex-col gap-0 p-0 sm:max-w-lg',
                        isPhone &&
                            'h-dvh max-h-dvh w-screen max-w-none pt-[env(safe-area-inset-top)] pb-[env(safe-area-inset-bottom)]',
                    )}
                >
                    <SheetHeader className="flex-row items-start justify-between gap-2 border-b border-border p-4">
                        <div className="flex min-w-0 flex-col gap-1">
                            <SheetTitle className="flex items-center gap-2">
                                <Bot className="size-4 text-primary" />
                                {t('assistant.drawer.title')}
                            </SheetTitle>
                            <SheetDescription className="break-words">
                                {t('assistant.drawer.description')}
                            </SheetDescription>
                        </div>
                        {isPhone && (
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                onClick={close}
                                aria-label={t('assistant.drawer.close')}
                                data-testid="assistant-drawer-close"
                            >
                                <X className="size-4" />
                            </Button>
                        )}
                    </SheetHeader>

                    <div className="flex min-h-0 flex-1 flex-col gap-3 p-4">
                        <AssistantChatPanel
                            status={status}
                            conversationUlid={conversationUlid}
                            onConversationCreated={setConversationUlid}
                            onNavigate={close}
                        />
                    </div>

                    <div className="flex items-center justify-between gap-2 border-t border-border p-4">
                        <Link
                            to="/assistant"
                            onClick={close}
                            className="text-sm font-medium text-primary underline underline-offset-4"
                            data-testid="assistant-drawer-history"
                        >
                            {t('assistant.drawer.full_history')}
                        </Link>
                        {!isPhone && (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={close}
                            >
                                {t('assistant.drawer.close')}
                            </Button>
                        )}
                    </div>
                </SheetContent>
            </Sheet>
        </>
    );
}

export default AssistantDrawerTrigger;

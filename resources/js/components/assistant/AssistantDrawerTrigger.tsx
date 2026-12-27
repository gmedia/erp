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
import {
    ASSISTANT_DRAWER_OPEN_EVENT,
    type AssistantPageContext,
    buildAssistantDrawerOpenDetail,
    sanitizeAssistantPageContext,
} from '@/lib/assistant-page-context';
import { cn } from '@/lib/utils';
import { Bot } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Link, useLocation } from 'react-router-dom';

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

/** Pertanyaan titipan dari halaman, mis. tombol "Tanya AI" di bantuan halaman. */
interface DrawerPreset {
    initialPrompt: { text: string; nonce: string };
    pageContext: AssistantPageContext;
}

/**
 * Tombol "Tanya Asisten" di header AppLayout (docs/ai-assistant-design.md §3.6).
 *
 * - Tidak memanggil API bila user tanpa `assistant.use`.
 * - Tidak dirender bila asisten nonaktif (`enabled === false`) atau mode `off`.
 * - Desktop: Sheet kanan. Ponsel: layar penuh dengan safe area dan tautan riwayat.
 * - Mode `llm`: event `ASSISTANT_DRAWER_OPEN_EVENT` membuka percakapan baru
 *   dengan pertanyaan yang langsung dikirim.
 */
export function AssistantDrawerTrigger() {
    const { t, locale } = useTranslation();
    const { pathname } = useLocation();
    const { can } = usePermissions();
    const canUse = can('assistant.use');

    const [status, setStatus] = useState<AssistantStatusResponse | null>(null);
    const [open, setOpen] = useState(false);
    const [conversationUlid, setConversationUlid] = useState<string | null>(
        null,
    );
    const [preset, setPreset] = useState<DrawerPreset | null>(null);
    const presetCountRef = useRef(0);
    const isPhone = useIsPhone();
    const acceptsPrompt =
        canUse && status?.enabled === true && status.mode === 'llm';

    useEffect(() => {
        if (!acceptsPrompt) {
            return;
        }

        const openWithPrompt = (event: Event) => {
            const detail = buildAssistantDrawerOpenDetail(
                (event as CustomEvent<unknown>).detail,
            );

            if (detail === null) {
                return;
            }

            presetCountRef.current += 1;
            setConversationUlid(null);
            setPreset({
                initialPrompt: {
                    text: detail.prompt,
                    nonce: String(presetCountRef.current),
                },
                pageContext: detail.pageContext,
            });
            setOpen(true);
        };

        window.addEventListener(ASSISTANT_DRAWER_OPEN_EVENT, openWithPrompt);

        return () =>
            window.removeEventListener(
                ASSISTANT_DRAWER_OPEN_EVENT,
                openWithPrompt,
            );
    }, [acceptsPrompt]);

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
    // Preset dipertahankan sampai dibuka manual agar isi tidak berganti saat
    // animasi tutup.
    const openManually = () => {
        setPreset(null);
        setOpen(true);
    };

    return (
        <>
            <Button
                type="button"
                variant="outline"
                size="sm"
                className="max-md:min-h-11 max-sm:min-w-11"
                onClick={openManually}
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
                        'flex h-full w-full flex-col gap-0 overflow-hidden p-0 sm:max-w-lg',
                        isPhone &&
                            'h-dvh max-h-dvh w-screen max-w-none pt-[env(safe-area-inset-top)]',
                    )}
                >
                    {/* Tombol tutup tunggal: SheetContent sudah merender X bawaan di pojok kanan atas. */}
                    <SheetHeader className="flex-row items-start justify-between gap-2 border-b border-border p-4 pe-12">
                        <div className="flex min-w-0 flex-col gap-1">
                            <SheetTitle className="flex items-center gap-2">
                                <Bot className="size-4 text-primary" />
                                {t('assistant.drawer.title')}
                            </SheetTitle>
                            <SheetDescription className="break-words">
                                {t('assistant.drawer.description')}
                            </SheetDescription>
                        </div>
                    </SheetHeader>

                    <div className="flex min-h-0 flex-1 flex-col gap-3 overflow-hidden p-4">
                        {/* `key`: tiap pertanyaan titipan mulai dari panel bersih. */}
                        <AssistantChatPanel
                            key={preset?.initialPrompt.nonce ?? 'manual'}
                            status={status}
                            conversationUlid={conversationUlid}
                            onConversationCreated={setConversationUlid}
                            onNavigate={close}
                            pageContext={
                                preset?.pageContext ??
                                sanitizeAssistantPageContext({
                                    route: pathname,
                                    locale,
                                })
                            }
                            initialPrompt={preset?.initialPrompt}
                        />
                    </div>

                    <div className="flex shrink-0 items-center justify-between gap-2 border-t border-border bg-background p-4 pb-[max(1rem,env(safe-area-inset-bottom))]">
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

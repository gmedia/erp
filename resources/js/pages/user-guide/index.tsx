'use client';

import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';
import { PAGE_HELP_HIDDEN_KEY } from '@/lib/page-help-map';
import { getToken } from '@/lib/token-storage';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { BookOpen, Loader2 } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { Helmet } from 'react-helmet-async';
import Markdown from 'react-markdown';
import { useSearchParams } from 'react-router-dom';
import remarkGfm from 'remark-gfm';

interface GuideItem {
    slug: string;
    title: string;
}

interface GuideContent {
    slug: string;
    title: string;
    content: string;
}

const GUIDE_TITLE_KEYS: Record<string, string> = {
    'audit-logs': 'page.user_guide.audit_logs',
};

async function fetchWithAuth(url: string) {
    const apiToken = getToken() || '';
    return fetch(url, {
        headers: {
            Authorization: `Bearer ${apiToken}`,
            'X-Requested-With': 'XMLHttpRequest',
        },
    });
}

export default function UserGuidePage() {
    const { t } = useTranslation();
    const [searchParams] = useSearchParams();
    const requestedSlug = searchParams.get('slug');
    const resolveGuideTitle = (guide: GuideItem) => {
        const titleKey = GUIDE_TITLE_KEYS[guide.slug];

        return titleKey
            ? t(titleKey)
            : guide.title.replace(
                  /^(User Guide:|Panduan Pengguna:|Panduan:)\s*/i,
                  '',
              );
    };
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('menu.dashboard'), href: '/dashboard' },
        { title: t('shell.user_guide'), href: '/user-guide' },
    ];
    const [guides, setGuides] = useState<GuideItem[]>([]);
    const [activeSlug, setActiveSlug] = useState<string | null>(null);
    const [content, setContent] = useState<GuideContent | null>(null);
    const [loading, setLoading] = useState(true);
    const [contentLoading, setContentLoading] = useState(false);
    const [helpHidden, setHelpHidden] = useState<boolean>(() => {
        if (typeof localStorage === 'undefined') {
            return false;
        }

        return localStorage.getItem(PAGE_HELP_HIDDEN_KEY) === '1';
    });

    useEffect(() => {
        void fetchWithAuth('/api/user-guide')
            .then((r) => r.json())
            .then((json) => {
                const data: GuideItem[] = json.data || [];
                setGuides(data);
                if (data.length > 0) {
                    const initialSlug =
                        requestedSlug &&
                        data.some((guide) => guide.slug === requestedSlug)
                            ? requestedSlug
                            : (data[0]?.slug ?? null);
                    setActiveSlug(initialSlug);
                }
                setLoading(false);
            });
    }, [requestedSlug]);

    const toggleHelpPreference = () => {
        const nextHidden = !helpHidden;

        if (typeof localStorage !== 'undefined') {
            if (nextHidden) {
                localStorage.setItem(PAGE_HELP_HIDDEN_KEY, '1');
            } else {
                localStorage.removeItem(PAGE_HELP_HIDDEN_KEY);
            }
        }

        setHelpHidden(nextHidden);
    };

    useEffect(() => {
        if (!activeSlug) return;
        setContentLoading(true);
        void fetchWithAuth(`/api/user-guide/${activeSlug}`)
            .then((r) => r.json())
            .then((json) => {
                setContent(json.data || null);
                setContentLoading(false);
            });
    }, [activeSlug]);

    if (loading) {
        return (
            <AppLayout breadcrumbs={breadcrumbs}>
                <div className="flex h-[60vh] items-center justify-center">
                    <Loader2 className="h-8 w-8 animate-spin text-muted-foreground" />
                </div>
            </AppLayout>
        );
    }

    let mainContent: ReactNode;
    if (contentLoading) {
        mainContent = (
            <div className="flex items-center justify-center py-12">
                <Loader2 className="h-6 w-6 animate-spin text-muted-foreground" />
            </div>
        );
    } else if (content) {
        mainContent = (
            <article className="prose max-w-none dark:prose-invert prose-headings:scroll-mt-20 prose-headings:text-foreground prose-h1:text-2xl prose-h2:border-b prose-h2:border-border prose-h2:pb-2 prose-h2:text-lg prose-h3:text-base prose-p:text-foreground/90 prose-a:text-primary prose-a:underline prose-blockquote:border-l-primary/50 prose-blockquote:text-muted-foreground prose-strong:text-foreground prose-code:rounded prose-code:border prose-code:border-border prose-code:bg-muted prose-code:px-1.5 prose-code:py-0.5 prose-code:text-sm prose-code:text-foreground prose-pre:rounded-lg prose-pre:border prose-pre:border-border prose-pre:bg-muted prose-pre:p-4 prose-pre:text-foreground prose-li:text-foreground/90 prose-table:text-sm prose-th:bg-muted/50 prose-th:px-3 prose-th:py-2 prose-th:text-foreground prose-td:border prose-td:border-border prose-td:px-3 prose-td:py-2">
                <Markdown remarkPlugins={[remarkGfm]}>
                    {content.content}
                </Markdown>
            </article>
        );
    } else {
        mainContent = (
            <div className="flex flex-col items-center justify-center py-12 text-muted-foreground">
                <BookOpen className="mb-4 h-12 w-12" />
                <p>Pilih panduan dari menu di samping</p>
            </div>
        );
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Helmet>
                <title>{t('shell.user_guide')}</title>
            </Helmet>

            <div className="px-4 py-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <Heading
                        title={t('shell.user_guide')}
                        description="Panduan penggunaan aplikasi ERP"
                    />
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={toggleHelpPreference}
                        data-testid="page-help-preference-toggle"
                    >
                        {helpHidden
                            ? t('pageHelp.show_button')
                            : t('pageHelp.hide_button')}
                    </Button>
                </div>

                <div className="flex flex-col lg:flex-row lg:space-x-12">
                    <aside className="w-full max-w-xl lg:w-56">
                        <nav className="flex flex-col space-y-1">
                            {guides.map((guide) => (
                                <Button
                                    key={guide.slug}
                                    size="sm"
                                    variant="ghost"
                                    className={cn(
                                        'w-full justify-start gap-2',
                                        {
                                            'bg-muted':
                                                activeSlug === guide.slug,
                                        },
                                    )}
                                    onClick={() => setActiveSlug(guide.slug)}
                                >
                                    <BookOpen className="h-4 w-4 shrink-0" />
                                    <span className="truncate text-left">
                                        {resolveGuideTitle(guide)}
                                    </span>
                                </Button>
                            ))}
                        </nav>
                    </aside>

                    <Separator className="my-6 lg:hidden" />

                    <div className="min-w-0 flex-1">{mainContent}</div>
                </div>
            </div>
        </AppLayout>
    );
}

'use client';

import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Separator } from '@/components/ui/separator';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';
import { markdownHeadingSlug } from '@/lib/markdown-heading-slug';
import { PAGE_HELP_HIDDEN_KEY } from '@/lib/page-help-map';
import { getToken } from '@/lib/token-storage';
import { resolveUserGuideMarkdownHref } from '@/lib/user-guide-markdown-link';
import { type BreadcrumbItem } from '@/types';
import {
    BookOpen,
    ChevronRight,
    Eye,
    EyeOff,
    Loader2,
    Search,
} from 'lucide-react';
import {
    isValidElement,
    useCallback,
    useEffect,
    useMemo,
    useState,
    type ReactNode,
} from 'react';
import { Helmet } from 'react-helmet-async';
import Markdown, { type Components } from 'react-markdown';
import { Link, useLocation, useSearchParams } from 'react-router-dom';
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

function headingText(children: ReactNode): string {
    if (typeof children === 'string' || typeof children === 'number') {
        return String(children);
    }
    if (Array.isArray(children)) {
        return children.map(headingText).join('');
    }
    if (isValidElement<{ children?: ReactNode }>(children)) {
        return headingText(children.props.children);
    }

    return '';
}

const MARKDOWN_LINK_CLASS =
    'font-medium text-primary underline decoration-primary/40 underline-offset-4 transition-colors hover:decoration-primary';

function MarkdownAnchor({
    href,
    children,
}: {
    href?: string;
    children?: ReactNode;
}) {
    const resolved = resolveUserGuideMarkdownHref(href);

    if (resolved.isSpaLink) {
        return (
            <Link to={resolved.to} className={MARKDOWN_LINK_CLASS}>
                {children}
            </Link>
        );
    }

    if (resolved.external) {
        return (
            <a
                href={resolved.to}
                target="_blank"
                rel="noopener noreferrer"
                className={MARKDOWN_LINK_CLASS}
            >
                {children}
            </a>
        );
    }

    return (
        <a href={resolved.to} className={MARKDOWN_LINK_CLASS}>
            {children}
        </a>
    );
}

const MARKDOWN_COMPONENTS: Components = {
    table: ({ children }) => (
        <div className="w-full max-w-full overflow-x-auto">
            <table>{children}</table>
        </div>
    ),
    h2: ({ children }) => (
        <h2
            id={markdownHeadingSlug(headingText(children))}
            className="scroll-mt-20"
        >
            {children}
        </h2>
    ),
    a: ({ href, children }) => (
        <MarkdownAnchor href={href}>{children}</MarkdownAnchor>
    ),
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
    const location = useLocation();
    const [searchParams] = useSearchParams();
    const requestedSlug = searchParams.get('slug');
    const resolveGuideTitle = useCallback(
        (guide: GuideItem) => {
            const titleKey = GUIDE_TITLE_KEYS[guide.slug];

            return titleKey
                ? t(titleKey)
                : guide.title.replace(
                      /^(User Guide:|Panduan Pengguna:|Panduan:)\s*/i,
                      '',
                  );
        },
        [t],
    );
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('menu.dashboard'), href: '/dashboard' },
        { title: t('shell.user_guide'), href: '/user-guide' },
    ];
    const [guides, setGuides] = useState<GuideItem[]>([]);
    const [activeSlug, setActiveSlug] = useState<string | null>(null);
    const [content, setContent] = useState<GuideContent | null>(null);
    const [loading, setLoading] = useState(true);
    const [contentLoading, setContentLoading] = useState(false);
    const [query, setQuery] = useState('');
    const filteredGuides = useMemo(() => {
        const needle = query.trim().toLowerCase();

        if (!needle) {
            return guides;
        }

        return guides.filter((guide) =>
            [resolveGuideTitle(guide), guide.slug].some((value) =>
                value.toLowerCase().includes(needle),
            ),
        );
    }, [guides, query, resolveGuideTitle]);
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

    useEffect(() => {
        if (!content || contentLoading) return;
        const hashRaw = location.hash.startsWith('#')
            ? location.hash.slice(1)
            : '';
        let target = searchParams.get('section') ?? '';
        if (hashRaw) {
            try {
                target = decodeURIComponent(hashRaw);
            } catch {
                target = hashRaw;
            }
        }
        if (!target) return;
        const timer = window.setTimeout(() => {
            const el = document.getElementById(target);
            if (el) {
                el.scrollIntoView({ block: 'start', behavior: 'auto' });
            }
        }, 80);

        return () => window.clearTimeout(timer);
    }, [content, contentLoading, location.hash, searchParams]);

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
            <article className="prose max-w-full min-w-0 break-words dark:prose-invert prose-headings:scroll-mt-20 prose-headings:text-foreground prose-h1:text-2xl prose-h2:border-b prose-h2:border-border prose-h2:pb-2 prose-h2:text-lg prose-h3:text-base prose-p:text-foreground/90 prose-a:text-primary prose-a:underline prose-blockquote:border-l-primary/50 prose-blockquote:text-muted-foreground prose-strong:text-foreground prose-code:rounded prose-code:border prose-code:border-border prose-code:bg-muted prose-code:px-1.5 prose-code:py-0.5 prose-code:text-sm prose-code:text-foreground prose-pre:rounded-lg prose-pre:border prose-pre:border-border prose-pre:bg-muted prose-pre:p-4 prose-pre:text-foreground prose-li:text-foreground/90 prose-table:text-sm prose-th:bg-muted/50 prose-th:px-3 prose-th:py-2 prose-th:text-foreground prose-td:border prose-td:border-border prose-td:px-3 prose-td:py-2">
                <Markdown
                    remarkPlugins={[remarkGfm]}
                    components={MARKDOWN_COMPONENTS}
                >
                    {content.content}
                </Markdown>
            </article>
        );
    } else {
        mainContent = (
            <div className="flex flex-col items-center justify-center py-12 text-center text-muted-foreground">
                <BookOpen className="mb-4 h-12 w-12" />
                <p>{t('user_guide.empty_selection')}</p>
            </div>
        );
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Helmet>
                <title>{t('shell.user_guide')}</title>
            </Helmet>

            <div className="px-4 py-4 lg:py-6">
                <div className="mb-4 flex flex-wrap items-center justify-between gap-3 lg:mb-8 [&>div:first-child]:mb-0">
                    <Heading
                        title={t('shell.user_guide')}
                        description={t('user_guide.description')}
                    />
                    <Button
                        type="button"
                        variant="secondary"
                        size="sm"
                        className="min-h-11"
                        onClick={toggleHelpPreference}
                        data-testid="page-help-preference-toggle"
                    >
                        {helpHidden ? (
                            <Eye aria-hidden="true" />
                        ) : (
                            <EyeOff aria-hidden="true" />
                        )}
                        {helpHidden
                            ? t('pageHelp.show_button')
                            : t('pageHelp.hide_button')}
                    </Button>
                </div>

                <div className="grid grid-cols-1 gap-4 lg:grid-cols-[16rem_minmax(0,1fr)] lg:gap-10">
                    <aside className="min-w-0 space-y-2">
                        <div className="relative">
                            <Search
                                aria-hidden="true"
                                className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground"
                            />
                            <Input
                                type="search"
                                value={query}
                                onChange={(event) =>
                                    setQuery(event.target.value)
                                }
                                placeholder={t('user_guide.search_placeholder')}
                                aria-label={t('user_guide.search_label')}
                                className="rounded-lg pl-8 max-md:h-11"
                                data-testid="user-guide-search"
                            />
                        </div>
                        <p
                            className="px-1 text-xs text-muted-foreground"
                            aria-live="polite"
                        >
                            {t('user_guide.result_count', {
                                count: String(filteredGuides.length),
                            })}
                        </p>
                        {filteredGuides.length === 0 ? (
                            <p className="px-1 py-3 text-sm text-muted-foreground">
                                {t('user_guide.no_results')}
                            </p>
                        ) : (
                            <nav
                                aria-label={t('user_guide.list_label')}
                                className="flex max-h-72 flex-col gap-1 overflow-y-auto p-0.5 lg:max-h-none lg:overflow-visible"
                                data-testid="user-guide-list"
                            >
                                {filteredGuides.map((guide) => {
                                    const active = activeSlug === guide.slug;

                                    return (
                                        <Button
                                            key={guide.slug}
                                            type="button"
                                            size="sm"
                                            variant={
                                                active ? 'secondary' : 'ghost'
                                            }
                                            className="h-auto min-h-11 w-full shrink-0 justify-start gap-2 rounded-lg py-2 text-left break-words whitespace-normal"
                                            aria-current={
                                                active ? 'page' : undefined
                                            }
                                            onClick={() =>
                                                setActiveSlug(guide.slug)
                                            }
                                        >
                                            <BookOpen aria-hidden="true" />
                                            <span className="min-w-0 flex-1">
                                                {resolveGuideTitle(guide)}
                                            </span>
                                            <ChevronRight
                                                aria-hidden="true"
                                                className="text-muted-foreground"
                                            />
                                        </Button>
                                    );
                                })}
                            </nav>
                        )}
                    </aside>

                    <Separator className="lg:hidden" />

                    <div className="min-w-0">{mainContent}</div>
                </div>
            </div>
        </AppLayout>
    );
}

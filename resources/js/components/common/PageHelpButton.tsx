import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetFooter,
    SheetHeader,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import axiosInstance from '@/lib/axios';
import {
    PAGE_HELP_HIDDEN_KEY,
    resolvePageHelpTarget,
} from '@/lib/page-help-map';
import { useQuery } from '@tanstack/react-query';
import { CircleHelp, Loader2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Link, useLocation } from 'react-router-dom';

interface PageHelpSummary {
    slug: string;
    section?: string | null;
    title: string;
    summary: string;
    steps: string[];
}

function readHiddenPreference(): boolean {
    if (typeof localStorage === 'undefined') {
        return false;
    }

    return localStorage.getItem(PAGE_HELP_HIDDEN_KEY) === '1';
}

function stripGuidePrefix(title: string): string {
    return title.replace(/^(User Guide:|Panduan Pengguna:|Panduan:)\s*/i, '');
}

export function PageHelpButton({
    pageTitle,
}: Readonly<{ pageTitle?: string }>) {
    const { t } = useTranslation();
    const { user, contextualHelpEnabled } = useAuth();
    const { pathname } = useLocation();
    const { slug, section } = resolvePageHelpTarget(pathname);
    const [open, setOpen] = useState(false);
    const [hidden, setHidden] = useState(readHiddenPreference);

    useEffect(() => {
        setHidden(readHiddenPreference());
    }, [pathname]);

    const { data, isLoading, isError } = useQuery<PageHelpSummary>({
        queryKey: ['page-help', slug, section],
        queryFn: async () => {
            const response = await axiosInstance.get(
                `/api/user-guide/${slug ?? ''}/summary`,
                section ? { params: { section } } : undefined,
            );

            return response.data.data as PageHelpSummary;
        },
        enabled: open && Boolean(slug),
        retry: false,
        staleTime: 5 * 60 * 1000,
    });

    if (!user || !contextualHelpEnabled || hidden) {
        return null;
    }

    const guideTitle = data?.title ? stripGuidePrefix(data.title) : undefined;
    const title = pageTitle || guideTitle || t('pageHelp.title');
    const summary = !slug
        ? t('pageHelp.generic_summary')
        : data?.summary ||
          (isError ? t('pageHelp.load_error') : t('pageHelp.generic_summary'));
    const steps = data?.steps ?? [];

    const hideHelp = () => {
        if (typeof localStorage !== 'undefined') {
            localStorage.setItem(PAGE_HELP_HIDDEN_KEY, '1');
        }

        setHidden(true);
        setOpen(false);
    };

    return (
        <Sheet open={open} onOpenChange={setOpen}>
            <SheetTrigger asChild>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    className="shrink-0 text-muted-foreground"
                    aria-label={t('pageHelp.button_label')}
                    data-testid="page-help-button"
                >
                    <CircleHelp className="size-5" />
                </Button>
            </SheetTrigger>
            <SheetContent
                side="right"
                className="w-full sm:max-w-md"
                data-testid="page-help-panel"
            >
                <SheetHeader>
                    <SheetTitle>{title}</SheetTitle>
                    <SheetDescription>
                        {t('pageHelp.description')}
                    </SheetDescription>
                </SheetHeader>

                <div className="min-h-0 flex-1 space-y-6 overflow-y-auto px-4 pb-4">
                    <section className="space-y-2">
                        <h3 className="text-sm font-semibold text-foreground">
                            {t('pageHelp.overview_heading')}
                        </h3>
                        {isLoading ? (
                            <div className="flex items-center gap-2 text-sm text-muted-foreground">
                                <Loader2 className="size-4 animate-spin" />
                                {t('pageHelp.loading')}
                            </div>
                        ) : (
                            <p
                                className="text-sm leading-relaxed whitespace-pre-line text-muted-foreground"
                                data-testid="page-help-summary"
                            >
                                {summary}
                            </p>
                        )}
                    </section>

                    {steps.length > 0 ? (
                        <section className="space-y-2">
                            <h3 className="text-sm font-semibold text-foreground">
                                {t('pageHelp.steps_heading')}
                            </h3>
                            <ol
                                className="list-decimal space-y-1.5 pl-5 text-sm text-muted-foreground"
                                data-testid="page-help-steps"
                            >
                                {steps.map((step, index) => (
                                    <li key={`${index}-${step}`}>{step}</li>
                                ))}
                            </ol>
                        </section>
                    ) : null}
                </div>

                <SheetFooter>
                    {slug ? (
                        <Button asChild>
                            <Link
                                to={`/user-guide?slug=${encodeURIComponent(slug)}${section ? `#${encodeURIComponent(section)}` : ''}`}
                                data-testid="page-help-guide-link"
                            >
                                {t('pageHelp.read_full_guide')}
                            </Link>
                        </Button>
                    ) : (
                        <Button asChild>
                            <Link
                                to="/user-guide"
                                data-testid="page-help-guide-link"
                            >
                                {t('pageHelp.open_guide_list')}
                            </Link>
                        </Button>
                    )}
                    <Button
                        type="button"
                        variant="ghost"
                        onClick={hideHelp}
                        data-testid="page-help-hide"
                    >
                        {t('pageHelp.hide_button')}
                    </Button>
                </SheetFooter>
            </SheetContent>
        </Sheet>
    );
}

export default PageHelpButton;

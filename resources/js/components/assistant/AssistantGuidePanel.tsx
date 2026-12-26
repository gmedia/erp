import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/contexts/i18n-context';
import {
    type AssistantApiError,
    type AssistantGuideHit,
    searchAssistantGuides,
} from '@/lib/assistant-api';
import { sanitizeAssistantUrl } from '@/lib/assistant-url';
import { Search } from 'lucide-react';
import { type FormEvent, useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';

interface AssistantGuidePanelProps {
    /** Dipanggil setelah tautan panduan diklik (mis. untuk menutup Sheet di ponsel). */
    onNavigate?: () => void;
}

const MIN_QUERY_LENGTH = 2;

/**
 * Mode panduan tanpa LLM (O2, docs/ai-assistant-design.md §3.6): pencarian
 * panduan lokal lewat `GET /api/assistant/guides/search`.
 */
export function AssistantGuidePanel({ onNavigate }: AssistantGuidePanelProps) {
    const { t } = useTranslation();
    const [query, setQuery] = useState('');
    const [results, setResults] = useState<AssistantGuideHit[] | null>(null);
    const [isLoading, setIsLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const abortRef = useRef<AbortController | null>(null);

    // Batalkan permintaan yang masih berjalan saat unmount.
    useEffect(() => {
        return () => abortRef.current?.abort();
    }, []);

    const runSearch = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        const trimmed = query.trim();

        if (trimmed.length < MIN_QUERY_LENGTH) {
            setError(t('assistant.guide.too_short'));
            return;
        }

        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;

        setIsLoading(true);
        setError(null);

        try {
            const response = await searchAssistantGuides(
                trimmed,
                controller.signal,
            );
            setResults(response.results);
        } catch (caught) {
            if (controller.signal.aborted) {
                return;
            }
            const apiError = caught as AssistantApiError;
            setResults([]);
            setError(
                apiError.status === 429
                    ? t('assistant.errors.rate_limited')
                    : t('assistant.errors.generic'),
            );
        } finally {
            if (!controller.signal.aborted) {
                setIsLoading(false);
            }
        }
    };

    return (
        <div className="flex min-h-0 min-w-0 flex-1 flex-col gap-4 overflow-y-auto">
            <p className="text-sm text-muted-foreground">
                {t('assistant.guide.intro')}
            </p>

            <form onSubmit={runSearch} className="flex items-center gap-2">
                <Input
                    type="search"
                    value={query}
                    onChange={(event) => setQuery(event.target.value)}
                    placeholder={t('assistant.guide.placeholder')}
                    aria-label={t('assistant.guide.placeholder')}
                    maxLength={255}
                    className="min-w-0 flex-1"
                    data-testid="assistant-guide-input"
                />
                <Button
                    type="submit"
                    className="shrink-0 max-md:min-h-11"
                    disabled={isLoading}
                    data-testid="assistant-guide-submit"
                >
                    <Search className="size-4" />
                    {t('assistant.guide.search')}
                </Button>
            </form>

            {error && (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            )}

            {results !== null && results.length === 0 && !error && (
                <p
                    className="text-sm text-muted-foreground"
                    data-testid="assistant-guide-empty"
                >
                    {t('assistant.guide.no_results')}
                </p>
            )}

            {results !== null && results.length > 0 && (
                <ul
                    className="flex flex-col gap-3"
                    data-testid="assistant-guide-results"
                >
                    {results.map((hit, index) => {
                        const safeUrl = sanitizeAssistantUrl(hit.url);

                        return (
                            <li
                                key={`${hit.source}-${hit.anchor ?? ''}-${index}`}
                            >
                                <Card>
                                    <CardContent className="flex flex-col gap-2 p-4">
                                        <h3 className="text-sm font-semibold break-words text-foreground">
                                            {hit.heading}
                                        </h3>
                                        <p className="text-sm break-words text-muted-foreground">
                                            {hit.snippet}
                                        </p>
                                        {safeUrl !== null ? (
                                            <Link
                                                to={safeUrl}
                                                onClick={onNavigate}
                                                className="text-sm font-medium text-primary underline underline-offset-4"
                                            >
                                                {t('assistant.guide.open')}
                                            </Link>
                                        ) : null}
                                    </CardContent>
                                </Card>
                            </li>
                        );
                    })}
                </ul>
            )}
        </div>
    );
}

export default AssistantGuidePanel;

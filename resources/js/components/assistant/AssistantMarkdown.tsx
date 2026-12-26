import {
    assistantMarkdownUrlTransform,
    sanitizeAssistantUrl,
} from '@/lib/assistant-url';
import type { ComponentPropsWithoutRef } from 'react';
import Markdown, { type Components } from 'react-markdown';
import { Link } from 'react-router-dom';
import remarkGfm from 'remark-gfm';

interface AssistantMarkdownProps {
    content: string;
    /** Dipanggil setelah tautan internal diklik (mis. untuk menutup Sheet di ponsel). */
    onNavigate?: () => void;
}

const markdownComponents = (onNavigate?: () => void): Components => ({
    a({ href, children }: ComponentPropsWithoutRef<'a'>) {
        const safeHref = href ? sanitizeAssistantUrl(href) : null;

        // Tautan yang ditolak menjadi teks biasa, bukan <a>.
        if (safeHref === null) {
            return <span>{children}</span>;
        }

        return (
            <Link
                to={safeHref}
                onClick={onNavigate}
                className="font-medium break-all text-info underline decoration-info/50 decoration-2 underline-offset-4 transition-colors hover:text-info/80 hover:decoration-info focus-visible:rounded-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
            >
                {children}
            </Link>
        );
    },
    code({ children, className }: ComponentPropsWithoutRef<'code'>) {
        return (
            <code
                className={
                    className ??
                    'rounded border border-border bg-muted px-1 py-0.5 text-sm text-foreground'
                }
            >
                {children}
            </code>
        );
    },
    table({ children }: ComponentPropsWithoutRef<'table'>) {
        return (
            <div className="my-2 max-w-full overflow-x-auto rounded-md border border-border">
                <table className="w-max min-w-full border-collapse text-sm">
                    {children}
                </table>
            </div>
        );
    },
    th({ children }: ComponentPropsWithoutRef<'th'>) {
        return (
            <th className="border border-border bg-muted/50 px-2 py-1.5 text-left align-top font-semibold text-foreground">
                {children}
            </th>
        );
    },
    td({ children }: ComponentPropsWithoutRef<'td'>) {
        return (
            <td className="border border-border px-2 py-1.5 align-top text-foreground">
                {children}
            </td>
        );
    },
});

export function AssistantMarkdown({
    content,
    onNavigate,
}: AssistantMarkdownProps) {
    return (
        <div className="max-w-full min-w-0 space-y-2 text-sm break-words text-foreground [&_li]:ml-4 [&_li]:list-disc [&_ol_li]:list-decimal [&_p]:leading-relaxed">
            <Markdown
                remarkPlugins={[remarkGfm]}
                skipHtml
                disallowedElements={['img']}
                urlTransform={assistantMarkdownUrlTransform}
                components={markdownComponents(onNavigate)}
            >
                {content}
            </Markdown>
        </div>
    );
}

export default AssistantMarkdown;

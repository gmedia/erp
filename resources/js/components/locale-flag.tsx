import { Globe } from 'lucide-react';

interface LocaleFlagProps {
    readonly locale: string;
    readonly className?: string;
}

const DEFAULT_FLAG_CLASS = 'h-3.5 w-5 shrink-0 rounded-[2px]';

const STAR_COLUMNS = [1.5, 3.5, 5.5, 7.5];
const STAR_ROWS = [1.5, 3.5, 5.5];

function IndonesiaFlag({ className }: { readonly className?: string }) {
    return (
        <svg
            viewBox="0 0 24 16"
            className={className ?? DEFAULT_FLAG_CLASS}
            aria-hidden="true"
            data-testid="locale-flag-id"
        >
            <rect width="24" height="8" fill="#E11D2E" />
            <rect y="8" width="24" height="8" fill="#FFFFFF" />
            <rect
                width="24"
                height="16"
                fill="none"
                stroke="currentColor"
                strokeOpacity="0.18"
            />
        </svg>
    );
}

function EnglishFlag({ className }: { readonly className?: string }) {
    return (
        <svg
            viewBox="0 0 24 16"
            className={className ?? DEFAULT_FLAG_CLASS}
            aria-hidden="true"
            data-testid="locale-flag-en"
        >
            <rect width="24" height="16" fill="#FFFFFF" />
            <rect y="0" width="24" height="1.23" fill="#B22234" />
            <rect y="2.46" width="24" height="1.23" fill="#B22234" />
            <rect y="4.92" width="24" height="1.23" fill="#B22234" />
            <rect y="7.38" width="24" height="1.23" fill="#B22234" />
            <rect y="9.85" width="24" height="1.23" fill="#B22234" />
            <rect y="12.31" width="24" height="1.23" fill="#B22234" />
            <rect y="14.77" width="24" height="1.23" fill="#B22234" />
            <rect width="10" height="8.6" fill="#3C3B6E" />
            {STAR_ROWS.map((cy) =>
                STAR_COLUMNS.map((cx) => (
                    <circle
                        key={`${cx}-${cy}`}
                        cx={cx}
                        cy={cy}
                        r="0.55"
                        fill="#FFFFFF"
                    />
                )),
            )}
            <rect
                width="24"
                height="16"
                fill="none"
                stroke="currentColor"
                strokeOpacity="0.18"
            />
        </svg>
    );
}

/**
 * Small inline SVG locale flag. Flags are drawn as SVG instead of emoji so
 * they render identically regardless of the system emoji font (emoji flags
 * often show as "▯▯" when the font lacks regional-indicator glyphs).
 */
export function LocaleFlag({ locale, className }: LocaleFlagProps) {
    if (locale === 'id') {
        return <IndonesiaFlag className={className} />;
    }

    if (locale === 'en') {
        return <EnglishFlag className={className} />;
    }

    return <Globe className={className ?? 'h-4 w-4'} aria-hidden="true" />;
}

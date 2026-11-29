'use client';

import { Button } from '@/components/ui/button';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useTranslation } from '@/contexts/i18n-context';
import { useContextualHelpEnabled } from '@/hooks/useContextualHelpEnabled';
import { cn } from '@/lib/utils';
import { Info } from 'lucide-react';
import { type ReactNode, useState } from 'react';

interface HelpHintProps {
    /** Translation key suffix: reads `help.{term}.label` and `help.{term}.description`. */
    readonly term: string;
    readonly className?: string;
}

/**
 * Contextual help icon for difficult accounting and report terms.
 * Hover/focus shows a tooltip on pointer devices; tap, click, or Enter opens a popover.
 */
export function HelpHint({ term, className }: HelpHintProps) {
    const { t } = useTranslation();
    const enabled = useContextualHelpEnabled();
    const [tooltipOpen, setTooltipOpen] = useState(false);
    const [popoverOpen, setPopoverOpen] = useState(false);

    if (!enabled) {
        return null;
    }

    const labelKey = `help.${term}.label`;
    const descriptionKey = `help.${term}.description`;
    const label = t(labelKey);
    const description = t(descriptionKey);
    const ariaLabel = t('help.aria_label', {
        term: label === labelKey ? term : label,
    });

    return (
        <Popover open={popoverOpen} onOpenChange={setPopoverOpen}>
            <Tooltip
                open={tooltipOpen && !popoverOpen}
                onOpenChange={setTooltipOpen}
            >
                <TooltipTrigger asChild>
                    <PopoverTrigger asChild>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            className={cn(
                                'size-7 shrink-0 text-muted-foreground hover:text-foreground',
                                className,
                            )}
                            aria-label={ariaLabel}
                            data-testid={`help-hint-${term}`}
                            onMouseEnter={() => setTooltipOpen(true)}
                            onMouseLeave={() => setTooltipOpen(false)}
                            onFocus={() => setTooltipOpen(true)}
                            onBlur={() => setTooltipOpen(false)}
                        >
                            <Info className="size-3.5" aria-hidden="true" />
                        </Button>
                    </PopoverTrigger>
                </TooltipTrigger>
                <TooltipContent
                    side="top"
                    data-testid={`help-hint-tooltip-${term}`}
                >
                    {description}
                </TooltipContent>
            </Tooltip>
            <PopoverContent
                align="start"
                className="max-w-xs text-sm"
                data-testid={`help-hint-popover-${term}`}
            >
                {description}
            </PopoverContent>
        </Popover>
    );
}

/**
 * Places a HelpHint next to a field label without nesting a button inside the label element.
 */
export function HelpHintLabel({
    hint,
    children,
}: Readonly<{ hint?: string; children: ReactNode }>) {
    if (!hint) {
        return <>{children}</>;
    }

    return (
        <span className="inline-flex items-center gap-1.5">
            {children}
            <HelpHint term={hint} />
        </span>
    );
}

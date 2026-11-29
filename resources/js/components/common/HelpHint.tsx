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
import { type ReactNode, useEffect, useState } from 'react';

interface HelpHintProps {
    /** Translation key suffix: reads `help.{term}.label` and `help.{term}.description`. */
    readonly term: string;
    readonly className?: string;
}

/** Pointer devices with real hover; touch screens fall back to the popover only. */
const HOVER_POINTER_QUERY = '(hover: hover) and (pointer: fine)';

function useHoverTooltipEnabled(): boolean {
    const [enabled, setEnabled] = useState(() =>
        typeof window === 'undefined'
            ? false
            : window.matchMedia(HOVER_POINTER_QUERY).matches,
    );

    useEffect(() => {
        const query = window.matchMedia(HOVER_POINTER_QUERY);
        const update = () => setEnabled(query.matches);
        update();
        query.addEventListener('change', update);

        return () => query.removeEventListener('change', update);
    }, []);

    return enabled;
}

/**
 * Contextual help icon for difficult accounting and report terms.
 * Pointer devices show a tooltip on hover/focus; touch devices and explicit
 * clicks/keyboard activation open the popover. Only one surface is ever open.
 */
export function HelpHint({ term, className }: HelpHintProps) {
    const { t } = useTranslation();
    const enabled = useContextualHelpEnabled();
    const hoverTooltip = useHoverTooltipEnabled();
    const [tooltipOpen, setTooltipOpen] = useState(false);
    const [popoverOpen, setPopoverOpen] = useState(false);

    if (!enabled) {
        return null;
    }

    const descriptionKey = `help.${term}.description`;
    const description = t(descriptionKey);
    // Keep the accessible name generic: embedding the field label here would
    // make `getByLabel('<field label>')` also match the help button, which
    // breaks strict locators on existing forms.
    const ariaLabel = t('help.aria_label');

    const trigger = (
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
                onMouseEnter={
                    hoverTooltip ? () => setTooltipOpen(true) : undefined
                }
                onMouseLeave={
                    hoverTooltip ? () => setTooltipOpen(false) : undefined
                }
                onFocus={hoverTooltip ? () => setTooltipOpen(true) : undefined}
                onBlur={hoverTooltip ? () => setTooltipOpen(false) : undefined}
            >
                <Info className="size-3.5" aria-hidden="true" />
            </Button>
        </PopoverTrigger>
    );

    return (
        <Popover open={popoverOpen} onOpenChange={setPopoverOpen}>
            {hoverTooltip ? (
                <Tooltip
                    open={tooltipOpen && !popoverOpen}
                    onOpenChange={setTooltipOpen}
                >
                    <TooltipTrigger asChild>{trigger}</TooltipTrigger>
                    <TooltipContent
                        side="top"
                        className="z-[60] bg-foreground text-background"
                        arrowClassName="bg-foreground fill-foreground"
                        style={{ animation: 'none' }}
                        data-testid={`help-hint-tooltip-${term}`}
                    >
                        {description}
                    </TooltipContent>
                </Tooltip>
            ) : (
                trigger
            )}
            <PopoverContent
                align="start"
                sideOffset={6}
                avoidCollisions
                collisionPadding={{ top: 12, right: 12, bottom: 96, left: 12 }}
                className={cn(
                    'z-[70] max-w-xs border bg-popover text-sm text-popover-foreground shadow-lg',
                    'data-[state=closed]:animate-none data-[state=open]:animate-none',
                )}
                style={{ animation: 'none' }}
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

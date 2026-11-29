'use client';

import { LocaleFlag } from '@/components/locale-flag';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useLocale } from '@/contexts/i18n-context';
import { getLocaleLabel } from '@/lib/locale-labels';
import { Globe } from 'lucide-react';

export function LanguageSwitcher() {
    const { locale, availableLocales, setLocale } = useLocale();

    const currentLocaleLabel = getLocaleLabel(locale);

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    variant="ghost"
                    size="sm"
                    className="w-full justify-start gap-2 max-md:h-11"
                >
                    <Globe className="h-4 w-4" />
                    <span className="flex items-center gap-2">
                        <LocaleFlag locale={locale} />
                        <span className="group-data-[collapsible=icon]:hidden">
                            {currentLocaleLabel}
                        </span>
                    </span>
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent
                align="start"
                className="z-[60] w-40 bg-popover text-popover-foreground shadow-md"
            >
                {availableLocales.map((loc) => (
                    <DropdownMenuItem
                        key={loc}
                        onClick={() => setLocale(loc)}
                        className={locale === loc ? 'bg-accent' : ''}
                    >
                        <LocaleFlag
                            locale={loc}
                            className="mr-2 h-3.5 w-5 shrink-0 rounded-[2px]"
                        />
                        {getLocaleLabel(loc)}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

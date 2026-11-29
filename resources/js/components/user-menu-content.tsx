import { LocaleFlag } from '@/components/locale-flag';
import {
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
} from '@/components/ui/dropdown-menu';
import { UserInfo } from '@/components/user-info';
import { useAuth } from '@/contexts/auth-context';
import { useLocale, useTranslation } from '@/contexts/i18n-context';
import { useMobileNavigation } from '@/hooks/use-mobile-navigation';
import { getLocaleLabel } from '@/lib/locale-labels';
import { type User } from '@/types';
import { BookOpen, LogOut, Settings } from 'lucide-react';
import { Link } from 'react-router-dom';

interface UserMenuContentProps {
    user: User;
    showMobileExtras?: boolean;
    onNavigate?: () => void;
}

export function UserMenuContent({
    user,
    showMobileExtras = false,
    onNavigate,
}: Readonly<UserMenuContentProps>) {
    const cleanup = useMobileNavigation();
    const { logout } = useAuth();
    const { t } = useTranslation();
    const { locale, availableLocales, setLocale } = useLocale();

    const handleLogout = (e: Readonly<React.MouseEvent>) => {
        e.preventDefault();
        cleanup();
        void logout();
    };

    const handleGuideNavigate = () => {
        cleanup();
        onNavigate?.();
    };

    return (
        <>
            <DropdownMenuLabel className="p-0 font-normal">
                <div className="flex items-center gap-2 px-1 py-1.5 text-left text-sm">
                    <UserInfo user={user} showEmail={true} />
                </div>
            </DropdownMenuLabel>
            <DropdownMenuSeparator />
            <DropdownMenuGroup>
                <DropdownMenuItem asChild className="max-md:min-h-11">
                    <Link
                        className="block w-full"
                        to="/settings/profile"
                        onClick={cleanup}
                    >
                        <Settings className="mr-2" />
                        {t('nav.settings')}
                    </Link>
                </DropdownMenuItem>
            </DropdownMenuGroup>
            {showMobileExtras && (
                <>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem asChild className="max-md:min-h-11">
                        <Link
                            className="block w-full"
                            to="/user-guide"
                            onClick={handleGuideNavigate}
                        >
                            <BookOpen className="mr-2" />
                            {t('shell.user_guide')}
                        </Link>
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuLabel className="text-xs font-medium text-muted-foreground">
                        {t('language.switch')}
                    </DropdownMenuLabel>
                    <DropdownMenuRadioGroup
                        value={locale}
                        onValueChange={setLocale}
                    >
                        {availableLocales.map((loc) => (
                            <DropdownMenuRadioItem
                                key={loc}
                                value={loc}
                                className="max-md:min-h-11"
                            >
                                <LocaleFlag locale={loc} />
                                {getLocaleLabel(loc)}
                            </DropdownMenuRadioItem>
                        ))}
                    </DropdownMenuRadioGroup>
                </>
            )}
            <DropdownMenuSeparator />
            <DropdownMenuItem asChild className="max-md:min-h-11">
                <button
                    type="button"
                    className="block w-full text-left"
                    onClick={handleLogout}
                    data-test="logout-button"
                >
                    <LogOut className="mr-2" />
                    {t('nav.logout')}
                </button>
            </DropdownMenuItem>
        </>
    );
}

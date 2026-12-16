import { Button } from '@/components/ui/button';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import { AlertCircle, LoaderCircle } from 'lucide-react';
import { Navigate, useLocation } from 'react-router-dom';

type ProtectedRouteProps = Readonly<{
    children: React.ReactNode;
}>;

/**
 * Shows a full-screen loading spinner while auth state is being determined,
 * then either renders children (if authenticated) or redirects to /login.
 * Transient auth check failures (429/5xx/network) show a retry state instead
 * of clearing the session and redirecting to login.
 */
export default function ProtectedRoute({ children }: ProtectedRouteProps) {
    const { user, isLoading, authError, refreshAuth } = useAuth();
    const { t } = useTranslation();
    const location = useLocation();

    if (isLoading) {
        return (
            <div className="flex h-screen w-full items-center justify-center bg-background">
                <LoaderCircle className="h-8 w-8 animate-spin text-muted-foreground" />
            </div>
        );
    }

    if (!user && authError) {
        return (
            <div className="flex h-screen w-full items-center justify-center bg-background px-4">
                <div className="flex max-w-sm flex-col items-center gap-4 text-center">
                    <AlertCircle
                        className="h-8 w-8 text-warning"
                        aria-hidden="true"
                    />
                    <p className="text-sm text-muted-foreground">
                        {t('auth.session_check_failed')}
                    </p>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => void refreshAuth()}
                        data-test="auth-retry-button"
                    >
                        {t('auth.retry')}
                    </Button>
                </div>
            </div>
        );
    }

    if (!user) {
        // Save the attempted URL so we can redirect back after login
        return <Navigate to="/login" state={{ from: location }} replace />;
    }

    return <>{children}</>;
}

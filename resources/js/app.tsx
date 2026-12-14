import '../css/app.css';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createRoot } from 'react-dom/client';
import { HelmetProvider } from 'react-helmet-async';
import { BrowserRouter } from 'react-router-dom';
import AppRoutes from './app-routes';
import { Toaster } from './components/ui/sonner';
import { AuthProvider } from './contexts/auth-context';
import { AppI18nProvider } from './contexts/i18n-context';
import { PortalAuthProvider } from './contexts/portal-auth-context';
import { initializeTheme } from './hooks/use-appearance';
import { startOfflineReplay } from './lib/offline/bootstrap';
import { installOfflineTestSeam } from './lib/offline/test-seam';
import { getToken, initTokenStorage } from './lib/token-storage';

const queryClient = new QueryClient();

// Initialize light / dark mode on load
initializeTheme();

// Global, bukan di layout: shell modul (stocktake/GR) tidak memasang AppSidebarLayout. No-op di produksi.
installOfflineTestSeam();

// Antrean offline (#1368): hanya bila ada sesi, agar replay tidak mengirim tanpa token.
void initTokenStorage()
    .catch(() => undefined)
    .then(() => {
        if (getToken()) {
            startOfflineReplay();
        }
    });

const rootElement = document.getElementById('app');
if (!rootElement) throw new Error('Failed to find the root element');

const root = createRoot(rootElement);

root.render(
    <HelmetProvider>
        <QueryClientProvider client={queryClient}>
            <BrowserRouter>
                <AuthProvider>
                    <AppI18nProvider>
                        <PortalAuthProvider>
                            <AppRoutes />
                            <Toaster />
                        </PortalAuthProvider>
                    </AppI18nProvider>
                </AuthProvider>
            </BrowserRouter>
        </QueryClientProvider>
    </HelmetProvider>,
);

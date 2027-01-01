import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const SupportTicketsPage = lazy(() => import('@/pages/support-tickets/index'));
const SupportTicketDetailPage = lazy(
    () => import('@/pages/support-tickets/detail'),
);

export const routes: ModuleRouteDefinition[] = [
    { path: '/support-tickets', element: <SupportTicketsPage /> },
    { path: '/support-tickets/:ulid', element: <SupportTicketDetailPage /> },
];

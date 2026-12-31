import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const PersonalDataRequestsPage = lazy(
    () => import('@/pages/personal-data-requests/index'),
);

export const routes: ModuleRouteDefinition[] = [
    { path: '/personal-data-requests', element: <PersonalDataRequestsPage /> },
];

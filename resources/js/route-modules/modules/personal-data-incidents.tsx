import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const PersonalDataIncidentsPage = lazy(
    () => import('@/pages/personal-data-incidents/index'),
);

export const routes: ModuleRouteDefinition[] = [
    {
        path: '/personal-data-incidents',
        element: <PersonalDataIncidentsPage />,
    },
];

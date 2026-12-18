import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const LeasesPage = lazy(() => import('@/pages/leases/index'));

export const routes: ModuleRouteDefinition[] = [
    { path: '/leases', element: <LeasesPage /> },
];

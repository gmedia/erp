import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const PivotAnalyticsPage = lazy(
    () => import('@/pages/reports/pivot-analytics/index'),
);

export const routes: ModuleRouteDefinition[] = [
    { path: '/reports/pivot-analytics', element: <PivotAnalyticsPage /> },
];

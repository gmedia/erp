import { lazy } from 'react';

import type { ModuleRouteDefinition } from '../types';

const DemandForecastReportPage = lazy(
    () => import('@/pages/reports/demand-forecast/index'),
);

export const routes: ModuleRouteDefinition[] = [
    { path: '/reports/demand-forecast', element: <DemandForecastReportPage /> },
];

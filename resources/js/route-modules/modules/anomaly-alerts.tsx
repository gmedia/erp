import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const AnomalyAlertsPage = lazy(() => import('@/pages/anomaly-alerts/index'));

export const routes: ModuleRouteDefinition[] = [
    { path: '/anomaly-alerts', element: <AnomalyAlertsPage /> },
];

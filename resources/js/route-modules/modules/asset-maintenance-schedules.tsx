import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const AssetMaintenanceSchedulesPage = lazy(
    () => import('@/pages/asset-maintenance-schedules/index'),
);

export const routes: ModuleRouteDefinition[] = [
    {
        path: '/asset-maintenance-schedules',
        element: <AssetMaintenanceSchedulesPage />,
    },
];

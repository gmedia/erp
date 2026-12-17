import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const DataMigrationPage = lazy(
    () => import('@/pages/settings/data-migration/index'),
);

export const routes: ModuleRouteDefinition[] = [
    { path: '/settings/data-migration', element: <DataMigrationPage /> },
];

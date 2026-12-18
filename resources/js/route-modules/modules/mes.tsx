import { lazy } from 'react';

import type { ModuleRouteDefinition } from '../types';

const MesPage = lazy(() => import('@/pages/mes/index'));

export const routes: ModuleRouteDefinition[] = [
    { path: '/mes', element: <MesPage /> },
];

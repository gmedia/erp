import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const FiniteCrpPage = lazy(() => import('@/pages/finite-crp/index'));

export const routes: ModuleRouteDefinition[] = [
    { path: '/finite-crp', element: <FiniteCrpPage /> },
];

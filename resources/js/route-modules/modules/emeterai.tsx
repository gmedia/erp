import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const EmeteraiPage = lazy(() => import('@/pages/emeterai/index'));

export const routes: ModuleRouteDefinition[] = [
    { path: '/emeterai', element: <EmeteraiPage /> },
];

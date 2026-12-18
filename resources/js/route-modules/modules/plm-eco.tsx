import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const PlmEcoPage = lazy(() => import('@/pages/plm-eco/index'));

export const routes: ModuleRouteDefinition[] = [
    { path: '/plm-eco', element: <PlmEcoPage /> },
];

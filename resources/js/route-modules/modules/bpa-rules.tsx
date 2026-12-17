import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const BpaRulesPage = lazy(() => import('@/pages/bpa-rules/index'));

export const routes: ModuleRouteDefinition[] = [
    { path: '/bpa-rules', element: <BpaRulesPage /> },
];

import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const ItgcAuditPage = lazy(() => import('@/pages/itgc-audit/index'));

export const routes: ModuleRouteDefinition[] = [
    { path: '/itgc-audit', element: <ItgcAuditPage /> },
];

import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const SnapBiPage = lazy(() => import('@/pages/snap-bi/index'));

export const routes: ModuleRouteDefinition[] = [
    { path: '/snap-bi', element: <SnapBiPage /> },
];

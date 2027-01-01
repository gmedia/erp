import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const IntercompanyAutoDocsPage = lazy(
    () => import('@/pages/intercompany-auto-docs/index'),
);

export const routes: ModuleRouteDefinition[] = [
    { path: '/intercompany-auto-docs', element: <IntercompanyAutoDocsPage /> },
];

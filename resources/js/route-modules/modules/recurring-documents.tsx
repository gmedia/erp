import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const RecurringDocumentsPage = lazy(
    () => import('@/pages/recurring-documents/index'),
);

export const routes: ModuleRouteDefinition[] = [
    { path: '/recurring-documents', element: <RecurringDocumentsPage /> },
];

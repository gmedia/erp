import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const AccountingBooksPage = lazy(
    () => import('@/pages/accounting-books/index'),
);

export const routes: ModuleRouteDefinition[] = [
    { path: '/accounting-books', element: <AccountingBooksPage /> },
];

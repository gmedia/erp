import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const CustomerDownPaymentsPage = lazy(
    () => import('@/pages/customer-down-payments'),
);

export const routes: ModuleRouteDefinition[] = [
    { path: '/customer-down-payments', element: <CustomerDownPaymentsPage /> },
];

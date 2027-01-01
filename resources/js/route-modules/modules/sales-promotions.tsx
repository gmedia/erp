import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const SalesPromotionsPage = lazy(
    () => import('@/pages/sales-promotions/index'),
);
const SalesPromotionDetailPage = lazy(
    () => import('@/pages/sales-promotions/show'),
);

export const routes: ModuleRouteDefinition[] = [
    { path: '/sales-promotions', element: <SalesPromotionsPage /> },
    { path: '/sales-promotions/:ulid', element: <SalesPromotionDetailPage /> },
];

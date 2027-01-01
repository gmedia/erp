import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const PurchaseRfqsPage = lazy(() => import('@/pages/purchase-rfqs/index'));
const PurchaseRfqDetailPage = lazy(() => import('@/pages/purchase-rfqs/show'));

export const routes: ModuleRouteDefinition[] = [
    { path: '/purchase-rfqs', element: <PurchaseRfqsPage /> },
    { path: '/purchase-rfqs/:ulid', element: <PurchaseRfqDetailPage /> },
];

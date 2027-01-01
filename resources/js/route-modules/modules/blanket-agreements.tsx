import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const BlanketAgreementsPage = lazy(
    () => import('@/pages/blanket-agreements/index'),
);
const BlanketAgreementDetailPage = lazy(
    () => import('@/pages/blanket-agreements/show'),
);

export const routes: ModuleRouteDefinition[] = [
    { path: '/blanket-agreements', element: <BlanketAgreementsPage /> },
    {
        path: '/blanket-agreements/:ulid',
        element: <BlanketAgreementDetailPage />,
    },
];

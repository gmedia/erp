import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const KontrabonPage = lazy(() => import('@/pages/finance/kontrabon'));
const PostDatedChecksPage = lazy(
    () => import('@/pages/finance/post-dated-checks'),
);

export const routes: ModuleRouteDefinition[] = [
    { path: '/finance/kontrabon', element: <KontrabonPage /> },
    { path: '/finance/post-dated-checks', element: <PostDatedChecksPage /> },
];

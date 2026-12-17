import { lazy } from 'react';

import type { ModuleRouteDefinition } from '../types';

const WmsRfScanner = lazy(() => import('@/pages/wms/rf-scanner/index'));

export const routes: ModuleRouteDefinition[] = [
    { path: '/wms/rf-scanner', element: <WmsRfScanner /> },
];

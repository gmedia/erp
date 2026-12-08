import type { ReactNode } from 'react';

/**
 * One route contributed by a domain file in
 * `resources/js/route-modules/modules/`.
 * Each module file exports `routes: ModuleRouteDefinition[]`.
 */
export interface ModuleRouteDefinition {
    /** React Router path, e.g. `/vehicle-loans`. */
    path: string;
    /** Page element; use `lazy()` components like `app-routes.tsx` does. */
    element: ReactNode;
    /** Wrap in `ProtectedRoute` (default `true`). Set `false` for public pages. */
    protected?: boolean;
}

export interface RouteModule {
    routes?: ModuleRouteDefinition[];
}

import ProtectedRoute from '@/components/protected-route';
import { Route } from 'react-router-dom';
import type { ModuleRouteDefinition, RouteModule } from './types';

const routeModules = import.meta.glob<RouteModule>('./modules/*.tsx', {
    eager: true,
});

/**
 * Routes contributed by `./modules/*.tsx`, ordered by file path so the result
 * is deterministic. Empty while no module file exists.
 */
export const moduleRoutes: ModuleRouteDefinition[] = Object.keys(routeModules)
    .sort()
    .flatMap((file) => routeModules[file]?.routes ?? []);

/** Route elements to render inside `<Routes>`, next to the static routes. */
export function renderModuleRoutes() {
    return moduleRoutes.map(({ path, element, protected: guarded = true }) => (
        <Route
            key={path}
            path={path}
            element={
                guarded ? (
                    <ProtectedRoute>{element}</ProtectedRoute>
                ) : (
                    element
                )
            }
        />
    ));
}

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
const RESERVED_PATHS = new Set(['/', '*']);

export function collectModuleRoutes(
    modules: Record<string, RouteModule>,
): ModuleRouteDefinition[] {
    const seen = new Map<string, string>();

    return Object.keys(modules)
        .sort((a, b) => a.localeCompare(b))
        .flatMap((file) => {
            const routes = modules[file]?.routes;

            if (!Array.isArray(routes)) {
                throw new TypeError(
                    `Route module "${file}" must export a "routes" array.`,
                );
            }

            for (const { path } of routes) {
                if (RESERVED_PATHS.has(path)) {
                    throw new Error(
                        `Route module "${file}" uses reserved path "${path}".`,
                    );
                }

                const owner = seen.get(path);
                if (owner !== undefined) {
                    throw new Error(
                        `Route path "${path}" is declared by both "${owner}" and "${file}".`,
                    );
                }
                seen.set(path, file);
            }

            return routes;
        });
}

export const moduleRoutes: ModuleRouteDefinition[] =
    collectModuleRoutes(routeModules);

/** Route elements to render inside `<Routes>`, next to the static routes. */
export function renderModuleRoutes() {
    return moduleRoutes.map(({ path, element, protected: guarded = true }) => (
        <Route
            key={path}
            path={path}
            element={
                guarded ? <ProtectedRoute>{element}</ProtectedRoute> : element
            }
        />
    ));
}

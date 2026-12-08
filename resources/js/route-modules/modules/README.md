# Route modules (drop-in, one file per domain)

Put a `*.tsx` file here to add routes without editing the large
`resources/js/app-routes.tsx`. Files are discovered automatically
(`import.meta.glob`) and merged in path order next to the existing routes.

```tsx
import { lazy } from 'react';
import type { ModuleRouteDefinition } from '../types';

const Example = lazy(() => import('@/pages/example/index'));

export const routes: ModuleRouteDefinition[] = [
    { path: '/example', element: <Example /> },
];
```

- Routes are wrapped in `ProtectedRoute` unless `protected: false`.
- Use `lazy()` for pages. Existing routes in `app-routes.tsx` stay where they are.
- Do not repeat a path that `app-routes.tsx` already declares.

import { useEffect } from 'react';
import { useLocation, useNavigate } from 'react-router-dom';

const NUMERIC_PARAM = /^\d+$/;
const ULID_PATTERN = /^[0-9A-HJKMNP-TV-Z]{26}$/i;

/**
 * Path kanonis (ULID) bila `routeParam` masih id numerik lama dan ULID hasil
 * resolusi API valid serta berbeda; selain itu `null` (tidak perlu redirect).
 */
export function resolveCanonicalUlidPath(
    routeParam: string | undefined,
    resolvedUlid: string | undefined,
    buildCanonicalPath: (ulid: string) => string,
): string | null {
    if (!routeParam || !resolvedUlid) {
        return null;
    }

    if (!NUMERIC_PARAM.test(routeParam) || !ULID_PATTERN.test(resolvedUlid)) {
        return null;
    }

    if (routeParam === resolvedUlid) {
        return null;
    }

    return buildCanonicalPath(resolvedUlid);
}

/**
 * Ganti bookmark numerik lama (`/assets/12`) dengan URL ULID kanonis
 * (`/assets/01H...`) tanpa menambah riwayat browser (#817, T5A-PR1).
 * Query string dan hash dipertahankan.
 */
export function useCanonicalUlidRedirect(
    routeParam: string | undefined,
    resolvedUlid: string | undefined,
    buildCanonicalPath: (ulid: string) => string,
): void {
    const navigate = useNavigate();
    const { search, hash } = useLocation();

    useEffect(() => {
        const target = resolveCanonicalUlidPath(
            routeParam,
            resolvedUlid,
            buildCanonicalPath,
        );

        if (target !== null) {
            void navigate(`${target}${search}${hash}`, { replace: true });
        }
        // buildCanonicalPath sengaja tidak jadi dependensi: biasanya closure inline yang berubah tiap render.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [routeParam, resolvedUlid, search, hash, navigate]);
}

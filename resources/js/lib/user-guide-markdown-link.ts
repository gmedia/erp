export interface ResolvedUserGuideMarkdownHref {
    to: string;
    isSpaLink: boolean;
    external: boolean;
}

const RELATIVE_GUIDE_MD_PATTERN =
    /^(?:\.\/)?user-guide-([a-z0-9-]+)\.md(?:#([a-z0-9-]+))?$/;

export function resolveUserGuideMarkdownHref(
    href?: string,
): ResolvedUserGuideMarkdownHref {
    const value = (href ?? '').trim();

    if (value === '') {
        return { to: value, isSpaLink: false, external: false };
    }

    const guideMatch = RELATIVE_GUIDE_MD_PATTERN.exec(value);
    if (guideMatch) {
        const [, slug, anchor] = guideMatch;
        const hash = anchor ? `#${encodeURIComponent(anchor)}` : '';

        return {
            to: `/user-guide?slug=${slug}${hash}`,
            isSpaLink: true,
            external: false,
        };
    }

    if (value.startsWith('#')) {
        return { to: value, isSpaLink: false, external: false };
    }

    if (value.startsWith('//')) {
        return { to: value, isSpaLink: false, external: true };
    }

    if (value.startsWith('/')) {
        return { to: value, isSpaLink: true, external: false };
    }

    if (/^https?:\/\//i.test(value)) {
        return { to: value, isSpaLink: false, external: true };
    }

    return { to: value, isSpaLink: false, external: false };
}

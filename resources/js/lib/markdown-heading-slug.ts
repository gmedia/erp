export function markdownHeadingSlug(text: string): string {
    const withoutPrefix = text.trim().replace(/^\d+[.)]\s*/, '');
    const hyphenated = withoutPrefix.replace(/[^A-Za-z0-9]+/g, '-');

    return hyphenated.replace(/^-+|-+$/g, '').toLowerCase();
}

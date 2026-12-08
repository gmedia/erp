import { Badge } from '@/components/ui/badge';

/** Daftar badge ringkas: maksimal `limit` badge lalu "+N". */
export function BadgeList({
    items,
    limit = 1,
}: Readonly<{ items: string[]; limit?: number }>) {
    if (items.length === 0) {
        return <span>-</span>;
    }

    const visible = items.slice(0, limit);
    const rest = items.length - visible.length;

    return (
        <div className="flex min-w-0 flex-wrap items-center justify-end gap-1 md:justify-start">
            {visible.map((item) => (
                <Badge key={item} variant="outline" className="font-mono">
                    {item}
                </Badge>
            ))}
            {rest > 0 ? <Badge variant="neutral">+{rest}</Badge> : null}
        </div>
    );
}

import axios from '@/lib/axios';
import { useEffect, useState } from 'react';

interface ViewModalDetailItem {
    id?: number | string | null;
    ulid?: string | null;
    items?: unknown[] | null;
}

interface UseViewModalDetailOptions<TItem extends ViewModalDetailItem> {
    readonly endpoint: string;
    readonly open: boolean;
    readonly item: TItem | null;
}

export function useViewModalDetail<TItem extends ViewModalDetailItem>({
    endpoint,
    open,
    item,
}: Readonly<UseViewModalDetailOptions<TItem>>) {
    const [detail, setDetail] = useState<TItem | null>(null);

    useEffect(() => {
        if (!open || !item?.id) {
            setDetail(null);
            return;
        }

        if (item.items && item.items.length > 0) {
            setDetail(item);
            return;
        }

        let cancelled = false;
        setDetail(item);

        const load = async () => {
            try {
                const response = await axios.get(
                    `${endpoint}/${item.ulid ?? item.id}`,
                );
                const data = response.data?.data ?? response.data;
                if (!cancelled) {
                    setDetail(data as TItem);
                }
            } catch {
                if (!cancelled) {
                    setDetail(item);
                }
            }
        };

        void load();

        return () => {
            cancelled = true;
        };
    }, [endpoint, open, item]);

    if (!open || !item) {
        return null;
    }

    if (detail && (detail.ulid ?? detail.id) === (item.ulid ?? item.id)) {
        return detail;
    }

    return item;
}

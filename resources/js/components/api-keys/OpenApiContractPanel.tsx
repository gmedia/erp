'use client';

import { OpenApiEndpointItem } from '@/components/api-keys/OpenApiEndpointItem';
import {
    useDownloadIntegratorPack,
    type IntegratorPackFormat,
} from '@/components/api-keys/useDownloadIntegratorPack';
import { useOpenApiContract } from '@/components/api-keys/useOpenApiContract';
import { PageBanner } from '@/components/common/PageBanner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import { useClipboard } from '@/hooks/use-clipboard';
import { downloadBlob } from '@/utils/downloadBlob';
import { parseApiError } from '@/utils/errorHandling';
import {
    buildCurlAuthExample,
    filterOpenApiEndpoints,
    resolveAbsoluteUrl,
} from '@/utils/openapi-contract';
import { isAxiosError } from 'axios';
import {
    Copy,
    Download,
    FileCode2,
    FileJson,
    Search,
    Terminal,
} from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { toast } from 'sonner';

const FALLBACK_SERVER_PATH = '/api/external/v1';
const FALLBACK_EXAMPLE_PATH = '/products';
const DOWNLOAD_FILENAME = 'openapi.json';

interface ContractHeaderProps {
    title: string;
    version: string;
    countLabel: string;
    baseUrl: string;
    downloadingFormat: IntegratorPackFormat | null;
    onDownload: () => void;
    onDownloadPostman: () => void;
    onDownloadTypescript: () => void;
    onCopySpec: () => void;
    onCopyCurl: () => void;
}

function ContractHeader({
    title,
    version,
    countLabel,
    baseUrl,
    downloadingFormat,
    onDownload,
    onDownloadPostman,
    onDownloadTypescript,
    onCopySpec,
    onCopyCurl,
}: Readonly<ContractHeaderProps>) {
    const { t } = useTranslation();

    return (
        <div
            className="flex flex-col gap-4 rounded-xl bg-card p-4 xl:flex-row xl:items-start xl:justify-between"
            data-testid="openapi-header"
        >
            <div className="min-w-0 space-y-2 xl:flex-1">
                <div className="flex flex-wrap items-center gap-2">
                    <h2
                        className="text-base font-semibold break-words"
                        data-testid="openapi-title"
                    >
                        {title}
                    </h2>
                    <Badge
                        variant="secondary"
                        className="font-mono"
                        data-testid="openapi-version"
                    >
                        {t('page.api_keys.openapi_version', { version })}
                    </Badge>
                </div>
                <p className="text-sm text-muted-foreground">
                    {t('page.api_keys.openapi_description')}
                </p>
                <dl className="flex flex-wrap items-center gap-x-6 gap-y-1 text-sm">
                    <div className="flex items-center gap-1.5">
                        <dt className="text-muted-foreground">
                            {t('page.api_keys.openapi_endpoints')}
                        </dt>
                        <dd
                            className="font-semibold tabular-nums"
                            data-testid="openapi-endpoint-count"
                        >
                            {countLabel}
                        </dd>
                    </div>
                    <div className="flex min-w-0 items-center gap-1.5">
                        <dt className="text-muted-foreground">
                            {t('page.api_keys.openapi_base_url')}
                        </dt>
                        <dd
                            className="min-w-0 font-mono text-xs break-all"
                            data-testid="openapi-base-url"
                        >
                            {baseUrl}
                        </dd>
                    </div>
                </dl>
                <p className="text-xs text-muted-foreground">
                    {t('page.api_keys.openapi_auth_hint')}
                </p>
            </div>
            <div className="flex flex-wrap items-center gap-2 xl:justify-end">
                <Button
                    type="button"
                    className="max-md:h-11"
                    onClick={onDownload}
                    data-testid="openapi-download"
                >
                    <Download aria-hidden="true" />
                    {t('page.api_keys.openapi_download')}
                </Button>
                <Button
                    type="button"
                    variant="secondary"
                    className="max-md:h-11"
                    disabled={downloadingFormat === 'postman'}
                    aria-busy={downloadingFormat === 'postman'}
                    onClick={onDownloadPostman}
                    data-testid="integrator-pack-postman"
                >
                    <FileJson aria-hidden="true" />
                    {t('webhooks_api.integrator_pack_postman')}
                </Button>
                <Button
                    type="button"
                    variant="secondary"
                    className="max-md:h-11"
                    disabled={downloadingFormat === 'typescript'}
                    aria-busy={downloadingFormat === 'typescript'}
                    onClick={onDownloadTypescript}
                    data-testid="integrator-pack-typescript"
                >
                    <FileCode2 aria-hidden="true" />
                    {t('webhooks_api.integrator_pack_typescript')}
                </Button>
                <Button
                    type="button"
                    variant="secondary"
                    className="max-md:h-11"
                    onClick={onCopySpec}
                    data-testid="openapi-copy-spec"
                >
                    <Copy aria-hidden="true" />
                    {t('page.api_keys.openapi_copy_spec')}
                </Button>
                <Button
                    type="button"
                    variant="secondary"
                    className="max-md:h-11"
                    onClick={onCopyCurl}
                    data-testid="openapi-copy-curl"
                >
                    <Terminal aria-hidden="true" />
                    {t('page.api_keys.openapi_copy_curl')}
                </Button>
            </div>
        </div>
    );
}

function OpenApiContractSkeleton() {
    const { t } = useTranslation();

    return (
        <div
            className="flex flex-col gap-3"
            role="status"
            aria-busy="true"
            aria-label={t('common.loading')}
            data-testid="openapi-loading"
        >
            <Skeleton className="h-36 w-full rounded-xl md:h-32" />
            <Skeleton className="h-8 w-full max-w-md" />
            <div className="flex flex-col gap-2">
                {[0, 1, 2, 3, 4].map((index) => (
                    <Skeleton key={index} className="h-14 w-full rounded-xl" />
                ))}
            </div>
        </div>
    );
}

/**
 * Penjelajah kontrak OpenAPI 3.1 API eksternal v1 (T7B1-PR2, #1601). Panel ini baru
 * ter-mount saat tab dibuka, sehingga spesifikasi hanya diambil bila diperlukan.
 */
export function OpenApiContractPanel() {
    const { t } = useTranslation();
    const query = useOpenApiContract();
    const { download: downloadIntegratorPack, downloadingFormat } =
        useDownloadIntegratorPack();
    const [, copy] = useClipboard();
    const [search, setSearch] = useState('');
    // null = belum ada interaksi: endpoint pertama terbuka sebagai contoh.
    const [openKeys, setOpenKeys] = useState<string[] | null>(null);

    const contract = query.data;
    const endpoints = contract?.endpoints;

    const specJson = useMemo(
        () => (contract ? `${JSON.stringify(contract.raw, null, 2)}\n` : ''),
        [contract],
    );
    const visible = useMemo(
        () => filterOpenApiEndpoints(endpoints ?? [], search),
        [endpoints, search],
    );
    const baseUrl = useMemo(
        () =>
            resolveAbsoluteUrl(
                contract?.serverUrl || FALLBACK_SERVER_PATH,
                globalThis.location.origin,
            ),
        [contract?.serverUrl],
    );

    const copyText = useCallback(
        async (text: string) => {
            if (await copy(text)) {
                toast.success(t('page.webhooks_api.copied'));
            } else {
                toast.error(t('page.webhooks_api.copy_failed'));
            }
        },
        [copy, t],
    );

    const handleDownload = useCallback(() => {
        downloadBlob(
            new Blob([specJson], { type: 'application/json' }),
            DOWNLOAD_FILENAME,
        );
        toast.success(t('page.api_keys.openapi_downloaded'));
    }, [specJson, t]);

    if (query.isLoading) {
        return <OpenApiContractSkeleton />;
    }

    if (query.isError || !contract) {
        return (
            <div data-testid="openapi-error">
                <PageBanner
                    tone="destructive"
                    title={t('page.api_keys.openapi_load_failed')}
                    action={
                        <Button
                            type="button"
                            variant="link"
                            size="sm"
                            className="h-auto p-0 text-current"
                            disabled={query.isFetching}
                            onClick={() => void query.refetch()}
                            data-testid="openapi-retry"
                        >
                            {t('common.retry')}
                        </Button>
                    }
                >
                    {isAxiosError(query.error)
                        ? parseApiError(query.error).message
                        : null}
                </PageBanner>
            </div>
        );
    }

    const total = contract.endpoints.length;
    const filtering = search.trim() !== '';
    const defaultOpen = contract.endpoints[0]
        ? [contract.endpoints[0].key]
        : [];
    const expanded = openKeys ?? defaultOpen;

    const setEndpointOpen = (key: string, open: boolean) => {
        const others = expanded.filter((item) => item !== key);
        setOpenKeys(open ? [...others, key] : others);
    };

    const renderList = () => {
        if (total === 0) {
            return (
                <p
                    className="rounded-xl bg-card p-6 text-center text-sm text-muted-foreground"
                    data-testid="openapi-no-endpoints"
                >
                    {t('page.api_keys.openapi_empty')}
                </p>
            );
        }

        if (visible.length === 0) {
            return (
                <div
                    className="space-y-3 rounded-xl bg-card p-6 text-center text-sm text-muted-foreground"
                    data-testid="openapi-empty"
                >
                    <p>{t('page.api_keys.openapi_empty_search')}</p>
                    <Button
                        type="button"
                        variant="secondary"
                        size="sm"
                        className="max-md:h-11"
                        onClick={() => setSearch('')}
                    >
                        {t('shell.clear_search')}
                    </Button>
                </div>
            );
        }

        return (
            <div
                className="flex flex-col gap-2"
                data-testid="openapi-endpoint-list"
            >
                {visible.map((endpoint) => (
                    <OpenApiEndpointItem
                        key={endpoint.key}
                        endpoint={endpoint}
                        baseUrl={baseUrl}
                        open={expanded.includes(endpoint.key)}
                        onOpenChange={(open) =>
                            setEndpointOpen(endpoint.key, open)
                        }
                        onCopy={(text) => void copyText(text)}
                    />
                ))}
            </div>
        );
    };

    return (
        <div
            className="flex flex-col gap-3"
            data-testid="openapi-contract-panel"
        >
            <ContractHeader
                title={
                    contract.title || t('page.api_keys.openapi_fallback_title')
                }
                version={contract.version}
                countLabel={
                    filtering ? `${visible.length} / ${total}` : String(total)
                }
                baseUrl={baseUrl}
                downloadingFormat={downloadingFormat}
                onDownload={handleDownload}
                onDownloadPostman={() => downloadIntegratorPack('postman')}
                onDownloadTypescript={() =>
                    downloadIntegratorPack('typescript')
                }
                onCopySpec={() => void copyText(specJson)}
                onCopyCurl={() =>
                    void copyText(
                        buildCurlAuthExample(
                            baseUrl,
                            contract.endpoints[0]?.path ??
                                FALLBACK_EXAMPLE_PATH,
                        ),
                    )
                }
            />

            <div className="relative w-full max-w-md">
                <Search
                    aria-hidden="true"
                    className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    value={search}
                    onChange={(event) => setSearch(event.target.value)}
                    placeholder={t('page.api_keys.openapi_search_placeholder')}
                    aria-label={t('page.api_keys.openapi_search_placeholder')}
                    className="rounded-[8px] pl-8 text-ellipsis max-md:h-11"
                    data-testid="openapi-search"
                />
            </div>

            {renderList()}
        </div>
    );
}

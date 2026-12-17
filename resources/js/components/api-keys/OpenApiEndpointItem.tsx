'use client';

import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { cn } from '@/lib/utils';
import {
    buildCurlAuthExample,
    type OpenApiContractEndpoint,
    type OpenApiContractField,
    type OpenApiContractParameter,
} from '@/utils/openapi-contract';
import { ChevronDown, Copy } from 'lucide-react';
import { Fragment, type ReactNode } from 'react';

const METHOD_VARIANT: Record<string, BadgeVariant> = {
    get: 'info',
    post: 'success',
    put: 'warning',
    patch: 'warning',
    delete: 'destructive-soft',
};

const HEAD_CLASS = 'h-8 text-xs font-medium text-muted-foreground';
const MONO_CELL_CLASS = 'py-2.5 font-mono text-xs';

interface OpenApiEndpointItemProps {
    endpoint: OpenApiContractEndpoint;
    /** URL dasar absolut API (tanpa slash akhir) untuk contoh curl. */
    baseUrl: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onCopy: (text: string) => void;
}

function BreakablePath({ path }: Readonly<{ path: string }>) {
    return (
        <>
            {path.split('/').map((segment, index) => (
                <Fragment key={index}>
                    {index > 0 ? (
                        <>
                            /<wbr />
                        </>
                    ) : null}
                    {segment}
                </Fragment>
            ))}
        </>
    );
}

function InlineCode({ text }: Readonly<{ text: string }>) {
    const parts = text.split('`');

    if (parts.length % 2 === 0) return <>{text}</>;

    return (
        <>
            {parts.map((part, index) =>
                index % 2 === 1 ? (
                    <code key={index} className="font-mono">
                        {part}
                    </code>
                ) : (
                    part
                ),
            )}
        </>
    );
}

function SectionTitle({
    children,
    trailing,
}: Readonly<{ children: string; trailing?: ReactNode }>) {
    return (
        <div className="flex items-center gap-2">
            <h3 className="text-sm font-semibold">{children}</h3>
            {trailing}
        </div>
    );
}

function ParameterTable({
    parameters,
}: Readonly<{ parameters: OpenApiContractParameter[] }>) {
    const { t } = useTranslation();

    if (parameters.length === 0) {
        return (
            <p
                className="text-sm text-muted-foreground"
                data-testid="openapi-no-parameters"
            >
                {t('page.api_keys.openapi_no_parameters')}
            </p>
        );
    }

    return (
        <Table edgeFade={false} data-testid="openapi-params-table">
            <TableHeader>
                <TableRow className="hover:bg-transparent">
                    <TableHead className={HEAD_CLASS}>
                        {t('page.api_keys.openapi_param_name')}
                    </TableHead>
                    <TableHead className={HEAD_CLASS}>
                        {t('page.api_keys.openapi_param_in')}
                    </TableHead>
                    <TableHead className={HEAD_CLASS}>
                        {t('page.api_keys.openapi_param_type')}
                    </TableHead>
                    <TableHead className={HEAD_CLASS}>
                        {t('page.api_keys.openapi_param_description')}
                    </TableHead>
                </TableRow>
            </TableHeader>
            <TableBody>
                {parameters.map((parameter) => (
                    <TableRow key={`${parameter.in}:${parameter.name}`}>
                        <TableCell className={MONO_CELL_CLASS}>
                            {parameter.name}
                            {parameter.required ? (
                                <Badge
                                    variant="outline"
                                    className="ml-2 font-sans"
                                >
                                    {t('page.api_keys.openapi_required')}
                                </Badge>
                            ) : null}
                        </TableCell>
                        <TableCell
                            className={cn(
                                MONO_CELL_CLASS,
                                'text-muted-foreground',
                            )}
                        >
                            {parameter.in}
                        </TableCell>
                        <TableCell className={MONO_CELL_CLASS}>
                            {parameter.type}
                        </TableCell>
                        <TableCell className="py-2.5 text-xs whitespace-normal text-muted-foreground">
                            {parameter.description || '-'}
                        </TableCell>
                    </TableRow>
                ))}
            </TableBody>
        </Table>
    );
}

function FieldTable({ fields }: Readonly<{ fields: OpenApiContractField[] }>) {
    const { t } = useTranslation();

    if (fields.length === 0) {
        return (
            <p
                className="text-sm text-muted-foreground"
                data-testid="openapi-no-fields"
            >
                {t('page.api_keys.openapi_no_fields')}
            </p>
        );
    }

    return (
        <Table edgeFade={false} data-testid="openapi-fields-table">
            <TableHeader>
                <TableRow className="hover:bg-transparent">
                    <TableHead className={HEAD_CLASS}>
                        {t('page.api_keys.openapi_field_name')}
                    </TableHead>
                    <TableHead className={HEAD_CLASS}>
                        {t('page.api_keys.openapi_field_type')}
                    </TableHead>
                    <TableHead className={HEAD_CLASS}>
                        {t('page.api_keys.openapi_field_nullable')}
                    </TableHead>
                </TableRow>
            </TableHeader>
            <TableBody>
                {fields.map((field) => (
                    <TableRow key={field.name}>
                        <TableCell className={MONO_CELL_CLASS}>
                            {field.name}
                        </TableCell>
                        <TableCell className={MONO_CELL_CLASS}>
                            {field.type}
                        </TableCell>
                        <TableCell
                            className={cn(
                                'py-2.5 text-xs',
                                !field.nullable && 'text-muted-foreground',
                            )}
                        >
                            {field.nullable
                                ? t('page.api_keys.openapi_yes')
                                : t('page.api_keys.openapi_no')}
                        </TableCell>
                    </TableRow>
                ))}
            </TableBody>
        </Table>
    );
}

/** Satu endpoint kontrak: baris ringkas yang dapat dibuka menjadi parameter, field respons, dan contoh curl. */
export function OpenApiEndpointItem({
    endpoint,
    baseUrl,
    open,
    onOpenChange,
    onCopy,
}: Readonly<OpenApiEndpointItemProps>) {
    const { t } = useTranslation();
    const curl = buildCurlAuthExample(baseUrl, endpoint.path);

    return (
        <Collapsible
            open={open}
            onOpenChange={onOpenChange}
            className="rounded-xl bg-card"
            data-testid="openapi-endpoint"
            data-endpoint={endpoint.key}
        >
            <CollapsibleTrigger asChild>
                <Button
                    type="button"
                    variant="ghost"
                    className="h-auto w-full justify-start gap-3 rounded-xl px-4 py-3 text-left whitespace-normal has-[>svg]:px-4"
                    data-testid="openapi-endpoint-trigger"
                >
                    <Badge
                        variant={METHOD_VARIANT[endpoint.method] ?? 'neutral'}
                        className="min-w-14 font-mono"
                        data-testid="openapi-endpoint-method"
                    >
                        {endpoint.method.toUpperCase()}
                    </Badge>
                    <span className="min-w-0 flex-1 space-y-0.5">
                        <span
                            className="block font-mono text-sm font-medium break-words"
                            data-testid="openapi-endpoint-path"
                        >
                            <BreakablePath path={endpoint.fullPath} />
                        </span>
                        {endpoint.description ? (
                            <span className="block text-xs font-normal text-muted-foreground">
                                <InlineCode text={endpoint.description} />
                            </span>
                        ) : null}
                    </span>
                    <ChevronDown
                        aria-hidden="true"
                        className={cn(
                            'size-4 shrink-0 text-muted-foreground transition-transform',
                            open && 'rotate-180',
                        )}
                    />
                </Button>
            </CollapsibleTrigger>
            <CollapsibleContent className="space-y-5 px-4 pt-1 pb-4">
                <section className="space-y-2">
                    <SectionTitle>
                        {t('page.api_keys.openapi_parameters')}
                    </SectionTitle>
                    <ParameterTable parameters={endpoint.parameters} />
                </section>

                <section className="space-y-2">
                    <SectionTitle
                        trailing={
                            <Badge variant="success" className="tabular-nums">
                                200
                            </Badge>
                        }
                    >
                        {t('page.api_keys.openapi_response_fields')}
                    </SectionTitle>
                    {endpoint.isList && endpoint.metaFields.length > 0 ? (
                        <p className="text-xs text-muted-foreground">
                            {t('page.api_keys.openapi_list_envelope', {
                                fields: endpoint.metaFields.join(', '),
                            })}
                        </p>
                    ) : null}
                    <FieldTable fields={endpoint.fields} />
                </section>

                <section className="space-y-2">
                    <div className="flex items-center justify-between gap-2">
                        <h3 className="text-sm font-semibold">
                            {t('page.api_keys.openapi_request_example')}
                        </h3>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            aria-label={t(
                                'page.api_keys.openapi_copy_endpoint_curl',
                                { path: endpoint.fullPath },
                            )}
                            onClick={() => onCopy(curl)}
                            data-testid="openapi-endpoint-copy-curl"
                        >
                            <Copy aria-hidden="true" />
                        </Button>
                    </div>
                    <pre
                        className="overflow-x-auto rounded-md bg-secondary p-3 font-mono text-xs leading-relaxed"
                        data-testid="openapi-endpoint-curl"
                    >
                        <code>{curl}</code>
                    </pre>
                </section>
            </CollapsibleContent>
        </Collapsible>
    );
}

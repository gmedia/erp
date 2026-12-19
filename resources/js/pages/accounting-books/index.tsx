'use client';

import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { useIsMobile } from '@/hooks/use-mobile';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { formatCurrency, formatNumber } from '@/utils/formatters';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Loader2, MoreHorizontal, Plus } from 'lucide-react';
import {
    useEffect,
    useMemo,
    useState,
    type FormEvent,
    type ReactElement,
} from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

const API = '/api/accounting-books';
const STANDARDS = ['PSAK', 'IFRS', 'TAX', 'US_GAAP', 'MANAGEMENT'] as const;
const LEDGER_MODES = ['leading', 'extension', 'standalone'] as const;
const FALLBACK_BOOK_CODES = ['STATUTORY', 'IFRS', 'TAX'];

type LedgerMode = (typeof LEDGER_MODES)[number];

interface AccountingBook {
    id: number;
    ulid: string;
    code: string;
    name: string;
    standard: string;
    ledger_mode: LedgerMode;
    base_book_code: string | null;
    is_active: boolean;
    description: string | null;
}

interface AccountingBookFormValues {
    code: string;
    name: string;
    standard: string;
    ledger_mode: LedgerMode;
    base_book_code: string;
    is_active: boolean;
    description: string;
}

interface FiscalYearOption {
    id: number;
    name: string;
}

interface BridgeRow {
    account_id: number;
    code: string;
    name: string;
    type: string;
    normal_balance: string;
    base_balance: string;
    target_balance: string;
    delta: string;
}

interface BridgeSummary {
    total_base_debit: string;
    total_target_debit: string;
    total_abs_delta: string;
    differing_accounts_count: number;
}

interface BridgeReportResponse {
    data: BridgeRow[];
    summary: BridgeSummary;
}

const EMPTY_FORM: AccountingBookFormValues = {
    code: '',
    name: '',
    standard: 'PSAK',
    ledger_mode: 'extension',
    base_book_code: 'STATUTORY',
    is_active: true,
    description: '',
};

function formFromBook(book: AccountingBook): AccountingBookFormValues {
    return {
        code: book.code,
        name: book.name,
        standard: book.standard,
        ledger_mode: book.ledger_mode,
        base_book_code: book.base_book_code ?? 'STATUTORY',
        is_active: book.is_active,
        description: book.description ?? '',
    };
}

type Translate = (key: string, params?: Record<string, string>) => string;

function ledgerModeLabel(t: Translate, mode: string): string {
    const key = `accounting_books.ui.ledger_mode.${mode}`;
    const translated = t(key);

    return translated === key ? mode : translated;
}

function standardLabel(t: Translate, standard: string): string {
    const key = `accounting_books.ui.standard.${standard.toLowerCase()}`;
    const translated = t(key);

    return translated === key ? standard : translated;
}

function accountTypeLabel(t: Translate, type: string): string {
    const key = `accounting_books.ui.account_type.${type.toLowerCase()}`;
    const translated = t(key);

    return translated === key ? type : translated;
}

function summaryCard(
    label: string,
    value: string,
    testId: string,
): ReactElement {
    return (
        <Card className="min-w-0 py-4" key={testId}>
            <CardContent className="px-4">
                <p className="text-xs text-muted-foreground">{label}</p>
                <p
                    className="mt-1 truncate text-right text-sm font-semibold tabular-nums sm:text-lg"
                    data-testid={testId}
                    title={value}
                >
                    {value}
                </p>
            </CardContent>
        </Card>
    );
}

export default function AccountingBooksPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const isMobile = useIsMobile();
    const canView = can('accounting_book');
    const canCreate = can('accounting_book.create');
    const canEdit = can('accounting_book.edit');
    const canDelete = can('accounting_book.delete');

    const [activeTab, setActiveTab] = useState<'books' | 'bridge'>('books');
    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<AccountingBook | null>(null);
    const [form, setForm] = useState<AccountingBookFormValues>(EMPTY_FORM);
    const [deleting, setDeleting] = useState<AccountingBook | null>(null);
    const [fiscalYearId, setFiscalYearId] = useState('');
    const [baseBookCode, setBaseBookCode] = useState('STATUTORY');
    const [targetBookCode, setTargetBookCode] = useState('IFRS');

    const booksQuery = useQuery<AccountingBook[]>({
        queryKey: ['accounting-books'],
        enabled: canView,
        queryFn: async () => {
            const response = await axios.get(API);

            return (response.data as { data?: AccountingBook[] }).data ?? [];
        },
    });

    const fiscalYearsQuery = useQuery<FiscalYearOption[]>({
        queryKey: ['accounting-books-fiscal-years'],
        enabled: canView && activeTab === 'bridge',
        queryFn: async () => {
            const response = await axios.get('/api/fiscal-years', {
                params: { per_page: 100 },
            });

            return (response.data as { data?: FiscalYearOption[] }).data ?? [];
        },
    });

    useEffect(() => {
        if (fiscalYearId === '' && (fiscalYearsQuery.data?.length ?? 0) > 0) {
            setFiscalYearId(String(fiscalYearsQuery.data?.[0]?.id ?? ''));
        }
    }, [fiscalYearId, fiscalYearsQuery.data]);

    const bridgeQuery = useQuery<BridgeReportResponse>({
        queryKey: [
            'accounting-books-bridge',
            fiscalYearId,
            baseBookCode,
            targetBookCode,
        ],
        enabled:
            canView &&
            activeTab === 'bridge' &&
            fiscalYearId !== '' &&
            targetBookCode !== '',
        queryFn: async () => {
            const response = await axios.get(`${API}/bridge-report`, {
                params: {
                    fiscal_year_id: Number(fiscalYearId),
                    base_book_code: baseBookCode,
                    target_book_code: targetBookCode,
                },
            });

            return response.data as BridgeReportResponse;
        },
    });

    const saveMutation = useMutation({
        mutationFn: async ({
            ulid,
            payload,
        }: {
            ulid?: string;
            payload: AccountingBookFormValues;
        }) => {
            const body = {
                code: payload.code.trim().toUpperCase(),
                name: payload.name.trim(),
                standard: payload.standard,
                ledger_mode: payload.ledger_mode,
                base_book_code:
                    payload.ledger_mode === 'extension'
                        ? payload.base_book_code || 'STATUTORY'
                        : null,
                is_active: payload.is_active,
                description: payload.description.trim() || null,
            };
            const response = ulid
                ? await axios.put(`${API}/${ulid}`, body)
                : await axios.post(API, body);

            return response.data as { data: AccountingBook };
        },
        onSuccess: (_data, variables) => {
            void queryClient.invalidateQueries({
                queryKey: ['accounting-books'],
            });
            void queryClient.invalidateQueries({
                queryKey: ['accounting-books-bridge'],
            });
            toast.success(
                t(
                    variables.ulid
                        ? 'accounting_books.ui.updated_success'
                        : 'accounting_books.ui.created_success',
                ),
            );
            setFormOpen(false);
            setEditing(null);
        },
        onError: (error) =>
            handleApiError(error, t('accounting_books.ui.save_failed')),
    });

    const deleteMutation = useMutation({
        mutationFn: async (ulid: string) => {
            await axios.delete(`${API}/${ulid}`);
        },
        onSuccess: () => {
            void queryClient.invalidateQueries({
                queryKey: ['accounting-books'],
            });
            void queryClient.invalidateQueries({
                queryKey: ['accounting-books-bridge'],
            });
            toast.success(t('accounting_books.ui.deleted_success'));
            setDeleting(null);
        },
        onError: (error) =>
            handleApiError(error, t('accounting_books.ui.delete_failed')),
    });

    const books = useMemo(() => booksQuery.data ?? [], [booksQuery.data]);

    const bookCodeOptions = useMemo(
        () =>
            Array.from(
                new Set([
                    ...FALLBACK_BOOK_CODES,
                    ...books.map((book) => book.code),
                ]),
            ),
        [books],
    );

    const leadingBookOptions = useMemo(
        () =>
            Array.from(
                new Set([
                    'STATUTORY',
                    ...books
                        .filter(
                            (book) =>
                                book.is_active &&
                                book.ledger_mode === 'leading' &&
                                book.code !== 'STATUTORY',
                        )
                        .map((book) => book.code),
                    ...(form.base_book_code ? [form.base_book_code] : []),
                ]),
            ),
        [books, form.base_book_code],
    );

    const openCreate = () => {
        setEditing(null);
        setForm(EMPTY_FORM);
        setFormOpen(true);
    };

    const openEdit = (book: AccountingBook) => {
        setEditing(book);
        setForm(formFromBook(book));
        setFormOpen(true);
    };

    const handleSave = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        saveMutation.mutate({ ulid: editing?.ulid, payload: form });
    };

    const renderBookActions = (book: AccountingBook) => {
        if (book.code === 'STATUTORY' || (!canEdit && !canDelete)) {
            return null;
        }

        return (
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        className="size-8 text-muted-foreground hover:text-foreground"
                        aria-label={t('accounting_books.ui.column_actions')}
                        data-testid={`accounting-books-actions-${book.code}`}
                    >
                        <MoreHorizontal className="size-4" />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    {canEdit ? (
                        <DropdownMenuItem
                            aria-label={`${t('accounting_books.ui.edit')} ${book.code}`}
                            onClick={() => openEdit(book)}
                            data-testid={`accounting-books-edit-${book.code}`}
                        >
                            {t('accounting_books.ui.edit')}
                        </DropdownMenuItem>
                    ) : null}
                    {canDelete ? (
                        <>
                            {canEdit ? <DropdownMenuSeparator /> : null}
                            <DropdownMenuItem
                                variant="destructive"
                                aria-label={`${t('accounting_books.ui.delete')} ${book.code}`}
                                onClick={() => setDeleting(book)}
                                data-testid={`accounting-books-delete-${book.code}`}
                            >
                                {t('accounting_books.ui.delete')}
                            </DropdownMenuItem>
                        </>
                    ) : null}
                </DropdownMenuContent>
            </DropdownMenu>
        );
    };

    let booksStateMessage: string | null = null;

    if (!canView) {
        booksStateMessage = t('accounting_books.ui.no_permission');
    } else if (booksQuery.isLoading) {
        booksStateMessage = t('accounting_books.ui.loading');
    } else if (booksQuery.isError) {
        booksStateMessage = t('accounting_books.ui.load_failed');
    } else if (books.length === 0) {
        booksStateMessage = t('accounting_books.ui.empty');
    }

    const bridgeRows = bridgeQuery.data?.data ?? [];
    const bridgeSummary = bridgeQuery.data?.summary;
    const hasFiscalYears = (fiscalYearsQuery.data?.length ?? 0) > 0;

    let bridgeStateMessage: string | null = null;

    if (fiscalYearsQuery.isLoading) {
        bridgeStateMessage = t('accounting_books.ui.loading');
    } else if (!hasFiscalYears) {
        bridgeStateMessage = t('accounting_books.ui.bridge_no_fiscal_year');
    } else if (bridgeQuery.isLoading) {
        bridgeStateMessage = t('accounting_books.ui.bridge_loading');
    } else if (bridgeQuery.isError) {
        bridgeStateMessage = t('accounting_books.ui.bridge_load_failed');
    } else if (bridgeRows.length === 0) {
        bridgeStateMessage = t('accounting_books.ui.bridge_empty');
    }

    const title = t('menu.accounting-books');
    const breadcrumbs = [
        { title: t('menu.dashboard'), href: '/dashboard' },
        { title, href: '/accounting-books' },
    ];

    return (
        <>
            <Helmet>
                <title>{title}</title>
            </Helmet>
            <AppLayout breadcrumbs={breadcrumbs}>
                <div className="flex w-full min-w-0 flex-col gap-4 p-4 max-md:gap-3 max-md:px-2 max-md:py-2">
                    <PageHeader
                        title={title}
                        description={t('accounting_books.ui.description')}
                        actions={
                            canCreate ? (
                                <Button
                                    type="button"
                                    size="sm"
                                    onClick={openCreate}
                                    data-testid="accounting-books-add"
                                >
                                    <Plus className="mr-2 h-4 w-4" />
                                    {t('accounting_books.ui.add_book')}
                                </Button>
                            ) : undefined
                        }
                    />

                    {!canView ? (
                        <PageBanner
                            tone="warning"
                            title={t('accounting_books.ui.no_permission')}
                        />
                    ) : (
                        <Tabs
                            value={activeTab}
                            onValueChange={(value) =>
                                setActiveTab(
                                    value === 'bridge' ? 'bridge' : 'books',
                                )
                            }
                        >
                            <TabsList>
                                <TabsTrigger
                                    value="books"
                                    data-testid="accounting-books-tab-books"
                                >
                                    {t('accounting_books.ui.tab_books')}
                                </TabsTrigger>
                                <TabsTrigger
                                    value="bridge"
                                    data-testid="accounting-books-tab-bridge"
                                >
                                    {t('accounting_books.ui.tab_bridge')}
                                </TabsTrigger>
                            </TabsList>

                            <TabsContent
                                value="books"
                                className="min-w-0 space-y-3"
                            >
                                {isMobile ? (
                                    <Card className="min-w-0 overflow-hidden md:hidden">
                                        <CardContent className="min-w-0 p-0">
                                            <div
                                                className="space-y-2 p-2"
                                                data-testid="accounting-books-table"
                                            >
                                                {booksStateMessage !== null ? (
                                                    <p className="rounded-lg bg-card p-6 text-center text-sm text-muted-foreground">
                                                        {booksStateMessage}
                                                    </p>
                                                ) : (
                                                    <table className="block w-full">
                                                        <thead className="sr-only">
                                                            <tr>
                                                                <th scope="col">
                                                                    {t(
                                                                        'accounting_books.ui.column_code',
                                                                    )}
                                                                </th>
                                                                <th scope="col">
                                                                    {t(
                                                                        'accounting_books.ui.column_name',
                                                                    )}
                                                                </th>
                                                                <th scope="col">
                                                                    {t(
                                                                        'accounting_books.ui.column_standard',
                                                                    )}
                                                                </th>
                                                                <th scope="col">
                                                                    {t(
                                                                        'accounting_books.ui.column_ledger_mode',
                                                                    )}
                                                                </th>
                                                                <th scope="col">
                                                                    {t(
                                                                        'accounting_books.ui.column_base_book',
                                                                    )}
                                                                </th>
                                                                <th scope="col">
                                                                    {t(
                                                                        'accounting_books.ui.column_status',
                                                                    )}
                                                                </th>
                                                                <th scope="col">
                                                                    {t(
                                                                        'accounting_books.ui.column_actions',
                                                                    )}
                                                                </th>
                                                            </tr>
                                                        </thead>
                                                        <tbody className="block space-y-2">
                                                            {books.map(
                                                                (book) => (
                                                                    <tr
                                                                        key={
                                                                            book.ulid
                                                                        }
                                                                        data-testid="accounting-books-row"
                                                                        className="block min-w-0 rounded-xl bg-card p-3"
                                                                    >
                                                                        <td
                                                                            colSpan={
                                                                                7
                                                                            }
                                                                            className="block p-0"
                                                                        >
                                                                            <div className="flex items-start justify-between gap-2">
                                                                                <div className="min-w-0 space-y-0.5">
                                                                                    <p className="font-medium tabular-nums">
                                                                                        {
                                                                                            book.code
                                                                                        }
                                                                                    </p>
                                                                                    <p
                                                                                        className="truncate text-sm"
                                                                                        title={
                                                                                            book.name
                                                                                        }
                                                                                    >
                                                                                        {
                                                                                            book.name
                                                                                        }
                                                                                    </p>
                                                                                </div>
                                                                                <Badge
                                                                                    variant={
                                                                                        book.is_active
                                                                                            ? 'success'
                                                                                            : 'secondary'
                                                                                    }
                                                                                >
                                                                                    {book.is_active
                                                                                        ? t(
                                                                                              'accounting_books.ui.active',
                                                                                          )
                                                                                        : t(
                                                                                              'accounting_books.ui.inactive',
                                                                                          )}
                                                                                </Badge>
                                                                            </div>
                                                                            <div className="mt-2 flex flex-wrap items-center gap-1.5">
                                                                                <Badge variant="outline">
                                                                                    {standardLabel(
                                                                                        t,
                                                                                        book.standard,
                                                                                    )}
                                                                                </Badge>
                                                                                <Badge
                                                                                    variant="outline"
                                                                                    className="capitalize"
                                                                                >
                                                                                    {ledgerModeLabel(
                                                                                        t,
                                                                                        book.ledger_mode,
                                                                                    )}
                                                                                </Badge>
                                                                                <Badge
                                                                                    variant="neutral"
                                                                                    className="tabular-nums"
                                                                                >
                                                                                    {t(
                                                                                        'accounting_books.ui.column_base_book',
                                                                                    )}

                                                                                    :{' '}
                                                                                    {book.base_book_code ??
                                                                                        '—'}
                                                                                </Badge>
                                                                            </div>
                                                                            <div className="mt-2 flex items-center justify-between gap-2">
                                                                                {book.code ===
                                                                                'STATUTORY' ? (
                                                                                    <Badge
                                                                                        variant="neutral"
                                                                                        data-testid="accounting-books-protected"
                                                                                    >
                                                                                        {t(
                                                                                            'accounting_books.ui.protected',
                                                                                        )}
                                                                                    </Badge>
                                                                                ) : (
                                                                                    <span />
                                                                                )}
                                                                                {renderBookActions(
                                                                                    book,
                                                                                )}
                                                                            </div>
                                                                        </td>
                                                                    </tr>
                                                                ),
                                                            )}
                                                        </tbody>
                                                    </table>
                                                )}
                                            </div>
                                        </CardContent>
                                    </Card>
                                ) : (
                                    <Card className="hidden min-w-0 overflow-hidden md:block">
                                        <CardContent className="min-w-0 p-0">
                                            <Table data-testid="accounting-books-table">
                                                <TableHeader>
                                                    <TableRow>
                                                        <TableHead>
                                                            {t(
                                                                'accounting_books.ui.column_code',
                                                            )}
                                                        </TableHead>
                                                        <TableHead>
                                                            {t(
                                                                'accounting_books.ui.column_name',
                                                            )}
                                                        </TableHead>
                                                        <TableHead>
                                                            {t(
                                                                'accounting_books.ui.column_standard',
                                                            )}
                                                        </TableHead>
                                                        <TableHead>
                                                            {t(
                                                                'accounting_books.ui.column_ledger_mode',
                                                            )}
                                                        </TableHead>
                                                        <TableHead>
                                                            {t(
                                                                'accounting_books.ui.column_base_book',
                                                            )}
                                                        </TableHead>
                                                        <TableHead>
                                                            {t(
                                                                'accounting_books.ui.column_status',
                                                            )}
                                                        </TableHead>
                                                        <TableHead className="text-right">
                                                            {t(
                                                                'accounting_books.ui.column_actions',
                                                            )}
                                                        </TableHead>
                                                    </TableRow>
                                                </TableHeader>
                                                <TableBody>
                                                    {booksStateMessage !==
                                                    null ? (
                                                        <TableRow>
                                                            <TableCell
                                                                colSpan={7}
                                                                className="py-8 text-center text-sm text-muted-foreground"
                                                            >
                                                                {
                                                                    booksStateMessage
                                                                }
                                                            </TableCell>
                                                        </TableRow>
                                                    ) : (
                                                        books.map((book) => (
                                                            <TableRow
                                                                key={book.ulid}
                                                                data-testid="accounting-books-row"
                                                            >
                                                                <TableCell className="font-medium tabular-nums">
                                                                    {book.code}
                                                                </TableCell>
                                                                <TableCell>
                                                                    {book.name}
                                                                </TableCell>
                                                                <TableCell>
                                                                    <Badge variant="outline">
                                                                        {standardLabel(
                                                                            t,
                                                                            book.standard,
                                                                        )}
                                                                    </Badge>
                                                                </TableCell>
                                                                <TableCell>
                                                                    <Badge
                                                                        variant="outline"
                                                                        className="capitalize"
                                                                    >
                                                                        {ledgerModeLabel(
                                                                            t,
                                                                            book.ledger_mode,
                                                                        )}
                                                                    </Badge>
                                                                </TableCell>
                                                                <TableCell className="tabular-nums">
                                                                    {book.base_book_code ??
                                                                        '—'}
                                                                </TableCell>
                                                                <TableCell>
                                                                    <Badge
                                                                        variant={
                                                                            book.is_active
                                                                                ? 'success'
                                                                                : 'secondary'
                                                                        }
                                                                    >
                                                                        {book.is_active
                                                                            ? t(
                                                                                  'accounting_books.ui.active',
                                                                              )
                                                                            : t(
                                                                                  'accounting_books.ui.inactive',
                                                                              )}
                                                                    </Badge>
                                                                </TableCell>
                                                                <TableCell className="text-right">
                                                                    {book.code ===
                                                                    'STATUTORY' ? (
                                                                        <Badge
                                                                            variant="neutral"
                                                                            data-testid="accounting-books-protected"
                                                                        >
                                                                            {t(
                                                                                'accounting_books.ui.protected',
                                                                            )}
                                                                        </Badge>
                                                                    ) : (
                                                                        <div className="flex justify-end">
                                                                            {renderBookActions(
                                                                                book,
                                                                            )}
                                                                        </div>
                                                                    )}
                                                                </TableCell>
                                                            </TableRow>
                                                        ))
                                                    )}
                                                </TableBody>
                                            </Table>
                                        </CardContent>
                                    </Card>
                                )}
                                <p className="text-xs text-muted-foreground">
                                    {t('accounting_books.ui.protected_hint')}
                                </p>
                            </TabsContent>

                            <TabsContent
                                value="bridge"
                                className="min-w-0 space-y-3"
                            >
                                <Card className="min-w-0">
                                    <CardHeader>
                                        <CardTitle className="text-base">
                                            {t(
                                                'accounting_books.ui.bridge_title',
                                            )}
                                        </CardTitle>
                                        <p className="text-sm text-muted-foreground">
                                            {t(
                                                'accounting_books.ui.bridge_description',
                                            )}
                                        </p>
                                    </CardHeader>
                                    <CardContent className="grid gap-3 sm:grid-cols-3">
                                        <div className="min-w-0 space-y-1.5">
                                            <Label htmlFor="accounting-books-bridge-fiscal-year">
                                                {t(
                                                    'accounting_books.ui.fiscal_year',
                                                )}
                                            </Label>
                                            <Select
                                                value={fiscalYearId}
                                                onValueChange={setFiscalYearId}
                                                disabled={!hasFiscalYears}
                                            >
                                                <SelectTrigger
                                                    id="accounting-books-bridge-fiscal-year"
                                                    aria-label={t(
                                                        'accounting_books.ui.fiscal_year',
                                                    )}
                                                    data-testid="accounting-books-bridge-fiscal-year"
                                                    className="w-full"
                                                >
                                                    <SelectValue
                                                        placeholder={t(
                                                            'accounting_books.ui.fiscal_year_placeholder',
                                                        )}
                                                    />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {(
                                                        fiscalYearsQuery.data ??
                                                        []
                                                    ).map((year) => (
                                                        <SelectItem
                                                            key={year.id}
                                                            value={String(
                                                                year.id,
                                                            )}
                                                        >
                                                            {year.name}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                        </div>
                                        <div className="min-w-0 space-y-1.5">
                                            <Label htmlFor="accounting-books-bridge-base-book">
                                                {t(
                                                    'accounting_books.ui.base_book',
                                                )}
                                            </Label>
                                            <Select
                                                value={baseBookCode}
                                                onValueChange={setBaseBookCode}
                                            >
                                                <SelectTrigger
                                                    id="accounting-books-bridge-base-book"
                                                    aria-label={t(
                                                        'accounting_books.ui.base_book',
                                                    )}
                                                    data-testid="accounting-books-bridge-base-book"
                                                    className="w-full"
                                                >
                                                    <SelectValue
                                                        placeholder={t(
                                                            'accounting_books.ui.base_book_placeholder',
                                                        )}
                                                    />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {bookCodeOptions.map(
                                                        (code) => (
                                                            <SelectItem
                                                                key={code}
                                                                value={code}
                                                            >
                                                                {code}
                                                            </SelectItem>
                                                        ),
                                                    )}
                                                </SelectContent>
                                            </Select>
                                        </div>
                                        <div className="min-w-0 space-y-1.5">
                                            <Label htmlFor="accounting-books-bridge-target-book">
                                                {t(
                                                    'accounting_books.ui.target_book',
                                                )}
                                            </Label>
                                            <Select
                                                value={targetBookCode}
                                                onValueChange={
                                                    setTargetBookCode
                                                }
                                            >
                                                <SelectTrigger
                                                    id="accounting-books-bridge-target-book"
                                                    aria-label={t(
                                                        'accounting_books.ui.target_book',
                                                    )}
                                                    data-testid="accounting-books-bridge-target-book"
                                                    className="w-full"
                                                >
                                                    <SelectValue
                                                        placeholder={t(
                                                            'accounting_books.ui.target_book_placeholder',
                                                        )}
                                                    />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {bookCodeOptions.map(
                                                        (code) => (
                                                            <SelectItem
                                                                key={code}
                                                                value={code}
                                                            >
                                                                {code}
                                                            </SelectItem>
                                                        ),
                                                    )}
                                                </SelectContent>
                                            </Select>
                                        </div>
                                    </CardContent>
                                </Card>

                                <div className="grid min-w-0 grid-cols-2 gap-2 md:grid-cols-4">
                                    {summaryCard(
                                        t(
                                            'accounting_books.ui.summary_base_debit',
                                        ),
                                        bridgeSummary
                                            ? formatCurrency(
                                                  bridgeSummary.total_base_debit,
                                              )
                                            : '—',
                                        'accounting-books-summary-base-debit',
                                    )}
                                    {summaryCard(
                                        t(
                                            'accounting_books.ui.summary_target_debit',
                                        ),
                                        bridgeSummary
                                            ? formatCurrency(
                                                  bridgeSummary.total_target_debit,
                                              )
                                            : '—',
                                        'accounting-books-summary-target-debit',
                                    )}
                                    {summaryCard(
                                        t(
                                            'accounting_books.ui.summary_abs_delta',
                                        ),
                                        bridgeSummary
                                            ? formatCurrency(
                                                  bridgeSummary.total_abs_delta,
                                              )
                                            : '—',
                                        'accounting-books-summary-abs-delta',
                                    )}
                                    {summaryCard(
                                        t(
                                            'accounting_books.ui.summary_differing_accounts',
                                        ),
                                        bridgeSummary
                                            ? formatNumber(
                                                  bridgeSummary.differing_accounts_count,
                                                  {
                                                      maximumFractionDigits: 0,
                                                  },
                                              )
                                            : '—',
                                        'accounting-books-summary-differing',
                                    )}
                                </div>

                                {isMobile ? (
                                    <Card className="min-w-0 overflow-hidden md:hidden">
                                        <CardContent className="min-w-0 p-0">
                                            <div
                                                className="space-y-2 p-2"
                                                data-testid="accounting-books-bridge-table"
                                            >
                                                {bridgeStateMessage !== null ? (
                                                    <p className="rounded-lg bg-card p-6 text-center text-sm text-muted-foreground">
                                                        {bridgeStateMessage}
                                                    </p>
                                                ) : (
                                                    <table className="block w-full text-sm">
                                                        <thead className="sr-only">
                                                            <tr>
                                                                <th scope="col">
                                                                    {t(
                                                                        'accounting_books.ui.column_account_code',
                                                                    )}
                                                                </th>
                                                                <th scope="col">
                                                                    {t(
                                                                        'accounting_books.ui.column_base_balance',
                                                                    )}
                                                                </th>
                                                                <th scope="col">
                                                                    {t(
                                                                        'accounting_books.ui.column_target_balance',
                                                                    )}
                                                                </th>
                                                                <th scope="col">
                                                                    {t(
                                                                        'accounting_books.ui.column_delta',
                                                                    )}
                                                                </th>
                                                            </tr>
                                                        </thead>
                                                        <tbody className="block space-y-2">
                                                            {bridgeRows.map(
                                                                (row) => (
                                                                    <tr
                                                                        key={
                                                                            row.account_id
                                                                        }
                                                                        data-testid="accounting-books-bridge-row"
                                                                        className="grid min-w-0 grid-cols-2 gap-2 rounded-xl bg-card p-3"
                                                                    >
                                                                        <td className="col-span-2 flex items-start justify-between gap-2 tabular-nums">
                                                                            <div className="min-w-0 space-y-0.5">
                                                                                <p className="font-medium">
                                                                                    {
                                                                                        row.code
                                                                                    }
                                                                                </p>
                                                                                <p
                                                                                    className="truncate text-xs text-muted-foreground"
                                                                                    title={
                                                                                        row.name
                                                                                    }
                                                                                >
                                                                                    {
                                                                                        row.name
                                                                                    }
                                                                                </p>
                                                                            </div>
                                                                            <Badge variant="outline">
                                                                                {accountTypeLabel(
                                                                                    t,
                                                                                    row.type,
                                                                                )}
                                                                            </Badge>
                                                                        </td>
                                                                        <td className="rounded-lg bg-secondary/60 p-2 text-right tabular-nums">
                                                                            <span className="block text-[11px] text-muted-foreground">
                                                                                {t(
                                                                                    'accounting_books.ui.column_base_balance',
                                                                                )}
                                                                            </span>
                                                                            <span className="block text-xs font-medium">
                                                                                {formatCurrency(
                                                                                    row.base_balance,
                                                                                )}
                                                                            </span>
                                                                        </td>
                                                                        <td className="rounded-lg bg-secondary/60 p-2 text-right tabular-nums">
                                                                            <span className="block text-[11px] text-muted-foreground">
                                                                                {t(
                                                                                    'accounting_books.ui.column_target_balance',
                                                                                )}
                                                                            </span>
                                                                            <span className="block text-xs font-medium">
                                                                                {formatCurrency(
                                                                                    row.target_balance,
                                                                                )}
                                                                            </span>
                                                                        </td>
                                                                        <td className="col-span-2 flex items-center justify-between gap-2 rounded-lg bg-secondary/60 p-2 tabular-nums">
                                                                            <span className="text-[11px] text-muted-foreground">
                                                                                {t(
                                                                                    'accounting_books.ui.column_delta',
                                                                                )}
                                                                            </span>
                                                                            <span className="text-xs font-semibold">
                                                                                {formatCurrency(
                                                                                    row.delta,
                                                                                )}
                                                                            </span>
                                                                        </td>
                                                                    </tr>
                                                                ),
                                                            )}
                                                        </tbody>
                                                    </table>
                                                )}
                                            </div>
                                        </CardContent>
                                    </Card>
                                ) : (
                                    <Card className="hidden min-w-0 overflow-hidden md:block">
                                        <CardContent className="min-w-0 p-0">
                                            <Table data-testid="accounting-books-bridge-table">
                                                <TableHeader>
                                                    <TableRow>
                                                        <TableHead>
                                                            {t(
                                                                'accounting_books.ui.column_account_code',
                                                            )}
                                                        </TableHead>
                                                        <TableHead>
                                                            {t(
                                                                'accounting_books.ui.column_account_name',
                                                            )}
                                                        </TableHead>
                                                        <TableHead>
                                                            {t(
                                                                'accounting_books.ui.column_account_type',
                                                            )}
                                                        </TableHead>
                                                        <TableHead className="text-right">
                                                            {t(
                                                                'accounting_books.ui.column_base_balance',
                                                            )}
                                                        </TableHead>
                                                        <TableHead className="text-right">
                                                            {t(
                                                                'accounting_books.ui.column_target_balance',
                                                            )}
                                                        </TableHead>
                                                        <TableHead className="text-right">
                                                            {t(
                                                                'accounting_books.ui.column_delta',
                                                            )}
                                                        </TableHead>
                                                    </TableRow>
                                                </TableHeader>
                                                <TableBody>
                                                    {bridgeStateMessage !==
                                                    null ? (
                                                        <TableRow>
                                                            <TableCell
                                                                colSpan={6}
                                                                className="py-8 text-center text-sm text-muted-foreground"
                                                            >
                                                                {
                                                                    bridgeStateMessage
                                                                }
                                                            </TableCell>
                                                        </TableRow>
                                                    ) : (
                                                        bridgeRows.map(
                                                            (row) => (
                                                                <TableRow
                                                                    key={
                                                                        row.account_id
                                                                    }
                                                                    data-testid="accounting-books-bridge-row"
                                                                >
                                                                    <TableCell className="font-medium tabular-nums">
                                                                        {
                                                                            row.code
                                                                        }
                                                                    </TableCell>
                                                                    <TableCell>
                                                                        <span
                                                                            className="block max-w-[240px] truncate"
                                                                            title={
                                                                                row.name
                                                                            }
                                                                        >
                                                                            {
                                                                                row.name
                                                                            }
                                                                        </span>
                                                                    </TableCell>
                                                                    <TableCell>
                                                                        {accountTypeLabel(
                                                                            t,
                                                                            row.type,
                                                                        )}
                                                                    </TableCell>
                                                                    <TableCell className="text-right tabular-nums">
                                                                        {formatCurrency(
                                                                            row.base_balance,
                                                                        )}
                                                                    </TableCell>
                                                                    <TableCell className="text-right tabular-nums">
                                                                        {formatCurrency(
                                                                            row.target_balance,
                                                                        )}
                                                                    </TableCell>
                                                                    <TableCell className="text-right tabular-nums">
                                                                        {formatCurrency(
                                                                            row.delta,
                                                                        )}
                                                                    </TableCell>
                                                                </TableRow>
                                                            ),
                                                        )
                                                    )}
                                                </TableBody>
                                            </Table>
                                        </CardContent>
                                    </Card>
                                )}
                            </TabsContent>
                        </Tabs>
                    )}
                </div>

                <Dialog
                    open={formOpen}
                    onOpenChange={(open) => {
                        setFormOpen(open);

                        if (!open) {
                            setEditing(null);
                        }
                    }}
                >
                    <DialogContent
                        mobileFullscreen
                        className="sm:max-w-[520px]"
                    >
                        <DialogHeader>
                            <DialogTitle>
                                {editing
                                    ? t('accounting_books.ui.edit_title')
                                    : t('accounting_books.ui.create_title')}
                            </DialogTitle>
                            <DialogDescription>
                                {editing
                                    ? t('accounting_books.ui.edit_description')
                                    : t(
                                          'accounting_books.ui.create_description',
                                      )}
                            </DialogDescription>
                        </DialogHeader>
                        <form
                            onSubmit={handleSave}
                            className="min-h-0 space-y-4 overflow-y-auto"
                        >
                            <div className="space-y-1.5">
                                <Label htmlFor="accounting-books-code">
                                    {t('accounting_books.ui.form_code')}
                                </Label>
                                <Input
                                    id="accounting-books-code"
                                    data-testid="accounting-books-code"
                                    value={form.code}
                                    onChange={(event) =>
                                        setForm((previous) => ({
                                            ...previous,
                                            code: event.target.value.toUpperCase(),
                                        }))
                                    }
                                    placeholder={t(
                                        'accounting_books.ui.form_code_placeholder',
                                    )}
                                    maxLength={24}
                                    required
                                />
                                <p className="text-xs text-muted-foreground">
                                    {t('accounting_books.ui.form_code_hint')}
                                </p>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="accounting-books-name">
                                    {t('accounting_books.ui.form_name')}
                                </Label>
                                <Input
                                    id="accounting-books-name"
                                    data-testid="accounting-books-name"
                                    value={form.name}
                                    onChange={(event) =>
                                        setForm((previous) => ({
                                            ...previous,
                                            name: event.target.value,
                                        }))
                                    }
                                    placeholder={t(
                                        'accounting_books.ui.form_name_placeholder',
                                    )}
                                    maxLength={120}
                                    required
                                />
                            </div>
                            <div className="grid gap-3 sm:grid-cols-2">
                                <div className="min-w-0 space-y-1.5">
                                    <Label htmlFor="accounting-books-standard">
                                        {t('accounting_books.ui.form_standard')}
                                    </Label>
                                    <Select
                                        value={form.standard}
                                        onValueChange={(value) =>
                                            setForm((previous) => ({
                                                ...previous,
                                                standard: value,
                                            }))
                                        }
                                    >
                                        <SelectTrigger
                                            id="accounting-books-standard"
                                            aria-label={t(
                                                'accounting_books.ui.form_standard',
                                            )}
                                            data-testid="accounting-books-standard"
                                            className="w-full"
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {STANDARDS.map((standard) => (
                                                <SelectItem
                                                    key={standard}
                                                    value={standard}
                                                >
                                                    {standardLabel(t, standard)}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div className="min-w-0 space-y-1.5">
                                    <Label htmlFor="accounting-books-ledger-mode">
                                        {t(
                                            'accounting_books.ui.form_ledger_mode',
                                        )}
                                    </Label>
                                    <Select
                                        value={form.ledger_mode}
                                        onValueChange={(value) =>
                                            setForm((previous) => ({
                                                ...previous,
                                                ledger_mode:
                                                    value as LedgerMode,
                                            }))
                                        }
                                    >
                                        <SelectTrigger
                                            id="accounting-books-ledger-mode"
                                            aria-label={t(
                                                'accounting_books.ui.form_ledger_mode',
                                            )}
                                            data-testid="accounting-books-ledger-mode"
                                            className="w-full"
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {LEDGER_MODES.map((mode) => (
                                                <SelectItem
                                                    key={mode}
                                                    value={mode}
                                                >
                                                    <span className="capitalize">
                                                        {ledgerModeLabel(
                                                            t,
                                                            mode,
                                                        )}
                                                    </span>
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                            </div>
                            {form.ledger_mode === 'extension' && (
                                <div className="space-y-1.5">
                                    <Label htmlFor="accounting-books-base-book">
                                        {t(
                                            'accounting_books.ui.form_base_book',
                                        )}
                                    </Label>
                                    <Select
                                        value={
                                            form.base_book_code || 'STATUTORY'
                                        }
                                        onValueChange={(value) =>
                                            setForm((previous) => ({
                                                ...previous,
                                                base_book_code: value,
                                            }))
                                        }
                                    >
                                        <SelectTrigger
                                            id="accounting-books-base-book"
                                            aria-label={t(
                                                'accounting_books.ui.form_base_book',
                                            )}
                                            data-testid="accounting-books-base-book"
                                            className="w-full"
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {leadingBookOptions.map((code) => (
                                                <SelectItem
                                                    key={code}
                                                    value={code}
                                                >
                                                    {code}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <p className="text-xs text-muted-foreground">
                                        {t(
                                            'accounting_books.ui.form_base_book_hint',
                                        )}
                                    </p>
                                </div>
                            )}
                            <div className="space-y-1.5">
                                <Label htmlFor="accounting-books-description">
                                    {t('accounting_books.ui.form_description')}
                                </Label>
                                <Textarea
                                    id="accounting-books-description"
                                    data-testid="accounting-books-description"
                                    value={form.description}
                                    onChange={(event) =>
                                        setForm((previous) => ({
                                            ...previous,
                                            description: event.target.value,
                                        }))
                                    }
                                    rows={2}
                                    maxLength={2000}
                                />
                            </div>
                            <div className="flex items-center justify-between gap-3 rounded-lg bg-secondary/40 p-3">
                                <Label htmlFor="accounting-books-active">
                                    {t('accounting_books.ui.form_active')}
                                </Label>
                                <Switch
                                    id="accounting-books-active"
                                    data-testid="accounting-books-active"
                                    checked={form.is_active}
                                    onCheckedChange={(checked) =>
                                        setForm((previous) => ({
                                            ...previous,
                                            is_active: checked,
                                        }))
                                    }
                                />
                            </div>
                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setFormOpen(false)}
                                    disabled={saveMutation.isPending}
                                >
                                    {t('common.cancel')}
                                </Button>
                                <Button
                                    type="submit"
                                    disabled={saveMutation.isPending}
                                    data-testid="accounting-books-save"
                                >
                                    {saveMutation.isPending && (
                                        <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                                    )}
                                    {saveMutation.isPending
                                        ? t('accounting_books.ui.saving')
                                        : t('accounting_books.ui.save')}
                                </Button>
                            </DialogFooter>
                        </form>
                    </DialogContent>
                </Dialog>

                <Dialog
                    open={deleting !== null}
                    onOpenChange={(open) => {
                        if (!open) {
                            setDeleting(null);
                        }
                    }}
                >
                    <DialogContent
                        mobileFullscreen
                        className="sm:max-w-[420px]"
                    >
                        <DialogHeader>
                            <DialogTitle>
                                {t('accounting_books.ui.delete_title')}
                            </DialogTitle>
                            <DialogDescription>
                                {t('accounting_books.ui.delete_description', {
                                    code: deleting?.code ?? '',
                                })}
                            </DialogDescription>
                        </DialogHeader>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setDeleting(null)}
                                disabled={deleteMutation.isPending}
                            >
                                {t('common.cancel')}
                            </Button>
                            <Button
                                type="button"
                                variant="destructive"
                                onClick={() =>
                                    deleting &&
                                    deleteMutation.mutate(deleting.ulid)
                                }
                                disabled={deleteMutation.isPending}
                                data-testid="accounting-books-delete-confirm"
                            >
                                {deleteMutation.isPending
                                    ? t('accounting_books.ui.deleting')
                                    : t('accounting_books.ui.delete_confirm')}
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            </AppLayout>
        </>
    );
}

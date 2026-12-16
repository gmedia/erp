import { DraftPrefillBanner } from '@/components/assistant/DraftPrefillBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { RequiredLabel } from '@/components/vehicle-loans/RequiredLabel';
import { useVehicleLoanPageText } from '@/components/vehicle-loans/useVehicleLoanPageText';
import { VehicleLoanDateTimeFields } from '@/components/vehicle-loans/VehicleLoanDateTimeFields';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import {
    prefillId,
    prefillString,
    useConsumeAssistantDraftPrefill,
} from '@/lib/assistant-draft-prefill';
import axios from '@/lib/axios';
import { useToastTranslator } from '@/utils/i18nFallback';
import { vehicleTypeLabel } from '@/utils/vehicle-loan-vehicle-type';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { toast } from 'sonner';

interface LoanForm {
    start_at: string;
    end_at: string;
    purpose: string;
    driver_id: string;
    vehicle_unit_id: string;
}

type LoanFormErrors = Partial<Record<keyof LoanForm, string>>;

interface VehicleLoanDraft {
    id: number;
    ulid: string;
    status: string;
    start_at: string | null;
    end_at: string | null;
    purpose: string | null;
    driver_id: number | null;
    vehicle_unit_id: number | null;
}

interface AssignmentOptions {
    drivers: Array<{ id: number; name: string; license_expiry: string | null }>;
    units: Array<{ id: number; plate_number: string; vehicle_type: string }>;
}

const ASSIGNMENT_TRIGGER_CLASS =
    'h-11 min-w-0 rounded-md text-left sm:h-8 [&_[data-slot=select-value]]:block [&_[data-slot=select-value]]:truncate [&_[data-slot=select-value]]:whitespace-nowrap';

const PUBLIC_ULID_PATTERN = /^[0-9A-HJKMNP-TV-Z]{26}$/i;

const emptyForm: LoanForm = {
    start_at: '',
    end_at: '',
    purpose: '',
    driver_id: '',
    vehicle_unit_id: '',
};

// Keep resumed timestamps in local time so saving does not shift the schedule.
function toLocalDateTimeInput(value: string | null | undefined): string {
    if (!value) {
        return '';
    }

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    const pad = (part: number) => String(part).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(
        date.getDate(),
    )}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

const DRAFT_DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/;

function draftDateTime(value: unknown, time: string): string {
    const date = prefillString(value);

    return date !== null && DRAFT_DATE_PATTERN.test(date)
        ? `${date}T${time}`
        : '';
}

function loanFormFromDraft(prefill: Record<string, unknown>): LoanForm {
    return {
        start_at: draftDateTime(prefill.start_at, '08:00'),
        end_at: draftDateTime(prefill.end_at, '17:00'),
        purpose: prefillString(prefill.purpose) ?? '',
        driver_id: '',
        vehicle_unit_id: prefillId(prefill.vehicle_unit_id),
    };
}

export default function VehicleLoanRequestPage() {
    const [form, setForm] = useState<LoanForm>(emptyForm);
    const [errors, setErrors] = useState<LoanFormErrors>({});
    const [draftId, setDraftId] = useState<string | null>(null);
    const [hydratedDraftId, setHydratedDraftId] = useState<string | null>(null);
    const [loading, setLoading] = useState(false);
    const [searchParams] = useSearchParams();
    const draftPrefill = useConsumeAssistantDraftPrefill(
        searchParams.get('draft') !== null ? null : 'vehicle_loan',
    );
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const { can } = usePermissions();
    const canRequest = can('vehicle_loan.request');
    const tToast = useToastTranslator('vehicle_loan_toast');
    const tShell = useToastTranslator('shell');
    const tCrudToast = useToastTranslator('crud_toast');
    const tCommon = useToastTranslator('common');
    const tPage = useVehicleLoanPageText();

    const draftParam = searchParams.get('draft');
    const resumeDraftKey =
        draftParam !== null &&
        (/^\d+$/.test(draftParam) || PUBLIC_ULID_PATTERN.test(draftParam))
            ? draftParam
            : null;
    const isResumeMode = draftParam !== null;
    const invalidResumeParam = isResumeMode && resumeDraftKey === null;

    const {
        data: draft,
        isError: isDraftError,
        isFetching: isDraftFetching,
        refetch: refetchDraft,
    } = useQuery<VehicleLoanDraft>({
        queryKey: ['vehicle-loans', 'draft', resumeDraftKey],
        queryFn: async () => {
            if (resumeDraftKey === null) {
                throw new Error('Draft key is missing');
            }

            const response = await axios.get<{ data: VehicleLoanDraft }>(
                `/api/vehicle-loans/${resumeDraftKey}`,
            );

            return response.data.data;
        },
        enabled: resumeDraftKey !== null,
        retry: false,
    });

    useEffect(() => {
        if (!draft || draft.status !== 'draft') {
            return;
        }

        if (hydratedDraftId === draft.ulid) {
            return;
        }

        setForm({
            start_at: toLocalDateTimeInput(draft.start_at),
            end_at: toLocalDateTimeInput(draft.end_at),
            purpose: draft.purpose ?? '',
            driver_id: draft.driver_id ? String(draft.driver_id) : '',
            vehicle_unit_id: draft.vehicle_unit_id
                ? String(draft.vehicle_unit_id)
                : '',
        });
        setDraftId(draft.ulid);
        setHydratedDraftId(draft.ulid);
    }, [draft, hydratedDraftId]);

    useEffect(() => {
        if (!isResumeMode && draftPrefill !== null) {
            setForm(loanFormFromDraft(draftPrefill.prefill));
        }
    }, [draftPrefill, isResumeMode]);

    const showResumeLoadError =
        isResumeMode && !draft && (invalidResumeParam || isDraftError);
    const showResumeLoading =
        isResumeMode &&
        !showResumeLoadError &&
        (!draft ||
            (draft.status === 'draft' && hydratedDraftId !== draft.ulid));
    const showResumeBlocked =
        isResumeMode && draft !== undefined && draft.status !== 'draft';
    const showForm =
        !isResumeMode ||
        (draft?.status === 'draft' && hydratedDraftId === draft.ulid);

    const loadErrorMessage = tCrudToast(
        'load_failed',
        'Gagal memuat {entity}',
        {
            entity: tPage('request.title', 'Permintaan Peminjaman Kendaraan'),
        },
    );

    const { data: options } = useQuery({
        queryKey: ['vehicle-loans', 'assignment-options'],
        queryFn: async () => {
            const response = await axios.get<AssignmentOptions>(
                '/api/vehicle-loans/assignment-options',
            );
            return response.data;
        },
        staleTime: 5 * 60 * 1000,
    });

    function update(key: keyof LoanForm, value: string) {
        setForm((current) => ({ ...current, [key]: value }));
        setErrors((current) => {
            if (!current[key]) {
                return current;
            }

            const next = { ...current };
            delete next[key];

            return next;
        });
    }

    function validate(): boolean {
        const next: LoanFormErrors = {};
        const purpose = form.purpose.trim();

        if (!form.start_at) {
            next.start_at = tPage(
                'request.error_start_required',
                'Isi waktu mulai.',
            );
        }

        if (!form.end_at) {
            next.end_at = tPage(
                'request.error_end_required',
                'Isi waktu selesai.',
            );
        } else if (
            form.start_at &&
            new Date(form.end_at) <= new Date(form.start_at)
        ) {
            next.end_at = tPage(
                'request.error_end_before_start',
                'Waktu selesai harus setelah waktu mulai.',
            );
        }

        if (purpose.length === 0) {
            next.purpose = tPage(
                'request.error_purpose_required',
                'Isi tujuan perjalanan.',
            );
        } else if (purpose.length < 5) {
            next.purpose = tPage(
                'request.error_purpose_short',
                'Tujuan minimal 5 karakter.',
            );
        }

        setErrors(next);

        return Object.keys(next).length === 0;
    }

    async function persistDraft(notifySaved: boolean): Promise<string | null> {
        setLoading(true);
        try {
            const response = draftId
                ? await axios.put(`/api/vehicle-loans/${draftId}`, form)
                : await axios.post('/api/vehicle-loans', form);
            const savedDraft = response.data.data as
                | VehicleLoanDraft
                | undefined;
            const ulid =
                savedDraft?.ulid ?? (response.data.ulid as string | undefined);

            if (!ulid) {
                toast.error(
                    tToast('request_draft_failed', 'Gagal menyimpan draft.'),
                );

                return null;
            }

            setDraftId(ulid);

            queryClient.setQueryData(
                ['vehicle-loans', 'draft', ulid],
                savedDraft,
            );

            if (notifySaved) {
                toast.success(tToast('request_draft_saved', 'Draft disimpan.'));
            }

            return ulid;
        } catch {
            toast.error(
                tToast('request_draft_failed', 'Gagal menyimpan draft.'),
            );
            return null;
        } finally {
            setLoading(false);
        }
    }

    async function saveDraft(): Promise<string | null> {
        return persistDraft(true);
    }

    async function submit() {
        if (!validate()) {
            return;
        }

        let id = draftId;

        if (id === null) {
            id = await saveDraft();
        } else {
            id = await persistDraft(false);
        }

        if (!id) {
            toast.error(
                tToast(
                    'request_draft_missing',
                    'Draft tidak ditemukan. Simpan draft terlebih dahulu.',
                ),
            );
            return;
        }

        setLoading(true);
        try {
            await axios.post(`/api/vehicle-loans/${id}/submit`);
            toast.success(
                tToast(
                    'request_submitted',
                    'Permintaan dikirim untuk persetujuan.',
                ),
            );
            setForm(emptyForm);
            setDraftId(null);
            setHydratedDraftId(null);
            void navigate(`/vehicle-loans/my?highlight=${id}`);
        } catch {
            toast.error(
                tToast(
                    'request_submit_failed',
                    'Gagal mengirim permintaan. Periksa kembali data Anda.',
                ),
            );
        } finally {
            setLoading(false);
        }
    }

    return (
        <AppLayout
            breadcrumbs={[
                {
                    title: tPage('request.breadcrumb', 'Peminjaman Kendaraan'),
                    href: '/vehicle-loans/request',
                },
                {
                    title: tPage(
                        'request.breadcrumb_leaf',
                        'Permintaan Peminjaman Kendaraan',
                    ),
                    href: '/vehicle-loans/request',
                },
            ]}
        >
            <Helmet>
                <title>
                    {tPage('request.title', 'Permintaan Peminjaman Kendaraan')}
                </title>
            </Helmet>
            <div className="mx-auto w-full max-w-2xl space-y-4 p-4 pb-24 md:p-6">
                <PageHeader
                    title={tPage(
                        'request.title',
                        'Permintaan Peminjaman Kendaraan',
                    )}
                    description={tPage(
                        'request.description',
                        'Isi jadwal dan tujuan perjalanan, simpan draf, lalu kirim untuk persetujuan.',
                    )}
                    actions={
                        <Button
                            variant="secondary"
                            asChild
                            className="min-h-11 sm:min-h-8"
                        >
                            <Link to="/vehicle-loans/dashboard">
                                {tCommon('cancel', 'Cancel')}
                            </Link>
                        </Button>
                    }
                />

                {showResumeLoading && (
                    <Card>
                        <CardContent className="py-10 text-center text-sm text-muted-foreground">
                            {tPage(
                                'detail_page.loading',
                                'Memuat detail permintaan...',
                            )}
                        </CardContent>
                    </Card>
                )}

                {showResumeLoadError && (
                    <Card>
                        <CardContent className="flex flex-col items-center gap-3 py-10 text-center">
                            <p className="font-medium">{loadErrorMessage}</p>
                            <Button
                                variant="secondary"
                                onClick={() => void refetchDraft()}
                                disabled={isDraftFetching}
                            >
                                {tShell('refresh', 'Muat ulang')}
                            </Button>
                        </CardContent>
                    </Card>
                )}

                {showResumeBlocked && (
                    <Card>
                        <CardContent className="flex flex-col items-center gap-2 py-10 text-center">
                            <p className="font-medium">
                                {tPage(
                                    'detail_page.not_found_title',
                                    'Permintaan tidak ditemukan',
                                )}
                            </p>
                            <p className="text-sm text-muted-foreground">
                                {tPage(
                                    'detail_page.not_found_description',
                                    'Data mungkin sudah dihapus atau Anda tidak memiliki akses.',
                                )}
                            </p>
                            <Button
                                variant="secondary"
                                asChild
                                className="mt-1"
                            >
                                <Link to="/vehicle-loans/dashboard">
                                    {tPage(
                                        'detail_page.back',
                                        'Kembali ke daftar',
                                    )}
                                </Link>
                            </Button>
                        </CardContent>
                    </Card>
                )}

                {draftPrefill !== null && !isResumeMode && (
                    <DraftPrefillBanner warnings={draftPrefill.warnings} />
                )}

                {showForm && (
                    <>
                        <Card className="gap-4 py-5">
                            <CardHeader className="pb-0">
                                <CardTitle className="text-base font-semibold">
                                    {tPage(
                                        'request.schedule_heading',
                                        'Jadwal',
                                    )}
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="grid gap-4 sm:grid-cols-2">
                                <VehicleLoanDateTimeFields
                                    id="start_at"
                                    label={tPage(
                                        'request.start_label',
                                        'Mulai',
                                    )}
                                    value={form.start_at}
                                    onChange={(value) =>
                                        update('start_at', value)
                                    }
                                    required
                                    error={errors.start_at}
                                />
                                <VehicleLoanDateTimeFields
                                    id="end_at"
                                    label={tPage(
                                        'request.end_label',
                                        'Selesai',
                                    )}
                                    value={form.end_at}
                                    onChange={(value) =>
                                        update('end_at', value)
                                    }
                                    required
                                    defaultHourOffset={1}
                                    error={errors.end_at}
                                />
                                <p className="text-xs text-muted-foreground sm:col-span-2">
                                    {tPage(
                                        'request.schedule_format_hint',
                                        'Format: tanggal/bulan/tahun, gunakan waktu 24 jam.',
                                    )}
                                </p>
                            </CardContent>
                        </Card>

                        <Card className="gap-4 py-5">
                            <CardHeader className="pb-0">
                                <CardTitle className="text-base font-semibold">
                                    {tPage(
                                        'request.trip_heading',
                                        'Perjalanan',
                                    )}
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="grid gap-2">
                                <RequiredLabel htmlFor="purpose">
                                    {tPage(
                                        'request.purpose_label',
                                        'Tujuan perjalanan',
                                    )}
                                </RequiredLabel>
                                <Textarea
                                    id="purpose"
                                    value={form.purpose}
                                    aria-invalid={Boolean(errors.purpose)}
                                    aria-describedby={
                                        errors.purpose
                                            ? 'purpose_error'
                                            : undefined
                                    }
                                    placeholder={tPage(
                                        'request.purpose_placeholder',
                                        'Contoh: kunjungan klien',
                                    )}
                                    onChange={(e) =>
                                        update('purpose', e.target.value)
                                    }
                                    rows={3}
                                    className="min-h-20"
                                />
                                {errors.purpose && (
                                    <p
                                        id="purpose_error"
                                        role="alert"
                                        className="text-xs text-destructive"
                                    >
                                        {errors.purpose}
                                    </p>
                                )}
                                <p className="text-xs text-muted-foreground">
                                    {tPage(
                                        'request.purpose_hint',
                                        'Jelaskan tujuan singkat agar penyetuju mudah menilai permintaan.',
                                    )}
                                </p>
                            </CardContent>
                        </Card>

                        <Card className="gap-4 py-5">
                            <CardHeader className="pb-0">
                                <CardTitle className="text-base font-semibold">
                                    {tPage(
                                        'request.assignment_heading',
                                        'Penugasan (opsional)',
                                    )}
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="grid gap-4 sm:grid-cols-2">
                                <div className="grid min-w-0 gap-1.5">
                                    <Label htmlFor="driver_id">
                                        {tPage(
                                            'request.driver_label',
                                            'Pengemudi',
                                        )}
                                    </Label>
                                    <Select
                                        value={form.driver_id || 'none'}
                                        onValueChange={(value) =>
                                            update(
                                                'driver_id',
                                                value === 'none' ? '' : value,
                                            )
                                        }
                                    >
                                        <SelectTrigger
                                            id="driver_id"
                                            className={ASSIGNMENT_TRIGGER_CLASS}
                                            title={
                                                form.driver_id
                                                    ? undefined
                                                    : tPage(
                                                          'request.undecided_option',
                                                          'Belum ditentukan (penyetuju melengkapi)',
                                                      )
                                            }
                                        >
                                            <SelectValue
                                                placeholder={tPage(
                                                    'request.driver_placeholder',
                                                    'Pilih pengemudi',
                                                )}
                                            />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem
                                                value="none"
                                                title={tPage(
                                                    'request.undecided_option',
                                                    'Belum ditentukan (penyetuju melengkapi)',
                                                )}
                                            >
                                                {tPage(
                                                    'request.undecided_option',
                                                    'Belum ditentukan (penyetuju melengkapi)',
                                                )}
                                            </SelectItem>
                                            {options?.drivers.map((driver) => (
                                                <SelectItem
                                                    key={driver.id}
                                                    value={String(driver.id)}
                                                >
                                                    {driver.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div className="grid min-w-0 gap-1.5">
                                    <Label htmlFor="vehicle_unit_id">
                                        {tPage(
                                            'request.unit_label',
                                            'Unit kendaraan',
                                        )}
                                    </Label>
                                    <Select
                                        value={form.vehicle_unit_id || 'none'}
                                        onValueChange={(value) =>
                                            update(
                                                'vehicle_unit_id',
                                                value === 'none' ? '' : value,
                                            )
                                        }
                                    >
                                        <SelectTrigger
                                            id="vehicle_unit_id"
                                            className={ASSIGNMENT_TRIGGER_CLASS}
                                            title={
                                                form.vehicle_unit_id
                                                    ? undefined
                                                    : tPage(
                                                          'request.undecided_option',
                                                          'Belum ditentukan (penyetuju melengkapi)',
                                                      )
                                            }
                                        >
                                            <SelectValue
                                                placeholder={tPage(
                                                    'request.unit_placeholder',
                                                    'Pilih unit kendaraan',
                                                )}
                                            />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem
                                                value="none"
                                                title={tPage(
                                                    'request.undecided_option',
                                                    'Belum ditentukan (penyetuju melengkapi)',
                                                )}
                                            >
                                                {tPage(
                                                    'request.undecided_option',
                                                    'Belum ditentukan (penyetuju melengkapi)',
                                                )}
                                            </SelectItem>
                                            {options?.units.map((unit) => (
                                                <SelectItem
                                                    key={unit.id}
                                                    value={String(unit.id)}
                                                >
                                                    {unit.plate_number} (
                                                    {vehicleTypeLabel(
                                                        unit.vehicle_type,
                                                        tPage,
                                                    )}
                                                    )
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <p className="text-xs text-muted-foreground sm:col-span-2">
                                    {tPage(
                                        'request.assignment_hint',
                                        'Boleh dikosongkan. Penyetuju dapat menetapkan pengemudi dan unit saat peninjauan.',
                                    )}
                                </p>
                            </CardContent>
                        </Card>

                        {canRequest && (
                            <div className="sticky bottom-0 -mx-4 flex gap-2 border-t border-border bg-background/95 p-4 backdrop-blur md:-mx-6 md:px-6">
                                <Button
                                    variant="secondary"
                                    onClick={() => void saveDraft()}
                                    disabled={loading}
                                    className="min-h-11 flex-1 sm:min-h-8"
                                >
                                    {tPage(
                                        'request.save_draft_button',
                                        'Simpan Draf',
                                    )}
                                </Button>
                                <Button
                                    onClick={() => void submit()}
                                    disabled={loading}
                                    className="min-h-11 flex-1 sm:min-h-8"
                                >
                                    {tPage(
                                        'request.submit_button',
                                        'Kirim Permintaan',
                                    )}
                                </Button>
                            </div>
                        )}
                    </>
                )}
            </div>
        </AppLayout>
    );
}

import axios from '@/lib/axios';
import { parseApiError } from '@/utils/errorHandling';
import { toast } from 'sonner';

type SubmitOptions = {
    url: string;
    body: FormData;
    setLoading: (loading: boolean) => void;
    successMessage: string;
    failureMessage: string;
    onSuccess: (responseData: unknown) => void;
};

/**
 * Untuk respons 422, tampilkan pesan validasi server (field pertama di `errors`,
 * fallback `message`). Status lain memakai pesan gagal standar halaman.
 */
function validationMessageOr(error: unknown, fallback: string): string {
    const parsed = parseApiError(error);

    if (parsed.statusCode !== 422) return fallback;

    const firstField = Object.values(parsed.details ?? {}).find(
        (messages) => messages?.[0],
    );

    return firstField?.[0] ?? parsed.message ?? fallback;
}

/**
 * Kirim FormData multipart untuk halaman Vehicle Loan (pickup/return) dengan
 * pola loading, toast sukses, dan toast gagal yang seragam.
 */
export async function submitVehicleLoanFormData({
    url,
    body,
    setLoading,
    successMessage,
    failureMessage,
    onSuccess,
}: SubmitOptions): Promise<void> {
    setLoading(true);
    try {
        const response = await axios.post(url, body);
        toast.success(successMessage);
        onSuccess(response.data);
    } catch (error) {
        toast.error(validationMessageOr(error, failureMessage));
    } finally {
        setLoading(false);
    }
}

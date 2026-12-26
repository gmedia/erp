import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { useTranslation } from '@/contexts/i18n-context';
import {
    type AssistantDraftType,
    type DraftActionItem,
    saveAssistantDraftPrefill,
} from '@/lib/assistant-draft-prefill';
import { AlertTriangle, ClipboardList, ExternalLink } from 'lucide-react';
import { useNavigate } from 'react-router-dom';

interface DraftActionCardProps {
    action: DraftActionItem;
    /** Dipanggil setelah navigasi, mis. untuk menutup drawer Asisten. */
    onNavigate?: () => void;
}

const DRAFT_TYPE_KEYS: Record<AssistantDraftType, string> = {
    vehicle_loan: 'assistant.draft.type.vehicle_loan',
    purchase_request: 'assistant.draft.type.purchase_request',
    sales_quotation: 'assistant.draft.type.sales_quotation',
    sales_order: 'assistant.draft.type.sales_order',
};

/**
 * Pratinjau satu draf dari Asisten. Tombol hanya menyiapkan prefill di
 * sessionStorage lalu membuka formulir; penyimpanan tetap dilakukan pengguna.
 */
export function DraftActionCard({ action, onNavigate }: DraftActionCardProps) {
    const { t } = useTranslation();
    const navigate = useNavigate();

    const handleOpen = () => {
        if (!saveAssistantDraftPrefill(action)) {
            return;
        }

        void navigate(action.target_route);
        onNavigate?.();
    };

    return (
        <Card
            className="gap-3 py-4"
            data-testid="assistant-draft-action-card"
            data-draft-type={action.type}
        >
            <CardHeader className="gap-1 px-4">
                <div className="flex items-center justify-between gap-2">
                    <Badge variant="secondary" className="gap-1">
                        <ClipboardList className="size-3" />
                        {t(DRAFT_TYPE_KEYS[action.type])}
                    </Badge>
                </div>
                <CardTitle className="text-base">{action.title}</CardTitle>
                <CardDescription>
                    {t('assistant.draft.not_saved_notice')}
                </CardDescription>
            </CardHeader>

            <CardContent className="flex flex-col gap-2 px-4">
                {action.summary_lines.length > 0 && (
                    <ul className="list-disc space-y-1 ps-5 text-sm">
                        {action.summary_lines.map((line, index) => (
                            <li key={`summary-${index}`}>{line}</li>
                        ))}
                    </ul>
                )}

                {action.warnings.length > 0 && (
                    <div
                        role="note"
                        className="flex flex-col gap-1 rounded-md border border-warning bg-warning-soft p-2 text-sm"
                    >
                        <p className="flex items-center gap-1 font-medium">
                            <AlertTriangle className="size-4 text-warning" />
                            {t('assistant.draft.warnings_title')}
                        </p>
                        <ul className="list-disc space-y-1 ps-5">
                            {action.warnings.map((warning, index) => (
                                <li key={`warning-${index}`}>{warning}</li>
                            ))}
                        </ul>
                    </div>
                )}
            </CardContent>

            <CardFooter className="justify-end px-4">
                <Button
                    type="button"
                    className="max-md:min-h-11"
                    onClick={handleOpen}
                    data-testid="assistant-draft-open"
                >
                    <ExternalLink className="size-4" />
                    {t('assistant.draft.open_and_review')}
                </Button>
            </CardFooter>
        </Card>
    );
}

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { statusBadgeVariant } from '@/lib/status-badge';
import type { ConsolidationRunDetail } from '@/types/consolidation';
import {
    Download,
    FileText,
    Loader2,
    Lock,
    RefreshCw,
    Scale,
} from 'lucide-react';

interface ConsolidationRunToolbarProps {
    run: ConsolidationRunDetail;
    /** Izin tulis dan run belum terkunci: aksi eliminasi/hitung ulang/kunci tampil. */
    canManage: boolean;
    busy: boolean;
    exporting: boolean;
    onManualEliminations: () => void;
    onRecompute: () => void;
    onLock: () => void;
    onExport: (format: 'xlsx' | 'pdf') => void;
}

function ManageActions({
    busy,
    onManualEliminations,
    onRecompute,
    onLock,
}: Readonly<
    Pick<
        ConsolidationRunToolbarProps,
        'busy' | 'onManualEliminations' | 'onRecompute' | 'onLock'
    >
>) {
    const { t } = useTranslation();
    const p = (key: string) => t(`page.consolidation_reports.${key}`);

    return (
        <>
            <Button
                variant="outline"
                size="sm"
                disabled={busy}
                onClick={onManualEliminations}
            >
                <Scale className="mr-2 h-4 w-4" />
                {p('manual_eliminations')}
            </Button>
            <Button
                variant="outline"
                size="sm"
                disabled={busy}
                onClick={onRecompute}
            >
                <RefreshCw className="mr-2 h-4 w-4" />
                {p('recompute_run')}
            </Button>
            <Button
                variant="outline"
                size="sm"
                disabled={busy}
                onClick={onLock}
            >
                <Lock className="mr-2 h-4 w-4" />
                {p('lock_run')}
            </Button>
        </>
    );
}

export function ConsolidationRunToolbar({
    run,
    canManage,
    busy,
    exporting,
    onManualEliminations,
    onRecompute,
    onLock,
    onExport,
}: Readonly<ConsolidationRunToolbarProps>) {
    const { t } = useTranslation();
    const p = (key: string) => t(`page.consolidation_reports.${key}`);

    return (
        <div className="flex flex-wrap items-center gap-2">
            <Badge
                variant={statusBadgeVariant(run.status)}
                data-testid="consolidation-run-status"
            >
                {t(`status.${run.status}`)}
            </Badge>
            {canManage && (
                <ManageActions
                    busy={busy}
                    onManualEliminations={onManualEliminations}
                    onRecompute={onRecompute}
                    onLock={onLock}
                />
            )}
            <Button
                variant="outline"
                size="sm"
                disabled={exporting}
                onClick={() => onExport('xlsx')}
            >
                {exporting ? (
                    <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                ) : (
                    <Download className="mr-2 h-4 w-4" />
                )}
                {p('export_excel')}
            </Button>
            <Button
                variant="outline"
                size="sm"
                disabled={exporting}
                onClick={() => onExport('pdf')}
            >
                <FileText className="mr-2 h-4 w-4" />
                {p('export_pdf')}
            </Button>
        </div>
    );
}

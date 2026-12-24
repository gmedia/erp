import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import {
    useDocumentPdf,
    type DocumentPdfResource,
} from '@/hooks/useDocumentPdf';
import { Download, Loader2, Printer } from 'lucide-react';

interface DocumentPdfActionsProps {
    resource: DocumentPdfResource;
    ulid: string;
    documentNumber?: string | null;
}

export function DocumentPdfActions(props: Readonly<DocumentPdfActionsProps>) {
    const { t } = useTranslation();
    const { download, isDownloading, openPrintPreview, isPreparingPrint } =
        useDocumentPdf(props);

    return (
        <div className="flex flex-wrap items-center gap-2">
            <Button
                type="button"
                variant="secondary"
                onClick={download}
                disabled={isDownloading}
                data-testid="document-pdf-download"
            >
                {isDownloading ? (
                    <Loader2 className="animate-spin" />
                ) : (
                    <Download />
                )}
                {isDownloading
                    ? t('document_pdf.ui.downloading')
                    : t('document_pdf.ui.download')}
            </Button>
            <Button
                type="button"
                variant="secondary"
                onClick={openPrintPreview}
                disabled={isPreparingPrint}
                data-testid="document-pdf-print"
            >
                {isPreparingPrint ? (
                    <Loader2 className="animate-spin" />
                ) : (
                    <Printer />
                )}
                {isPreparingPrint
                    ? t('document_pdf.ui.preparing')
                    : t('document_pdf.ui.print')}
            </Button>
        </div>
    );
}

'use client';

import { ChunkedFileInput } from '@/components/common/ChunkedFileInput';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import type { ChunkedUploadResult } from '@/hooks/useChunkedUpload';
import { useState, type ReactNode } from 'react';

export const EMETERAI_UPLOAD_PURPOSE = 'emeterai_source_pdf';

export type StampStatus = 'draft' | 'stamped' | 'failed' | 'voided';

export interface DocumentStamp {
    ulid: string;
    stampable_type: string;
    document_number: string;
    document_date: string;
    nominal_amount_idr: string;
    stamp_duty_amount_idr: string;
    is_mandatory_by_threshold: boolean;
    status: StampStatus;
    serial_number: string | null;
    error_message: string | null;
    void_reason: string | null;
}

export interface EligibleDocument {
    stampable_type: string;
    stampable_id: number;
    document_number: string;
    document_date: string;
    nominal_amount_idr: string;
    is_mandatory_by_threshold: boolean;
}

export interface EmeteraiConfig {
    driver: 'disabled' | 'generic_https';
    endpoint_url: string | null;
    client_id: string | null;
    has_api_key: boolean;
    threshold_amount_idr: string;
    stamp_duty_amount_idr: string;
    auto_post_journal: boolean;
    prepaid_account_id: number | null;
    expense_account_id: number | null;
    is_active: boolean;
    updated_at: string | null;
}

type Translate = (key: string, params?: Record<string, string>) => string;

const tr = (t: Translate, key: string, params?: Record<string, string>) =>
    t(`emeterai.ui.${key}`, params);

export function documentTypeKey(stampableType: string): string {
    const base = stampableType.split('\\').pop() ?? stampableType;

    return base.replace(/([a-z0-9])([A-Z])/g, '$1_$2').toLowerCase();
}

function Modal({
    title,
    description,
    testId,
    onClose,
    footer,
    children,
}: Readonly<{
    title: string;
    description: string;
    testId: string;
    onClose: () => void;
    footer: ReactNode;
    children: ReactNode;
}>) {
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-w-lg" data-testid={testId}>
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>{description}</DialogDescription>
                </DialogHeader>
                {children}
                <DialogFooter>{footer}</DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function documentKey(document: EligibleDocument): string {
    return `${document.stampable_type}:${document.stampable_id}`;
}

export function NewStampDialog({
    eligible,
    initialDocument,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    eligible: EligibleDocument[];
    initialDocument: EligibleDocument | null;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (type: string, id: number, uploadId: string) => void;
}>) {
    const { t } = useTranslation();
    const [selectedKey, setSelectedKey] = useState(
        initialDocument ? documentKey(initialDocument) : '',
    );
    const [upload, setUpload] = useState<ChunkedUploadResult | null>(null);
    const selected = eligible.find(
        (document) => documentKey(document) === selectedKey,
    );
    const placeholder = tr(
        t,
        eligible.length === 0
            ? 'dialog.new.no_eligible'
            : 'dialog.new.document_placeholder',
    );

    const submit = () => {
        if (selected && upload) {
            onSubmit(
                selected.stampable_type,
                selected.stampable_id,
                upload.uploadId,
            );
        }
    };

    return (
        <Modal
            title={tr(t, 'dialog.new.title')}
            description={tr(t, 'dialog.new.description')}
            testId="emeterai-new-dialog"
            onClose={onClose}
            footer={
                <>
                    <Button
                        variant="secondary"
                        onClick={onClose}
                        disabled={isSaving}
                    >
                        {tr(t, 'action.close')}
                    </Button>
                    <Button
                        onClick={submit}
                        disabled={isSaving || !selected || !upload}
                        data-testid="emeterai-stamp-submit"
                    >
                        {tr(
                            t,
                            isSaving ? 'action.saving' : 'dialog.new.submit',
                        )}
                    </Button>
                </>
            }
        >
            <div className="space-y-4">
                <div>
                    <Label htmlFor="emeterai-doc" className="mb-1.5 block">
                        {tr(t, 'dialog.new.document')}
                    </Label>
                    <Select
                        value={selectedKey || undefined}
                        onValueChange={setSelectedKey}
                        disabled={isSaving || eligible.length === 0}
                    >
                        <SelectTrigger
                            id="emeterai-doc"
                            data-testid="emeterai-doc"
                        >
                            <SelectValue placeholder={placeholder} />
                        </SelectTrigger>
                        <SelectContent>
                            {eligible.map((document) => (
                                <SelectItem
                                    key={documentKey(document)}
                                    value={documentKey(document)}
                                >
                                    {document.document_number}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>

                <div>
                    <Label htmlFor="emeterai-pdf" className="mb-1.5 block">
                        {tr(t, 'dialog.new.pdf')}
                    </Label>
                    <ChunkedFileInput
                        id="emeterai-pdf"
                        purpose={EMETERAI_UPLOAD_PURPOSE}
                        accept="application/pdf"
                        maxMb={10}
                        value={upload}
                        onChange={setUpload}
                        buttonLabel={tr(t, 'dialog.new.pdf_button')}
                        hint={tr(t, 'dialog.new.pdf_hint')}
                        disabled={isSaving}
                    />
                </div>
            </div>
        </Modal>
    );
}

export function VoidStampDialog({
    stamp,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    stamp: DocumentStamp;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (reason: string) => void;
}>) {
    const { t } = useTranslation();
    const [reason, setReason] = useState('');

    return (
        <Modal
            title={tr(t, 'dialog.void.title')}
            description={tr(t, 'dialog.void.description', {
                document: stamp.document_number,
            })}
            testId="emeterai-void-dialog"
            onClose={onClose}
            footer={
                <>
                    <Button
                        variant="secondary"
                        onClick={onClose}
                        disabled={isSaving}
                    >
                        {tr(t, 'action.close')}
                    </Button>
                    <Button
                        variant="destructive"
                        onClick={() => onSubmit(reason.trim())}
                        disabled={isSaving || reason.trim() === ''}
                        data-testid="emeterai-void-submit"
                    >
                        {tr(
                            t,
                            isSaving ? 'action.saving' : 'dialog.void.submit',
                        )}
                    </Button>
                </>
            }
        >
            <div>
                <Label htmlFor="emeterai-void" className="mb-1.5 block">
                    {tr(t, 'dialog.void.reason')}
                </Label>
                <Textarea
                    id="emeterai-void"
                    value={reason}
                    maxLength={255}
                    onChange={(event) => setReason(event.target.value)}
                    placeholder={tr(t, 'dialog.void.reason_placeholder')}
                    disabled={isSaving}
                />
            </div>
        </Modal>
    );
}

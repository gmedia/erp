'use client';

import { PageHeader } from '@/components/common/PageHeader';
import { LabelText } from '@/components/common/TranslatedText';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem } from '@/types';
import { ScanBarcode } from 'lucide-react';
import type { ReactNode } from 'react';
import { Helmet } from 'react-helmet-async';
import { BarcodeLookupDialog } from './BarcodeLookupDialog';

interface LotSerialPageShellProps {
    breadcrumbs: BreadcrumbItem[];
    pageTitle: string;
    title: ReactNode;
    description: ReactNode;
    barcodeOpen: boolean;
    onBarcodeOpenChange: (open: boolean) => void;
    children: ReactNode;
}

export function LotSerialPageShell({
    breadcrumbs,
    pageTitle,
    title,
    description,
    barcodeOpen,
    onBarcodeOpenChange,
    children,
}: Readonly<LotSerialPageShellProps>) {
    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout breadcrumbs={breadcrumbs}>
                <div className="flex w-full flex-col gap-3 p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={title}
                        description={description}
                        actions={
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => onBarcodeOpenChange(true)}
                            >
                                <ScanBarcode className="size-4" aria-hidden />
                                <LabelText
                                    label={{
                                        key: 'page.lot_serial.barcode_button',
                                        fallback: 'Barcode Lookup',
                                    }}
                                />
                            </Button>
                        }
                    />
                    {children}
                </div>
            </AppLayout>
            <BarcodeLookupDialog
                open={barcodeOpen}
                onClose={() => onBarcodeOpenChange(false)}
            />
        </>
    );
}

'use client';

import { memo } from 'react';

import { ViewField } from '@/components/common/ViewField';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import { formatDate } from '@/lib/utils';
import { type Company } from '@/types/company';
import {
    BUDGET_CONTROL_VARIANT,
    CONSOLIDATION_VARIANT,
    companyOptionLabel,
    formatOwnership,
    toSalesBackorderMode,
} from './company-helpers';

interface CompanyViewDialogProps {
    open: boolean;
    onClose: () => void;
    item: Company | null;
}

export const CompanyViewDialog = memo<CompanyViewDialogProps>(
    function CompanyViewDialog({ open, onClose, item }) {
        const { t } = useTranslation();
        if (!item) return null;

        const page = (key: string) => t(`page.companies.${key}`);
        const field = (key: string) => t(`form_fields.companies.${key}`);

        return (
            <ViewModalShell
                open={open}
                onClose={onClose}
                title={page('view_title')}
                description={page('view_description')}
                contentClassName="sm:max-w-xl"
            >
                <div className="grid grid-cols-1 gap-3 py-3 sm:grid-cols-2">
                    <ViewField label={field('code')} value={item.code} />
                    <ViewField label={field('name')} value={item.name} />
                    <ViewField
                        label={field('legal_name')}
                        value={item.legal_name}
                    />
                    <ViewField
                        label={field('parent_company')}
                        value={
                            item.parent_company
                                ? companyOptionLabel(item.parent_company)
                                : page('no_parent')
                        }
                    />
                    <ViewField
                        label={field('ownership_percentage')}
                        value={formatOwnership(item.ownership_percentage)}
                    />
                    <ViewField
                        label={field('consolidation_method')}
                        value={
                            <Badge
                                variant={
                                    CONSOLIDATION_VARIANT[
                                        item.consolidation_method
                                    ]
                                }
                            >
                                {page(
                                    `consolidation_${item.consolidation_method}`,
                                )}
                            </Badge>
                        }
                    />
                    <ViewField
                        label={field('acquisition_date')}
                        value={
                            item.acquisition_date
                                ? formatDate(item.acquisition_date)
                                : null
                        }
                    />
                    <ViewField
                        label={field('acquisition_exchange_rate')}
                        value={item.acquisition_exchange_rate}
                    />
                    <ViewField
                        label={field('base_currency')}
                        value={
                            item.base_currency
                                ? companyOptionLabel(item.base_currency)
                                : null
                        }
                    />
                    <ViewField label={field('tax_id')} value={item.tax_id} />
                    <ViewField
                        label={page('col_tax')}
                        value={page(
                            item.is_pkp ? 'badge_pkp' : 'badge_non_pkp',
                        )}
                    />
                    <ViewField
                        label={page('col_status')}
                        value={page(
                            item.is_active
                                ? 'status_active'
                                : 'status_inactive',
                        )}
                    />
                    <ViewField
                        label={page('budget_control_mode')}
                        value={
                            <Badge
                                variant={
                                    BUDGET_CONTROL_VARIANT[
                                        item.budget_control_mode ?? 'off'
                                    ]
                                }
                            >
                                {page(
                                    `budget_control_${item.budget_control_mode ?? 'off'}`,
                                )}
                            </Badge>
                        }
                    />
                    <ViewField
                        label={field('sales_backorder_enabled')}
                        value={t(
                            `sales_backorder.ui.mode_${toSalesBackorderMode(item.sales_backorder_enabled)}`,
                        )}
                    />
                    <ViewField label={field('address')} value={item.address} />
                    <ViewField label={field('phone')} value={item.phone} />
                    <ViewField label={field('email')} value={item.email} />
                    <ViewField label={field('website')} value={item.website} />
                    <ViewField
                        label={field('pdf_signer_name')}
                        value={item.pdf_signer_name}
                    />
                    <ViewField
                        label={field('pdf_signer_title')}
                        value={item.pdf_signer_title}
                    />
                    <ViewField
                        label={field('signature')}
                        value={page(
                            item.has_pdf_signature
                                ? 'signature_attached'
                                : 'signature_missing',
                        )}
                    />
                    <ViewField
                        label={page('branches_count')}
                        value={String(item.branches_count ?? 0)}
                    />
                    <ViewField
                        label={page('subsidiaries_count')}
                        value={String(item.subsidiaries_count ?? 0)}
                    />
                </div>
            </ViewModalShell>
        );
    },
);

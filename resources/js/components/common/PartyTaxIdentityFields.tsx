'use client';

import { DatePickerField } from '@/components/common/DatePickerField';
import { InputField } from '@/components/common/InputField';
import { SwitchField } from '@/components/common/SwitchField';
import { TextareaField } from '@/components/common/TextareaField';
import {
    LabelText,
    type TranslatableLabel,
} from '@/components/common/TranslatedText';
import type {
    PartyTaxIdentity,
    PartyTaxIdentityFormData,
} from '@/types/tax-identity';
import { useFormContext, useWatch } from 'react-hook-form';

type FieldLabel = (key: string, fallback: string) => TranslatableLabel;

export const emptyPartyTaxIdentity: PartyTaxIdentityFormData = {
    npwp_16: '',
    nik: '',
    nitku_22: '',
    is_pkp: false,
    pkp_number: '',
    pkp_registered_at: '',
    tax_address: '',
};

export function toPartyTaxIdentityFormValues(
    entity: Partial<PartyTaxIdentity>,
): PartyTaxIdentityFormData {
    return {
        npwp_16: entity.npwp_16 ?? '',
        nik: entity.nik ?? '',
        nitku_22: entity.nitku_22 ?? '',
        is_pkp: Boolean(entity.is_pkp),
        pkp_number: entity.pkp_number ?? '',
        pkp_registered_at: entity.pkp_registered_at ?? '',
        tax_address: entity.tax_address ?? '',
    };
}

export function PartyTaxIdentityFields({
    fl,
    withNik = true,
}: Readonly<{ fl: FieldLabel; withNik?: boolean }>) {
    const { control } = useFormContext<PartyTaxIdentityFormData>();
    const isPkp = Boolean(useWatch({ control, name: 'is_pkp' }));

    return (
        <div className="space-y-3">
            <h3 className="text-sm font-semibold text-foreground">
                <LabelText label={fl('tax_identity_title', 'Tax identity')} />
            </h3>
            <InputField
                name="npwp_16"
                label={fl('npwp_16', 'NPWP (16 digits)')}
                placeholder={fl('npwp_16_placeholder', '16-digit NPWP')}
                inputMode="numeric"
                maxLength={16}
            />
            {withNik && (
                <InputField
                    name="nik"
                    label={fl('nik', 'NIK (16 digits)')}
                    placeholder={fl('nik_placeholder', '16-digit NIK')}
                    inputMode="numeric"
                    maxLength={16}
                />
            )}
            <InputField
                name="nitku_22"
                label={fl('nitku_22', 'NITKU (22 digits)')}
                placeholder={fl('nitku_22_placeholder', '22-digit NITKU')}
                inputMode="numeric"
                maxLength={22}
            />
            <SwitchField
                name="is_pkp"
                label={fl('is_pkp', 'Taxable Entrepreneur (PKP)')}
            />
            <InputField
                name="pkp_number"
                label={fl('pkp_number', 'PKP number')}
                placeholder={fl('pkp_number_placeholder', 'PKP number')}
                disabled={!isPkp}
            />
            <DatePickerField
                name="pkp_registered_at"
                label={fl('pkp_registered_at', 'PKP registered on')}
                locked={!isPkp}
            />
            <TextareaField
                name="tax_address"
                label={fl('tax_address', 'Tax address')}
                rows={2}
            />
        </div>
    );
}

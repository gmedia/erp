'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { FinanceField } from '@/components/finance/FinanceFormDialog';
import {
    FINANCE_DIRECTIONS,
    type FinanceDirection,
} from '@/components/finance/useEligibleDocuments';
import { type FinancePartyState } from '@/components/finance/useFinanceParty';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';

type NamedOption = {
    id: number;
    name: string;
};

/**
 * Pilihan arah (piutang/utang) untuk formulir Kontrabon dan Giro Mundur.
 * `i18nPrefix` menentukan kunci terjemahan modul (mis. `page.kontrabon`).
 */
export function FinanceDirectionField({
    i18nPrefix,
    id,
    value,
    onChange,
}: Readonly<{
    i18nPrefix: string;
    id: string;
    value: FinanceDirection;
    onChange: (value: FinanceDirection) => void;
}>) {
    const { t } = useTranslation();

    return (
        <FinanceField label={t(`${i18nPrefix}.direction`)} htmlFor={id}>
            <Select
                value={value}
                onValueChange={(next) => onChange(next as FinanceDirection)}
            >
                <SelectTrigger id={id}>
                    <SelectValue
                        placeholder={t(
                            `${i18nPrefix}.form.direction_placeholder`,
                        )}
                    />
                </SelectTrigger>
                <SelectContent>
                    {FINANCE_DIRECTIONS.map((direction) => (
                        <SelectItem key={direction} value={direction}>
                            {t(`${i18nPrefix}.direction.${direction}`)}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </FinanceField>
    );
}

/**
 * Pasangan field arah + pelanggan/pemasok, terhubung ke `useFinanceParty`.
 * `onChange` dipanggil setelah arah atau pihak berubah (mis. reset pilihan dokumen).
 */
export function FinancePartyFields({
    i18nPrefix,
    directionId,
    party,
    onChange,
    accessibleName = false,
}: Readonly<{
    i18nPrefix: string;
    directionId: string;
    party: FinancePartyState;
    onChange: () => void;
    accessibleName?: boolean;
}>) {
    return (
        <>
            <FinanceDirectionField
                i18nPrefix={i18nPrefix}
                id={directionId}
                value={party.direction}
                onChange={(value) => {
                    party.changeDirection(value);
                    onChange();
                }}
            />
            <FinanceCounterpartyField
                i18nPrefix={i18nPrefix}
                direction={party.direction}
                value={party.counterpartyId}
                accessibleName={accessibleName}
                onChange={(value) => {
                    party.setCounterpartyId(value);
                    onChange();
                }}
            />
        </>
    );
}

/**
 * Pilihan pelanggan (piutang) atau pemasok (utang) sesuai arah. `accessibleName`
 * menambahkan `aria-label` pada pemicu pilihan (dipakai formulir Kontrabon).
 */
export function FinanceCounterpartyField({
    i18nPrefix,
    direction,
    value,
    onChange,
    accessibleName = false,
}: Readonly<{
    i18nPrefix: string;
    direction: FinanceDirection;
    value: string;
    onChange: (value: string) => void;
    accessibleName?: boolean;
}>) {
    const { t } = useTranslation();
    const party = direction === 'receivable' ? 'customer' : 'supplier';
    const partyLabel = t(`${i18nPrefix}.form.${party}`);

    return (
        <FinanceField label={partyLabel}>
            <AsyncSelect<NamedOption>
                key={direction}
                value={value}
                onValueChange={onChange}
                url={
                    direction === 'receivable'
                        ? '/api/customers'
                        : '/api/suppliers'
                }
                labelFn={(option) => option.name}
                placeholder={t(`${i18nPrefix}.form.select_${party}`)}
                label={accessibleName ? partyLabel : undefined}
            />
        </FinanceField>
    );
}

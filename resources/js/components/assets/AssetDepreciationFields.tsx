'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { type Asset, type AssetAccount } from '@/types/asset';

/** Pilihan akun sama dengan yang diterima impor aset: akun daun aktif di COA aktif. */
const POSTABLE_ACCOUNT_URL = '/api/accounts?is_active=1&has_children=0';

const accountLabel = (account: AssetAccount): string =>
    `${account.code} ${account.name}`;

const initialAccountLabel = (
    account: AssetAccount | null | undefined,
): string | undefined => (account ? accountLabel(account) : undefined);

interface AssetDepreciationFieldsProps {
    entity?: Asset | null;
    fl: (key: string, fallback: string) => string;
}

export function AssetDepreciationFields({
    entity,
    fl,
}: Readonly<AssetDepreciationFieldsProps>) {
    const noAccountOption = {
        value: '',
        label: fl('depreciation_account_none', 'No account'),
    };

    return (
        <div>
            <h3 className="mb-4 text-lg font-medium">
                {fl('section_depreciation', 'Depreciation')}
            </h3>
            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                <SelectField
                    name="depreciation_method"
                    label={fl('depreciation_method', 'Depreciation Method')}
                    hint="assets.depreciation_method"
                    options={[
                        {
                            value: 'straight_line',
                            label: fl(
                                'depreciation_method_straight_line',
                                'Straight Line',
                            ),
                        },
                        {
                            value: 'declining_balance',
                            label: fl(
                                'depreciation_method_declining_balance',
                                'Declining Balance',
                            ),
                        },
                    ]}
                />
                <DatePickerField
                    name="depreciation_start_date"
                    label={fl(
                        'depreciation_start_date',
                        'Depreciation Start Date',
                    )}
                    hint="assets.depreciation_start_date"
                    placeholder={fl(
                        'depreciation_start_date_placeholder',
                        'Pick a date',
                    )}
                />
                <InputField
                    name="useful_life_months"
                    label={fl('useful_life_months', 'Useful Life (Months)')}
                    hint="assets.useful_life_months"
                    type="number"
                    step="any"
                    placeholder={fl('useful_life_months_placeholder', '48')}
                />
                <InputField
                    name="salvage_value"
                    label={fl('salvage_value', 'Salvage Value')}
                    hint="assets.salvage_value"
                    type="number"
                    step="0.01"
                    placeholder={fl('salvage_value_placeholder', '0')}
                />
                <AsyncSelectField<AssetAccount>
                    name="depreciation_expense_account_id"
                    label={fl(
                        'depreciation_expense_account',
                        'Depreciation Expense Account',
                    )}
                    hint="assets.depreciation_expense_account"
                    url={POSTABLE_ACCOUNT_URL}
                    placeholder={fl(
                        'depreciation_account_placeholder',
                        'Select an account',
                    )}
                    labelFn={accountLabel}
                    initialLabel={initialAccountLabel(
                        entity?.depreciation_expense_account,
                    )}
                    leadingOption={noAccountOption}
                />
                <AsyncSelectField<AssetAccount>
                    name="accumulated_depr_account_id"
                    label={fl(
                        'accumulated_depr_account',
                        'Accumulated Depreciation Account',
                    )}
                    hint="assets.accumulated_depr_account"
                    url={POSTABLE_ACCOUNT_URL}
                    placeholder={fl(
                        'depreciation_account_placeholder',
                        'Select an account',
                    )}
                    labelFn={accountLabel}
                    initialLabel={initialAccountLabel(
                        entity?.accumulated_depr_account,
                    )}
                    leadingOption={noAccountOption}
                />
            </div>
        </div>
    );
}

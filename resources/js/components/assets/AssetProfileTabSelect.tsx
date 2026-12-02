import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import type { LucideIcon } from 'lucide-react';

export interface AssetProfileTabOption {
    value: string;
    icon: LucideIcon;
    labelKey: string;
}

interface AssetProfileTabSelectProps {
    options: AssetProfileTabOption[];
    value: string;
    onValueChange: (value: string) => void;
}

/**
 * Pengganti strip tab halaman profil aset untuk layar ponsel (max-sm).
 * Menampilkan nama tab aktif dan mengganti isi tab lewat state induk.
 */
export function AssetProfileTabSelect({
    options,
    value,
    onValueChange,
}: Readonly<AssetProfileTabSelectProps>) {
    const { t } = useTranslation();

    return (
        <Select value={value} onValueChange={onValueChange}>
            <SelectTrigger
                aria-label={t('assets.profile.tab_select_label')}
                data-testid="asset-profile-tab-select"
                className="h-11 w-full bg-background text-sm font-medium"
            >
                <SelectValue />
            </SelectTrigger>
            <SelectContent position="popper">
                {options.map(({ value: optionValue, icon: Icon, labelKey }) => (
                    <SelectItem
                        key={optionValue}
                        value={optionValue}
                        className="min-h-11"
                        data-testid={`asset-profile-tab-option-${optionValue}`}
                    >
                        <span className="flex items-center gap-2">
                            <Icon className="h-4 w-4" />
                            {t(`assets.profile.${labelKey}`)}
                        </span>
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

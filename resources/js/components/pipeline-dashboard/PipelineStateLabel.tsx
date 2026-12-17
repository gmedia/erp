import { StatusText } from '@/components/common/StatusBadgeLabel';
import { TranslatedText } from '@/components/common/TranslatedText';
import { pipelineStateTranslationKey } from '@/lib/status-badge';

export function PipelineStateLabel({
    name,
    code,
}: Readonly<{ name: string; code?: string | null }>) {
    const key = pipelineStateTranslationKey(code);

    if (!key) {
        return <StatusText status={name} />;
    }

    return <TranslatedText k={key} fallback={name} />;
}

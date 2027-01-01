import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Combobox } from '@/components/admin/combobox';
import { FieldDescription } from '@/components/ui/field';
import { formatNumber } from '@/lib/format';
import { organisationOptions } from '@/routes/admin/agents';

type OrganisationOptions = {
    data: { id: string; name: string }[];
    total: number;
    is_total_capped: boolean;
};

const SEARCH_DELAY_MS = 300;

/** Search the actor's current management perimeter using the bounded options route. */
export function AgentOrganisationPicker({
    isInvalid,
}: {
    isInvalid: boolean;
}) {
    const { t } = useTranslation();
    const [search, setSearch] = useState('');
    const [selected, setSelected] = useState<{ value: string; label: string }>();
    const [results, setResults] = useState<OrganisationOptions>();
    const [isLoading, setIsLoading] = useState(true);
    const [hasError, setHasError] = useState(false);

    useEffect(() => {
        const request = new AbortController();
        const timeout = window.setTimeout(async () => {
            try {
                const response = await fetch(
                    organisationOptions.url({ query: { search } }),
                    {
                        headers: { Accept: 'application/json' },
                        signal: request.signal,
                    },
                );
                if (!response.ok) {
                    throw new Error();
                }
                const options = (await response.json()) as OrganisationOptions;

                if (!request.signal.aborted) {
                    setResults(options);
                    setHasError(false);
                }
            } catch {
                if (!request.signal.aborted) {
                    setResults(undefined);
                    setHasError(true);
                }
            } finally {
                if (!request.signal.aborted) {
                    setIsLoading(false);
                }
            }
        }, SEARCH_DELAY_MS);

        return () => {
            window.clearTimeout(timeout);
            request.abort();
        };
    }, [search]);

    const options = (results?.data ?? []).map(({ id, name }) => ({
        value: id,
        label: name,
    }));
    return (
        <>
            <Combobox
                id="agent-organisation"
                name="organisation_id"
                required
                placeholder={t('admin.agents.organisationPlaceholder')}
                options={options}
                value={selected?.value ?? ''}
                selectedLabel={selected?.label}
                searchValue={search}
                onValueChange={(value) =>
                    setSelected(options.find((option) => option.value === value))
                }
                onSearchChange={(query) => {
                    if (query !== search) {
                        setIsLoading(true);
                        setSearch(query);
                    }
                }}
                shouldFilter={false}
                isLoading={isLoading}
                emptyText={hasError ? t('pageLoad.error') : undefined}
                aria-invalid={isInvalid || undefined}
                aria-describedby={
                    isInvalid ? 'agent-organisation-error' : undefined
                }
                className="w-full"
            />
            {results && !isLoading && results.total > options.length && (
                <FieldDescription role="status">
                    {t(
                        results.is_total_capped
                            ? 'common.showingCappedCount'
                            : 'common.showingCount',
                        {
                            shown: formatNumber(options.length),
                            total: formatNumber(results.total),
                        },
                    )}
                </FieldDescription>
            )}
        </>
    );
}

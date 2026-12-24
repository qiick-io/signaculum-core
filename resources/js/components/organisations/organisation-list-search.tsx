import { useCallback, useEffect, useState } from 'react';
import { FilterBar } from '@/components/admin/filter-bar';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';

/** The server search above an organisation list. The page lives in the URL, like every list. */
export function OrganisationListSearch({
    search: serverSearch,
    placeholder,
    only,
}: {
    /** The search the server applied. */
    search: string;
    placeholder: string;
    /** The props a search reloads. */
    only: string[];
}) {
    const [search, setSearch] = useState(serverSearch);
    const visit = useFilterBarVisit({ only });

    useEffect(() => {
        setSearch(serverSearch);
    }, [serverSearch]);

    useDebouncedServerSearch(
        search,
        serverSearch,
        useCallback(
            (value: string) => visit({ search: value || null }),
            [visit],
        ),
    );

    return (
        <FilterBar
            search={search}
            onSearchChange={setSearch}
            searchPlaceholder={placeholder}
        />
    );
}

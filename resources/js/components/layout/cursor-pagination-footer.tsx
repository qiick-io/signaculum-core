import { Link } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { formatNumber } from '@/lib/format';

export type CursorPaginationState = {
    previous: string | null;
    next: string | null;
    total: number;
    is_total_capped: boolean;
};

/** Counts the bounded rows shown and links to the adjacent keyset pages. */
export function CursorPaginationFooter({
    pagination,
    count,
}: {
    pagination: CursorPaginationState;
    count: number;
}) {
    const { t } = useTranslation();

    if (pagination.total === 0) {
        return null;
    }

    return (
        <div className="flex flex-wrap items-center justify-between gap-2">
            <p
                className="text-sm text-muted-foreground"
                data-test="pagination-range"
            >
                {t(
                    pagination.is_total_capped
                        ? 'common.showingCappedCount'
                        : 'common.showingCount',
                    {
                        shown: formatNumber(count),
                        total: formatNumber(pagination.total),
                    },
                )}
            </p>
            <div className="flex gap-2">
                {pagination.previous && (
                    <Button variant="outline" asChild>
                        <Link href={pagination.previous} rel="prev">
                            {t('common.previousPage')}
                        </Link>
                    </Button>
                )}
                {pagination.next && (
                    <Button variant="outline" asChild>
                        <Link href={pagination.next} rel="next">
                            {t('common.nextPage')}
                        </Link>
                    </Button>
                )}
            </div>
        </div>
    );
}

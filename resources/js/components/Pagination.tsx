import { Paginated } from '@/types';
import { Link } from '@inertiajs/react';

type Props = {
    page: Pick<Paginated<unknown>, 'current_page' | 'last_page' | 'total' | 'from' | 'to' | 'prev_page_url' | 'next_page_url'>;
    noun?: string;
    /** Lists not sorted by date read better with "← Anterior" / "Siguiente →". */
    labels?: [string, string];
};

/** Previous / next links for a server-paginated list; keeps the scroll so the user stays where the list is. */
export function Pagination({ page, noun = 'registros', labels = ['← Más recientes', 'Anteriores →'] }: Props) {
    if (page.last_page <= 1) {
        return null;
    }

    return (
        <nav className="flex items-center justify-between gap-3 text-sm" aria-label="Paginación">
            {page.prev_page_url ? (
                <Link href={page.prev_page_url} preserveScroll preserveState className="font-medium text-blue-700 hover:underline">
                    {labels[0]}
                </Link>
            ) : (
                <span />
            )}
            <span className="text-slate-500">
                {page.from}–{page.to} de {page.total} {noun}
            </span>
            {page.next_page_url ? (
                <Link href={page.next_page_url} preserveScroll preserveState className="font-medium text-blue-700 hover:underline">
                    {labels[1]}
                </Link>
            ) : (
                <span />
            )}
        </nav>
    );
}

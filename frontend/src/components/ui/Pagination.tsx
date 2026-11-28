import { ChevronLeft, ChevronRight, MoreHorizontal } from 'lucide-react';
import { type FormEvent, useState } from 'react';

import { clampPage, pageItems, pageWindow } from '../../lib/pagination';
import { Button } from './Button';

export function Pagination({
    page,
    lastPage,
    total,
    perPage,
    showSummary = true,
    onPageChange,
}: {
    page: number;
    lastPage: number;
    total?: number;
    perPage?: number;
    showSummary?: boolean;
    onPageChange: (page: number) => void;
}) {
    const [jump, setJump] = useState<{ gap: number; value: string } | null>(null);

    if (total === 0) {
        return null;
    }

    const range = total !== undefined && perPage !== undefined ? pageWindow(page, perPage, total) : null;

    if ((range && range.to === 0) || (total === undefined && lastPage <= 1)) {
        return null;
    }

    let summary = `Halaman ${page} dari ${lastPage}`;

    if (range && range.to > 0 && total !== undefined) {
        summary =
            range.from === range.to
                ? `Menampilkan ${range.from} dari ${total}`
                : `Menampilkan ${range.from}–${range.to} dari ${total}`;
    }

    const submitJump = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (jump) {
            const value = jump.value.trim();

            if (value !== '' && Number.isFinite(Number(value))) {
                onPageChange(clampPage(Number(value), lastPage));
            }
        }
        setJump(null);
    };

    return (
        <nav
            aria-label="Paginasi"
            className="flex flex-wrap items-center justify-between gap-3 pt-3 text-xs text-light-muted dark:text-gray-400"
        >
            {showSummary ? <p>{summary}</p> : null}
            <div className={`flex flex-wrap items-center justify-end gap-1${showSummary ? '' : ' ml-auto'}`}>
                <Button
                    variant="secondary"
                    size="sm"
                    aria-label="Halaman sebelumnya"
                    disabled={page <= 1}
                    onClick={() => onPageChange(page - 1)}
                >
                    <ChevronLeft className="h-4 w-4" aria-hidden="true" />
                </Button>
                {pageItems(page, lastPage).map((item, index) =>
                    item === 'gap' ? (
                        jump?.gap === index ? (
                            <form key={`gap-${index}`} onSubmit={submitJump} className="flex items-center gap-1">
                                <input
                                    type="number"
                                    min={1}
                                    max={lastPage}
                                    value={jump.value}
                                    onChange={(event) => setJump({ gap: index, value: event.target.value })}
                                    aria-label="Nomor halaman"
                                    className="h-8 w-16 rounded-xl border border-light-muted bg-light-surface px-2 text-xs text-light-text dark:border-surface-300 dark:bg-surface-600 dark:text-gray-100"
                                />
                                <Button type="submit" size="sm" aria-label="Pergi ke halaman">
                                    Pergi
                                </Button>
                            </form>
                        ) : (
                            <Button
                                key={`gap-${index}`}
                                variant="ghost"
                                size="sm"
                                aria-label="Lompat ke halaman"
                                onClick={() => setJump({ gap: index, value: '' })}
                            >
                                <MoreHorizontal className="h-4 w-4" aria-hidden="true" />
                            </Button>
                        )
                    ) : (
                        <Button
                            key={item}
                            variant={item === page ? 'primary' : 'ghost'}
                            size="sm"
                            aria-label={`Halaman ${item}`}
                            aria-current={item === page ? 'page' : undefined}
                            onClick={() => onPageChange(item)}
                        >
                            {item}
                        </Button>
                    )
                )}
                <Button
                    variant="secondary"
                    size="sm"
                    aria-label="Halaman berikutnya"
                    disabled={page >= lastPage}
                    onClick={() => onPageChange(page + 1)}
                >
                    <ChevronRight className="h-4 w-4" aria-hidden="true" />
                </Button>
            </div>
        </nav>
    );
}

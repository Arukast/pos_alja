import type { Paginated } from '../api/types';

export type PageItem = number | 'gap';

export function pageItems(current: number, last: number): PageItem[] {
    if (last <= 5) {
        return Array.from({ length: Math.max(last, 0) }, (_, index) => index + 1);
    }

    const pages = [...new Set([1, current - 1, current, current + 1, last])]
        .filter((value) => value >= 1 && value <= last)
        .sort((a, b) => a - b);

    const items: PageItem[] = [];

    pages.forEach((value, index) => {
        if (index > 0 && value - pages[index - 1] > 1) {
            items.push('gap');
        }
        items.push(value);
    });

    return items;
}

export function clampPage(value: number, last: number): number {
    return Math.max(1, Math.min(value, last));
}

export function pageWindow(page: number, perPage: number, total: number): { from: number; to: number } {
    const from = (page - 1) * perPage + 1;

    if (total <= 0 || page < 1 || perPage < 1 || from > total) {
        return { from: 0, to: 0 };
    }

    return { from, to: Math.min(page * perPage, total) };
}

export function collectionAsPage<T>(data: T[]): Paginated<T> {
    return {
        data,
        links: { first: null, last: null, prev: null, next: null },
        meta: {
            current_page: 1,
            last_page: 1,
            per_page: data.length,
            total: data.length,
        },
    };
}

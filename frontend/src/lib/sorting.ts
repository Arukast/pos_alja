import type { QueryClient } from '@tanstack/react-query';

export type TableSort = { sort: string; direction: 'asc' | 'desc' };
export type TableQueryParams = { page: number; sort?: string; direction?: 'asc' | 'desc' };

export function nextSort(current: TableSort | null, key: string): TableSort | null {
    if (!current || current.sort !== key) {
        return { sort: key, direction: 'asc' };
    }

    return current.direction === 'asc' ? { sort: key, direction: 'desc' } : null;
}

export function queryKeySignature(queryKey: readonly unknown[]): string {
    return JSON.stringify(queryKey);
}

export function ariaSort(current: TableSort | null, key: string): 'ascending' | 'descending' | 'none' {
    if (!current || current.sort !== key) {
        return 'none';
    }

    return current.direction === 'asc' ? 'ascending' : 'descending';
}

export function invalidateListQueries(queryClient: QueryClient, queryKey: readonly unknown[]): void {
    void queryClient.invalidateQueries({ queryKey });
    void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
}

<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Support;

use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Serializes a report section (paginator, resource-collection data, or a
 * plain/sliced array) into the standard nested envelope:
 * {data, links: {first,last,prev,next}, meta: {current_page,last_page,per_page,total,from,to}}.
 *
 * Links are built from the current request so the section's own page
 * parameter (e.g. payments_page) is used and every other query-string
 * entry (branch, dates, filters, sibling section params) is preserved.
 */
final class ReportPage
{
    /**
     * Wrap a paginator whose items have already been transformed to arrays.
     *
     * @param  array<int, mixed>  $data
     * @return array{data: array<int, mixed>, links: array{first: string, last: string, prev: ?string, next: ?string}, meta: array{current_page: int, last_page: int, per_page: int, total: int, from: ?int, to: ?int}}
     */
    public static function fromPaginator(LengthAwarePaginator $paginator, array $data, Request $request, string $pageName): array
    {
        return self::build(
            array_values($data),
            $paginator->currentPage(),
            $paginator->lastPage(),
            $paginator->perPage(),
            $paginator->total(),
            $paginator->firstItem(),
            $paginator->lastItem(),
            $request,
            $pageName,
        );
    }

    /**
     * Slice a full, deterministically sorted array and wrap the page.
     *
     * @param  array<int, mixed>  $items
     * @return array{data: array<int, mixed>, links: array{first: string, last: string, prev: ?string, next: ?string}, meta: array{current_page: int, last_page: int, per_page: int, total: int, from: ?int, to: ?int}}
     */
    public static function fromArray(array $items, int $page, int $perPage, Request $request, string $pageName): array
    {
        $page = max(1, $page);
        $perPage = max(1, $perPage);
        $total = count($items);
        $slice = array_slice($items, ($page - 1) * $perPage, $perPage);

        return self::fromSlice($slice, $total, $page, $perPage, $request, $pageName);
    }

    /**
     * Wrap an already-sliced page of a full-scope collection.
     *
     * @param  array<int, mixed>  $slice
     * @return array{data: array<int, mixed>, links: array{first: string, last: string, prev: ?string, next: ?string}, meta: array{current_page: int, last_page: int, per_page: int, total: int, from: ?int, to: ?int}}
     */
    public static function fromSlice(array $slice, int $total, int $page, int $perPage, Request $request, string $pageName): array
    {
        $page = max(1, $page);
        $perPage = max(1, $perPage);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;
        $count = count($slice);

        return self::build(
            array_values($slice),
            $page,
            $lastPage,
            $perPage,
            $total,
            $count > 0 ? $offset + 1 : null,
            $count > 0 ? $offset + $count : null,
            $request,
            $pageName,
        );
    }

    /**
     * @param  array<int, mixed>  $data
     * @return array{data: array<int, mixed>, links: array{first: string, last: string, prev: ?string, next: ?string}, meta: array{current_page: int, last_page: int, per_page: int, total: int, from: ?int, to: ?int}}
     */
    private static function build(
        array $data,
        int $currentPage,
        int $lastPage,
        int $perPage,
        int $total,
        ?int $from,
        ?int $to,
        Request $request,
        string $pageName,
    ): array {
        $lastPage = max(1, $lastPage);

        return [
            'data' => $data,
            'links' => [
                'first' => self::urlForPage($request, $pageName, 1),
                'last' => self::urlForPage($request, $pageName, $lastPage),
                'prev' => $currentPage > 1 ? self::urlForPage($request, $pageName, $currentPage - 1) : null,
                'next' => $currentPage < $lastPage ? self::urlForPage($request, $pageName, $currentPage + 1) : null,
            ],
            'meta' => [
                'current_page' => $currentPage,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
                'from' => $data === [] ? null : $from,
                'to' => $data === [] ? null : $to,
            ],
        ];
    }

    private static function urlForPage(Request $request, string $pageName, int $page): string
    {
        $query = $request->query();
        $query[$pageName] = $page;
        $queryString = http_build_query($query);

        return $request->url().($queryString !== '' ? '?'.$queryString : '');
    }
}

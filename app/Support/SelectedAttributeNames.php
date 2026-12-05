<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Attribute;

/** Resolves selected attribute IDs to display names for the receipt. */
final class SelectedAttributeNames
{
    /**
     * @param  array<mixed>  $ids
     * @return array<int, string>
     */
    public static function resolve(array $ids): array
    {
        return self::resolveMany([$ids])[0];
    }

    /**
     * Resolves several ID lists in one query, preserving each list's order and de-duplicating IDs.
     *
     * @param  array<string|int, array<mixed>>  $idLists
     * @return array<string|int, array<int, string>>
     */
    public static function resolveMany(array $idLists): array
    {
        $normalized = [];
        $allIds = [];

        foreach ($idLists as $key => $ids) {
            $list = [];

            foreach ($ids as $id) {
                if (! is_string($id)) {
                    continue;
                }

                $id = strtolower($id);
                $list[$id] = $id;
                $allIds[$id] = $id;
            }

            $normalized[$key] = $list;
        }

        $names = $allIds === []
            ? []
            : Attribute::query()
                ->withTrashed()
                ->whereIn('id', array_keys($allIds))
                ->pluck('name', 'id')
                ->all();

        $resolved = [];

        foreach ($normalized as $key => $ids) {
            $list = [];

            foreach ($ids as $id) {
                if (isset($names[$id])) {
                    $list[] = (string) $names[$id];
                }
            }

            $resolved[$key] = $list;
        }

        return $resolved;
    }
}

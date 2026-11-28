<?php

declare(strict_types=1);

namespace App\Support;

final class AttributeQuantities
{
    /**
     * Canonicalize the client-supplied count map to selected attributes only.
     *
     * @param  array<array-key, mixed>  $selectedIds
     * @return array<string, int>
     */
    public static function normalize(mixed $raw, array $selectedIds): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $allowed = [];

        foreach ($selectedIds as $id) {
            if (is_string($id) && $id !== '') {
                $allowed[strtolower($id)] = true;
            }
        }

        $quantities = [];

        foreach ($raw as $attributeId => $count) {
            if (! is_string($attributeId) || ! is_int($count) || $count < 1 || $count > 1000) {
                continue;
            }

            $key = strtolower($attributeId);

            if (isset($allowed[$key])) {
                $quantities[$key] = $count;
            }
        }

        return $quantities;
    }

    /**
     * @param  array<string, int>  $quantities
     */
    public static function countFor(string $attributeId, array $quantities): int
    {
        return $quantities[$attributeId] ?? 1;
    }
}

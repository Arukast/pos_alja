<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\User;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UpdateStockOpname
{
    /** @var list<string> */
    private const RELATIONS = [
        'branch',
        'createdBy',
        'finalizedBy',
        'items.material',
    ];

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(StockOpname $opname, array $data, User $actor): StockOpname
    {
        /** @var StockOpname $result */
        $result = DB::transaction(function () use ($opname, $data): StockOpname {
            $locked = StockOpname::query()->whereKey($opname->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages([
                    'status' => 'Stok opname tidak dapat diubah karena sudah difinalisasi atau dibatalkan.',
                ]);
            }

            if (array_key_exists('notes', $data)) {
                $locked->notes = is_string($data['notes']) ? $data['notes'] : null;
                $locked->save();
            }

            $existingItems = StockOpnameItem::query()
                ->where('stock_opname_id', $locked->id)
                ->lockForUpdate()
                ->get()
                ->keyBy('material_id');

            $submitted = is_array($data['items'] ?? null) ? $data['items'] : [];

            foreach ($submitted as $index => $row) {
                $materialId = is_string($row['material_id'] ?? null)
                    ? $row['material_id']
                    : '';
                $item = $materialId !== '' ? $existingItems->get($materialId) : null;

                if (! $item instanceof StockOpnameItem) {
                    throw ValidationException::withMessages([
                        "items.{$index}.material_id" => 'Bahan tidak terdaftar pada sesi stok opname ini.',
                    ]);
                }

                $physicalInput = $row['physical_quantity'] ?? null;

                if ($physicalInput === null || $physicalInput === '') {
                    $item->physical_quantity = null;
                    $item->variance_quantity = '0.00';
                    $item->variance_value = '0.00';
                } else {
                    $physical = Decimal::money($physicalInput);
                    $system = Decimal::money($item->system_quantity);
                    $varianceQuantity = round((float) $physical - (float) $system, 2);
                    $varianceQuantityString = Decimal::money($varianceQuantity);
                    $varianceValue = Decimal::multiply(
                        $varianceQuantityString,
                        Decimal::money($item->unit_cost),
                    );

                    $item->physical_quantity = $physical;
                    $item->variance_quantity = $varianceQuantityString;
                    $item->variance_value = $varianceValue;
                }

                $notes = is_string($row['notes'] ?? null) ? $row['notes'] : null;
                $item->notes = $notes;
                $item->save();
            }

            return $locked;
        });

        return StockOpname::query()
            ->with(self::RELATIONS)
            ->withCount('items')
            ->whereKey($result->id)
            ->firstOrFail();
    }
}

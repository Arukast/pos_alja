<?php

declare(strict_types=1);

namespace App\Modules\Production\Support;

use App\Models\Order;
use Illuminate\Validation\ValidationException;

final class ProductionEligibility
{
    public function assertInvoiceAllowsWrite(Order $order): void
    {
        $invoice = $order->invoice;

        if ($invoice === null || ! in_array((int) $invoice->status, [1, 2], true)) {
            throw ValidationException::withMessages([
                'invoice' => 'Pesanan belum memiliki DP atau pembayaran lunas.',
            ]);
        }
    }
}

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

        if ($invoice === null || ! $invoice->isPaymentClearedForProduction()) {
            throw ValidationException::withMessages([
                'invoice' => 'Pesanan belum memiliki DP atau pembayaran lunas.',
            ]);
        }
    }
}

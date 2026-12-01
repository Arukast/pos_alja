<?php

declare(strict_types=1);

namespace App\Support;

final class PaymentMethod
{
    /** @var list<string> */
    public const VALUES = ['Cash', 'Transfer', 'QRIS'];

    public const CASH = 'Cash';
}

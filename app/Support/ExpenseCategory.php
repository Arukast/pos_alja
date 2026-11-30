<?php

declare(strict_types=1);

namespace App\Support;

final class ExpenseCategory
{
    /** @var list<string> */
    public const VALUES = ['Petty Cash', 'Salary', 'Supplies', 'Maintenance', 'Utilities', 'Office', 'Other'];

    public const PETTY_CASH = 'Petty Cash';
}

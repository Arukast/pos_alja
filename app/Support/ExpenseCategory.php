<?php

declare(strict_types=1);

namespace App\Support;

final class ExpenseCategory
{
    /** @var list<string> */
    public const VALUES = ['Salary', 'Supplies', 'Maintenance', 'Utilities', 'Office', 'Rent', 'Transport', 'Marketing', 'Other'];

    public const DEFAULT = 'Office';
}

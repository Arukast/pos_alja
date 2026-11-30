<?php

declare(strict_types=1);

namespace Database\Seeders;

use InvalidArgumentException;

final class SeededRandom
{
    private static ?self $current = null;

    private int $draws = 0;

    public function __construct(private readonly int $seed)
    {
        // shortcut: shared mt state is replayed per instance on switch; safe because seeding is a CLI-only, single-threaded path.
        mt_srand($seed, MT_RAND_MT19937);
        self::$current = $this;
    }

    public function int(int $min, int $max): int
    {
        if ($min > $max) {
            throw new InvalidArgumentException('Minimum must not exceed maximum.');
        }

        if (self::$current !== $this) {
            mt_srand($this->seed, MT_RAND_MT19937);
            for ($i = 0; $i < $this->draws; $i++) {
                mt_rand();
            }
            self::$current = $this;
        }

        $this->draws++;

        return mt_rand($min, $max);
    }

    public function pick(array $values): mixed
    {
        if ($values === []) {
            throw new InvalidArgumentException('Cannot pick from an empty array.');
        }

        $values = array_values($values);

        return $values[$this->int(0, count($values) - 1)];
    }

    public function chance(int $percent): bool
    {
        if ($percent < 0 || $percent > 100) {
            throw new InvalidArgumentException('Percent must be between 0 and 100.');
        }

        return $this->int(1, 100) <= $percent;
    }

    public function weighted(array $weights): string
    {
        if ($weights === []) {
            throw new InvalidArgumentException('Cannot weight an empty array.');
        }

        $total = 0;
        foreach ($weights as $weight) {
            if ($weight < 0) {
                throw new InvalidArgumentException('Weights must not be negative.');
            }
            $total += $weight;
        }

        if ($total === 0) {
            throw new InvalidArgumentException('Total weight must be greater than zero.');
        }

        $roll = $this->int(1, $total);
        $cumulative = 0;
        $selected = array_key_last($weights);

        foreach ($weights as $value => $weight) {
            $cumulative += $weight;
            if ($cumulative >= $roll) {
                $selected = $value;
                break;
            }
        }

        return (string) $selected;
    }
}

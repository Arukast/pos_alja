<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Seeder entrypoint (design §5.1): exactly three modes — `minimal`, `qa`,
 * and `huge` — selected via the `SEED_MODE` environment variable. Without
 * a valid value, an interactive Artisan run asks which mode to run and a
 * non-interactive run falls back to `minimal`. Production is always a
 * no-op.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            if (isset($this->command)) {
                $this->command->warn('Seeding is disabled in production.');
            }

            return;
        }

        $type = env('SEED_MODE');
        $valid = ['minimal', 'qa', 'huge'];

        if (! is_string($type) || ! in_array($type, $valid, true)) {
            $type = 'minimal';

            if (isset($this->command)) {
                $type = $this->command->choice(
                    'Which seeder type would you like to run?',
                    [
                        'minimal' => 'Minimal (1 configured Jakarta branch, 5 role accounts, clean empty slate)',
                        'qa' => 'QA Scenario (deterministic compact full-feature percetakan dataset, 2 active + 1 inactive branch)',
                        'huge' => 'Full Realistic Demo (3 active branches with full catalog, ~40 unique staff, 30-day realistic percetakan history + all feature showcases)',
                    ],
                    'minimal'
                );
            }
        }

        if ($type === 'huge') {
            HugeDatasetSeeder::fromEnvironment()->run();
        } elseif ($type === 'qa') {
            $this->call(QaScenarioSeeder::class);
        } else {
            $this->call(MinimalUserSeeder::class);
        }
    }
}

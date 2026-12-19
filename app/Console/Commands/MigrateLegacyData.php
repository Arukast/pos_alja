<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class MigrateLegacyData extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'db:migrate-legacy';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Migrate historical data from the legacy MariaDB database to PostgreSQL';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->error('The legacy migration command (db:migrate-legacy) is disabled/superseded in the redesign as the database has fully transitioned to the new UUIDv7-based schema.');

        return 1;
    }
}

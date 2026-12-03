<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SeedDatabaseIfEmpty extends Command
{
    protected $signature = 'db:seed-if-empty';

    protected $description = 'Seed initial application data when the catalog is empty';

    public function handle(): int
    {
        if (DB::table('categories')->exists()) {
            $this->info('Initial data already exists; skipping seeders.');

            return self::SUCCESS;
        }

        return DB::transaction(function (): int {
            $exitCode = Artisan::call('db:seed', ['--force' => true]);
            $this->output->write(Artisan::output());

            if ($exitCode !== self::SUCCESS) {
                throw new RuntimeException('Initial database seeding failed.');
            }

            $this->info('Initial data seeded successfully.');

            return self::SUCCESS;
        });
    }
}

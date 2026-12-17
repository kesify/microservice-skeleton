<?php

namespace Kesify\MicroserviceSkeleton\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Redis;
use Kesify\MicroserviceSkeleton\Models\Organization;
use Kesify\MicroserviceSkeleton\Services\OrganizationService;

class SeedOrganization extends Command
{
    protected $signature = 'organization:seed
                            {--organizationId= : The ID of the organization to seed}
                            {--database= : The database name of the organization to seed}
                            {--class=Database\\Seeders\\OrganizationDatabaseSeeder : The seeder class to use}';

    protected $description = 'Seed database for a specific organization or database';

    public function handle(OrganizationService $organizationService): void
    {
        $organizationId = $this->option('organizationId');
        $databaseName = $this->option('database');
        $seederClass = $this->option('class');

        if ($databaseName) {
            $this->seedDatabase($databaseName, $organizationService, $seederClass);
        } else {
            $this->seedOrganizations($organizationId, $organizationService, $seederClass);
        }
    }

    protected function seedDatabase(string $databaseName, OrganizationService $organizationService, string $seederClass): void
    {
        try {
            $organizationService->setOrganizationDatabase($databaseName);
            Artisan::call('db:seed', [
                '--class' => $seederClass,
            ]);
            $this->info("Database seeding completed for Database: {$databaseName}.");
        } catch (\Throwable $e) {
            $this->error("Database seeding failed for Database: {$databaseName}. Error: {$e->getMessage()}");
        }
    }

    protected function seedOrganizations(?string $organizationId, OrganizationService $organizationService, string $seederClass): void
    {
        $query = Organization::query()
            ->with('databaseRecord:id,organization_id,db_name');

        if ($organizationId) {
            $query->where('id', $organizationId);
        }

        $organizations = $query->get();

        foreach ($organizations as $organization) {
            try {
                $database = $organization->database;
                if (!$database) {
                    $this->error("Seeding skipped for Organization ID: {$organization->id}. No database configured.");
                    continue;
                }

                $this->info('Seeding database for Organization ID: ' . $organization->id . ' Database: ' . $database);
                $organizationService->setOrganizationDatabase($database);
                Redis::setex('organization_seed_data', 3600, json_encode(['organization_id' => $organization->id]));
                Artisan::call('db:seed', [
                    '--class' => $seederClass,
                ]);
                $this->info("Database seeding completed for Organization ID: {$organization->id}.");
            } catch (\Throwable $e) {
                $this->error("Database seeding failed for Organization ID: {$organization->id}. Error: {$e->getMessage()}");
                continue;
            } finally {
                try {
                    Redis::del('organization_seed_data');
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        if ($organizations->isEmpty()) {
            $this->info('No matching organizations found for seeding.');
        }
    }
}

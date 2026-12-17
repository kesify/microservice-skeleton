<?php

namespace Kesify\MicroserviceSkeleton\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Kesify\MicroserviceSkeleton\Models\Organization;
use Kesify\MicroserviceSkeleton\Services\OrganizationService;

class RollbackOrganization extends Command
{
    protected $signature = 'organization:rollback
                        {--organizationId= : The ID of the organization to rollback}
                        {--database= : The database name of the organization to rollback}
                        {--batch= : The number of batches to rollback}';

    protected $description = 'Rollback migrations for a specific organization or database';

    public function handle(OrganizationService $organizationService): void
    {
        $organizationId = $this->option('organizationId');
        $databaseName = $this->option('database');
        $batch = $this->option('batch');

        if ($databaseName) {
            $this->rollbackDatabase($databaseName, $organizationService, $batch);
        } else {
            $this->rollbackOrganizations($organizationId, $organizationService, $batch);
        }
    }

    protected function rollbackDatabase($databaseName, OrganizationService $organizationService, $batch): void
    {
        try {
            $organizationService->setOrganizationDatabase($databaseName);
            $options = $this->buildOptions($batch);
            Artisan::call('migrate:rollback', $options);
            $this->info("Migration rollback completed for Database: {$databaseName}.");
        } catch (\Throwable $e) {
            $this->error("Migration rollback failed for Database: {$databaseName}. Check the logs for details.");
        }
    }

    protected function rollbackOrganizations($organizationId, OrganizationService $organizationService, $batch): void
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
                    $this->error("Rollback skipped for Organization ID: {$organization->id}. No database configured.");
                    continue;
                }

                $this->info('Rolling back migrations for Organization ID: ' . $organization->id . ' Database: ' . $database);
                $organizationService->setOrganizationDatabase($database);
                Artisan::call('migrate:rollback', $this->buildOptions($batch));
                $this->info("Migration rollback completed for Organization ID: {$organization->id}.");
            } catch (\Throwable $e) {
                $this->error("Migration rollback failed for Organization ID: {$organization->id}. Check the logs for details.");
                continue;
            }
        }

        if ($organizations->isEmpty()) {
            $this->info('No matching organizations found for rollback.');
        }
    }

    private function buildOptions($batch): array
    {
        $options = ['--path' => '/database/migrations/organization', '--database' => 'organization'];

        if (!is_null($batch)) {
            $options['--step'] = $batch;
        }

        return $options;
    }
}

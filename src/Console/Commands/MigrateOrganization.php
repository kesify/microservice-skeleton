<?php

namespace Kesify\MicroserviceSkeleton\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Kesify\MicroserviceSkeleton\Models\Organization;
use Kesify\MicroserviceSkeleton\Services\OrganizationService;

class MigrateOrganization extends Command
{
    protected $signature = 'organization:migrate
                        {--organizationId= : The ID of the organization to migrate}
                        {--database= : The database name of the organization to migrate}
                        {--rollback : Rollback the last migration for the organization}
                        {--with-output : Show output of migration command}';

    protected $description = 'Run or rollback migrations for specific organizations or all organizations if no options are provided.';

    public function handle(OrganizationService $organizationService): void
    {
        $organizationId = $this->option('organizationId');
        $databaseName = $this->option('database');
        $isRollback = (bool) $this->option('rollback');
        $showOutput = (bool) $this->option('with-output');

        if ($databaseName) {
            $this->processDatabase($databaseName, $organizationService, $isRollback, $showOutput);
        } else {
            $this->processOrganizations($organizationId, $organizationService, $isRollback, $showOutput);
        }
    }

    private function processDatabase(string $databaseName, OrganizationService $organizationService, bool $isRollback, bool $showOutput): void
    {
        try {
            $organizationService->setOrganizationDatabase($databaseName);
            $this->runMigrationCommand($databaseName, $isRollback, null, $showOutput);
        } catch (\Throwable $e) {
            $this->error("Operation failed for Database: {$databaseName}. Error: " . $e->getMessage());
        }
    }

    private function processOrganizations(?string $organizationId, OrganizationService $organizationService, bool $isRollback, bool $showOutput): void
    {
        $query = Organization::query()
            ->with('databaseRecord:id,organization_id,db_name');

        if ($organizationId) {
            $query->where('id', $organizationId);
        }

        $organizations = $query->get();

        if ($organizations->isEmpty()) {
            $this->info('No matching organizations found for the operation.');
            return;
        }

        foreach ($organizations as $organization) {
            try {
                $database = $organization->database;
                if (!$database) {
                    $this->error("Operation skipped for Organization ID: {$organization->id}. No database configured.");
                    continue;
                }

                $organizationService->setOrganizationDatabase($database);
                $this->runMigrationCommand($database, $isRollback, $organization->id, $showOutput);
            } catch (\Throwable $e) {
                $this->error("Operation failed for Organization ID: {$organization->id}. Error: " . $e->getMessage());
            }
        }
    }

    private function runMigrationCommand(string $databaseName, bool $isRollback, ?string $organizationId = null, bool $showOutput = false): void
    {
        $operation = $isRollback ? 'migrate:rollback' : 'migrate';
        $path = '/database/migrations/organization';

        Artisan::call($operation, [
            '--path' => $path,
            '--database' => 'organization',
        ]);
        $output = Artisan::output();

        if ($showOutput) {
            $this->line("Artisan Output:\n" . $output);
        }

        $message = $isRollback ? 'Rollback completed' : 'Migration completed';

        if ($organizationId) {
            $this->info("{$message} for Organization ID: {$organizationId} (Database: {$databaseName}).");
        } else {
            $this->info("{$message} for Database: {$databaseName}.");
        }

        Log::info("Output for {$databaseName}:\n" . $output);
    }
}

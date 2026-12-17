<?php

namespace Kesify\MicroserviceSkeleton\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Kesify\MicroserviceSkeleton\Services\OrganizationService;

class RunMicroserviceInstallMigrations implements ShouldQueue, ShouldBeUnique
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 30;

    public int $timeout = 300;

    public function __construct(public string $organizationId)
    {
    }

    public static function dispatch(...$arguments): mixed
    {
        return app(BusDispatcher::class)->dispatch(new static(...$arguments));
    }

    public function uniqueId(): string
    {
        return 'microservice-install:' . $this->organizationId;
    }

    public function handle(OrganizationService $organizationService): void
    {
        Artisan::call('migrate', ['--force' => true]);

        $organization = $organizationService->getOrganization($this->organizationId);

        if (!$organization || !$organization->database) {
            throw new \RuntimeException(
                "Organization database not configured for organization {$this->organizationId}"
            );
        }

        $organizationService->setOrganizationDatabase($organization->database);

        Artisan::call('migrate', [
            '--database' => 'organization',
            '--path' => 'database/migrations/organization',
            '--force' => true,
        ]);
    }
}

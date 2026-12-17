<?php

namespace Kesify\MicroserviceSkeleton;

use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use Kesify\MicroserviceSkeleton\Http\Middleware\JsonResponse;
use Kesify\MicroserviceSkeleton\Http\Middleware\LanguageMiddleware;
use Kesify\MicroserviceSkeleton\Http\Middleware\ResolveOrganization;
use Kesify\MicroserviceSkeleton\Http\Middleware\VerifyGatewaySignature;
use Kesify\MicroserviceSkeleton\Models\Organization;
use Kesify\MicroserviceSkeleton\Models\OrganizationUser;
use Kesify\MicroserviceSkeleton\Providers\ContextServiceProvider;
use Kesify\MicroserviceSkeleton\Services\FileStorageService;
use Kesify\MicroserviceSkeleton\Services\KeyService;
use Kesify\MicroserviceSkeleton\Services\NumberRangesService;
use Kesify\MicroserviceSkeleton\Services\OrganizationService;

class MicroserviceSkeletonServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->bindServices();
        $this->registerCommands();
        $this->mergeConfig();
        $this->app->register(ContextServiceProvider::class);
    }

    /**
     * Bootstrap any application services.
     *
     * @throws BindingResolutionException
     */
    public function boot(): void
    {
        $this->publishAssets();
        $this->addDatabaseConnection();
        $this->addFilesystemDisks();
        $this->registerMiddleware();
    }

    /**
     * Bind services into the container.
     */
    protected function bindServices(): void
    {
        $this->app->bind('Organization', Organization::class);
        $this->app->bind('OrganizationUser', OrganizationUser::class);

        $this->app->singleton(OrganizationService::class);
        $this->app->alias(OrganizationService::class, 'OrganizationService');

        $this->app->singleton(FileStorageService::class);
        $this->app->alias(FileStorageService::class, 'FileStorageService');

        $this->app->singleton(KeyService::class);
        $this->app->alias(KeyService::class, 'KeyService');

        $this->app->singleton(NumberRangesService::class);
        $this->app->alias(NumberRangesService::class, 'NumberRangesService');
    }

    /**
     * Register artisan commands.
     */
    protected function registerCommands(): void
    {
        $this->commands([
            \Kesify\MicroserviceSkeleton\Console\Commands\AddEnvVariables::class,
            \Kesify\MicroserviceSkeleton\Console\Commands\MigrateOrganization::class,
            \Kesify\MicroserviceSkeleton\Console\Commands\RollbackOrganization::class,
            \Kesify\MicroserviceSkeleton\Console\Commands\SeedOrganization::class,
        ]);
    }

    /**
     * Merge package configuration files.
     */
    protected function mergeConfig(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/Config/microservice.php', 'microservice');
        $this->mergeConfigFrom(__DIR__ . '/Config/filestorage.php', 'filestorage');
        $this->mergeConfigFrom(__DIR__ . '/Config/gateway.php', 'gateway');
    }

    /**
     * Publish configuration files and routes.
     */
    protected function publishAssets(): void
    {
        $timestamp = date('Y_m_d_His');

        $this->publishes([
            __DIR__ . '/Config/microservice.php' => $this->app->configPath('microservice.php'),
            __DIR__ . '/Config/filestorage.php' => $this->app->configPath('filestorage.php'),
            __DIR__ . '/Config/gateway.php' => $this->app->configPath('gateway.php'),
            __DIR__ . '/routes/api.php' => $this->app->basePath('routes/api.php'),
            __DIR__ . '/.env.microservice-example' => $this->app->basePath('.env.microservice-example'),
            __DIR__ . '/migrations/add_microservice.php' => $this->app->databasePath("migrations/{$timestamp}_add_microservice.php"),
            __DIR__ . '/migrations/add_module.php' => $this->app->databasePath("migrations/{$timestamp}_add_module.php"),
            __DIR__ . '/lang' => $this->app->basePath('resources/lang'),
        ], 'microservice-skeleton');
    }

    /**
     * Add custom database connections.
     */
    protected function addDatabaseConnection(): void
    {
        $main = Config::get('microservice.database.connections.main');
        $organization = Config::get('microservice.database.connections.organization');

        if ($main && !Config::get('database.connections.main')) {
            Config::set('database.connections.main', $main);
        }

        if ($organization && !Config::get('database.connections.organization')) {
            Config::set('database.connections.organization', $organization);
        }
    }

    /**
     * Add custom filesystem disks.
     */
    protected function addFilesystemDisks(): void
    {
        $private = Config::get('microservice.filesystems.disks.s3-private');
        $public = Config::get('microservice.filesystems.disks.s3-public');

        if ($private && !Config::get('filesystems.disks.s3-private')) {
            Config::set('filesystems.disks.s3-private', $private);
        }

        if ($public && !Config::get('filesystems.disks.s3-public')) {
            Config::set('filesystems.disks.s3-public', $public);
        }
    }

    /**
     * Register middleware for the package.
     *
     * @throws BindingResolutionException
     */
    protected function registerMiddleware(): void
    {
        $router = $this->app->make(Router::class);

        $router->aliasMiddleware('ResolveOrganization', ResolveOrganization::class);
        $router->aliasMiddleware('LanguageMiddleware', LanguageMiddleware::class);
        $router->aliasMiddleware('JsonResponse', JsonResponse::class);
        $router->aliasMiddleware('VerifyGatewaySignature', VerifyGatewaySignature::class);
    }
}

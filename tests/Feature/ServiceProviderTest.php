<?php

use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Config;
use Kesify\MicroserviceSkeleton\Console\Commands\AddEnvVariables;
use Kesify\MicroserviceSkeleton\Console\Commands\MigrateOrganization;
use Kesify\MicroserviceSkeleton\Console\Commands\RollbackOrganization;
use Kesify\MicroserviceSkeleton\Console\Commands\SeedOrganization;
use Kesify\MicroserviceSkeleton\Http\Controllers\MicroserviceController;
use Kesify\MicroserviceSkeleton\Http\Middleware\JsonResponse;
use Kesify\MicroserviceSkeleton\Http\Middleware\LanguageMiddleware;
use Kesify\MicroserviceSkeleton\Http\Middleware\ResolveOrganization;
use Kesify\MicroserviceSkeleton\Http\Middleware\VerifyGatewaySignature;
use Kesify\MicroserviceSkeleton\Services\FileStorageService;
use Kesify\MicroserviceSkeleton\Services\KeyService;
use Kesify\MicroserviceSkeleton\Services\NumberRangesService;
use Kesify\MicroserviceSkeleton\Services\OrganizationService;
use Kesify\MicroserviceSkeleton\Support\CurrentOrganization;

it('merges package configuration', function () {
    expect(Config::get('gateway.headers.org_id'))->toBe('X-Org-Id');
    expect(Config::get('gateway.skew'))->toBe(60);
    expect(Config::get('filestorage.type.default.name'))->toBe('default');
    expect(Config::get('microservice.database.connections.main'))->toBeArray();
});

it('registers services, aliases and scoped context', function () {
    expect(app(OrganizationService::class))->toBe(app('OrganizationService'));
    expect(app(FileStorageService::class))->toBe(app('FileStorageService'));
    expect(app(KeyService::class))->toBe(app('KeyService'));
    expect(app(NumberRangesService::class))->toBe(app('NumberRangesService'));

    expect(app(CurrentOrganization::class))->toBeInstanceOf(CurrentOrganization::class);
});

it('registers middleware aliases', function () {
    $router = app(Router::class);

    expect($router->getMiddleware()['ResolveOrganization'])->toBe(ResolveOrganization::class);
    expect($router->getMiddleware()['LanguageMiddleware'])->toBe(LanguageMiddleware::class);
    expect($router->getMiddleware()['JsonResponse'])->toBe(JsonResponse::class);
    expect($router->getMiddleware()['VerifyGatewaySignature'])->toBe(VerifyGatewaySignature::class);
});

it('registers package artisan commands', function () {
    $commands = array_keys(app(\Illuminate\Contracts\Console\Kernel::class)->all());

    expect($commands)->toContain('ms:add-env');
    expect($commands)->toContain('organization:migrate');
    expect($commands)->toContain('organization:rollback');
    expect($commands)->toContain('organization:seed');
});

it('registers install command signature constants', function () {
    expect((new AddEnvVariables())->getName())->toBe('ms:add-env');
    expect((new MigrateOrganization())->getName())->toBe('organization:migrate');
    expect((new RollbackOrganization())->getName())->toBe('organization:rollback');
    expect((new SeedOrganization())->getName())->toBe('organization:seed');
    expect(MicroserviceController::class)->toBeString();
});

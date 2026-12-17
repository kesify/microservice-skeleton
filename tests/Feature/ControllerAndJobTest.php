<?php

use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Route;
use Kesify\MicroserviceSkeleton\Http\Controllers\MicroserviceController;
use Kesify\MicroserviceSkeleton\Jobs\RunMicroserviceInstallMigrations;
use Kesify\MicroserviceSkeleton\Models\Organization;
use Kesify\MicroserviceSkeleton\Models\OrganizationDatabase;
use Kesify\MicroserviceSkeleton\Services\OrganizationService;
use Kesify\MicroserviceSkeleton\Support\GatewaySigner;

describe('MicroserviceController install', function () {
    it('queues the install migrations and returns 202', function () {
        Bus::fake();

        $request = Request::create('/api/install', 'POST', ['organization_id' => 'org-1']);
        $response = (new MicroserviceController())->install($request);

        expect($response->getStatusCode())->toBe(202);
        expect($response->getData(true))->toMatchArray([
            'message' => 'Microservice installation queued',
            'result' => true,
        ]);
        Bus::assertDispatched(
            RunMicroserviceInstallMigrations::class,
            fn (RunMicroserviceInstallMigrations $job) => $job->organizationId === 'org-1'
        );
    });

    it('falls back to request attributes for the organization id', function (string $attribute) {
        Bus::fake();

        $request = Request::create('/api/install', 'POST');
        $request->attributes->set($attribute, 'org-attr');

        $response = (new MicroserviceController())->install($request);

        expect($response->getStatusCode())->toBe(202);
        Bus::assertDispatched(
            RunMicroserviceInstallMigrations::class,
            fn (RunMicroserviceInstallMigrations $job) => $job->organizationId === 'org-attr'
        );
    })->with(['organization_id', 'ctx_org_id']);

    it('returns a failed response when no organization id is given', function () {
        Bus::fake();

        $response = (new MicroserviceController())->install(Request::create('/api/install', 'POST'));

        expect($response->getStatusCode())->toBe(200);
        expect($response->getData(true)['result'])->toBeFalse();
        expect($response->getData(true)['message'])->toBe('Microservice installation failed');
        Bus::assertNotDispatched(RunMicroserviceInstallMigrations::class);
    });

    it('returns 500 with error code when queueing fails', function () {
        $mock = Mockery::mock(BusDispatcher::class);
        $mock->shouldReceive('dispatch')->andThrow(new RuntimeException('queue down'));
        $this->app->instance(BusDispatcher::class, $mock);

        $request = Request::create('/api/install', 'POST', ['organization_id' => 'org-1']);
        $response = (new MicroserviceController())->install($request);

        expect($response->getStatusCode())->toBe(500);
        expect($response->getData(true)['error_code'])->toBe('MS-INSTALL-0');
        expect($response->getData(true)['result'])->toBeFalse();
    });

    it('exposes the signed install route', function () {
        Bus::fake();

        Route::middleware(['VerifyGatewaySignature'])->post('/api/secure-install', [MicroserviceController::class, 'install']);

        $ts = (string) time();
        $body = json_encode(['organization_id' => 'org-1']);
        $payload = GatewaySigner::canonical([
            'method' => 'POST',
            'org_id' => 'org-1',
            'path' => 'api/secure-install',
            'scopes' => '',
            'timestamp' => $ts,
            'token_id' => '',
            'user_id' => '',
            'body_sha256' => hash('sha256', $body),
        ]);

        $response = $this->withHeaders([
            'X-Org-Id' => 'org-1',
            'X-Timestamp' => $ts,
            'X-Body-SHA256' => hash('sha256', $body),
            'X-Signature' => GatewaySigner::sign($payload, 'test-gateway-secret'),
        ])->postJson('/api/secure-install', ['organization_id' => 'org-1']);

        $response->assertStatus(202);
        Bus::assertDispatched(RunMicroserviceInstallMigrations::class);
    });
});

describe('RunMicroserviceInstallMigrations job', function () {
    beforeEach(function () {
        Organization::fromMeta(['id' => 'org-1', 'name' => 'Org One', 'database' => 'tenant_db'])->setConnection('main')->save();
        OrganizationDatabase::on('main')->create([
            'id' => 'db-1',
            'organization_id' => 'org-1',
            'db_name' => 'tenant_db',
        ]);
    });

    it('uses a deterministic unique id', function () {
        $job = new RunMicroserviceInstallMigrations('org-1');

        expect($job->uniqueId())->toBe('microservice-install:org-1');
        expect($job->tries)->toBe(3);
        expect($job->backoff)->toBe(30);
        expect($job->timeout)->toBe(300);
    });

    it('runs main and organization migrations for an existing organization', function () {
        $artisan = Mockery::mock(\Illuminate\Contracts\Console\Kernel::class);
        $artisan->shouldReceive('call')->once()->with('migrate', ['--force' => true])->andReturn(0);
        $artisan->shouldReceive('call')->once()->with('migrate', [
            '--database' => 'organization',
            '--path' => 'database/migrations/organization',
            '--force' => true,
        ])->andReturn(0);
        Artisan::swap($artisan);

        $service = Mockery::mock(OrganizationService::class);
        $org = Organization::fromMeta(['id' => 'org-1', 'name' => 'Org One', 'database' => 'tenant_db']);
        $service->shouldReceive('getOrganization')->once()->with('org-1')->andReturn($org);
        $service->shouldReceive('setOrganizationDatabase')->once()->with('tenant_db')->andReturnTrue();

        (new RunMicroserviceInstallMigrations('org-1'))->handle($service);
    });

    it('throws when the organization has no database configured', function () {
        $artisan = Mockery::mock(\Illuminate\Contracts\Console\Kernel::class);
        $artisan->shouldReceive('call')->once()->with('migrate', ['--force' => true])->andReturn(0);
        Artisan::swap($artisan);

        $service = Mockery::mock(OrganizationService::class);
        $service->shouldReceive('getOrganization')->once()->with('missing')->andReturnNull();

        expect(fn () => (new RunMicroserviceInstallMigrations('missing'))->handle($service))
            ->toThrow(RuntimeException::class, 'Organization database not configured');
    });
});

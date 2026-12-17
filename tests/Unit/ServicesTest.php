<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Kesify\MicroserviceSkeleton\Models\NumberRange;
use Kesify\MicroserviceSkeleton\Models\Organization;
use Kesify\MicroserviceSkeleton\Models\OrganizationDatabase;
use Kesify\MicroserviceSkeleton\Models\OrganizationUser;
use Kesify\MicroserviceSkeleton\Services\KeyService;
use Kesify\MicroserviceSkeleton\Services\NumberRangesService;
use Kesify\MicroserviceSkeleton\Services\OrganizationService;

describe('KeyService', function () {
    it('creates alphanumeric codes of the requested length', function () {
        $service = new KeyService();

        expect($service->createAlphanumericCode(6))->toMatch('/^\d{6}$/');
        expect($service->createAlphanumericCode(0))->toBe('');
        expect($service->createAlphanumericCode(-5))->toBe('');
    });

    it('creates tokens and names with the requested length', function () {
        $service = new KeyService();

        expect($service->createToken(24))->toHaveLength(24);
        expect($service->createTokenWithoutSpecialCharacters(16))->toHaveLength(16);
        expect($service->generateName(32))->toHaveLength(32);
        expect($service->generateName(0))->toBe('');
    });
});

describe('NumberRangesService', function () {
    it('returns the next formatted number and increments the range', function () {
        $range = NumberRange::on('organization')->create([
            'name' => 'invoice',
            'number' => 10,
            'offset' => 5,
            'prefix' => 'INV-',
            'suffix' => '-END',
        ]);

        $service = new NumberRangesService();

        expect($service->getNextNumber('invoice'))->toBe('INV-15-END');
        expect($service->getNextNumber('invoice'))->toBe('INV-16-END');
        expect($range->fresh()->number)->toBe(12);
    });

    it('returns null when the range does not exist', function () {
        expect((new NumberRangesService())->getNextNumber('missing'))->toBeNull();
    });
});

describe('OrganizationService', function () {
    beforeEach(function () {
        $this->org = Organization::fromMeta(['id' => 'org-1', 'name' => 'Org One', 'database' => 'org_one_db'])->setConnection('main');
        $this->org->save();
        OrganizationDatabase::on('main')->create([
            'id' => 'db-1',
            'organization_id' => 'org-1',
            'db_name' => 'org_one_db',
        ]);
    });

    it('finds an organization by id including its database record', function () {
        $org = (new OrganizationService())->getOrganization('org-1');

        expect($org)->not->toBeNull();
        expect($org->id)->toBe('org-1');
        expect($org->databaseRecord->db_name)->toBe('org_one_db');
        expect($org->database)->toBe('org_one_db');
    });

    it('returns null for unknown organization ids', function () {
        expect((new OrganizationService())->getOrganization('missing'))->toBeNull();
    });

    it('reads the organization id from the container when none is passed', function () {
        app()->instance('organization', Organization::fromMeta(['id' => 'org-1', 'name' => 'Org One', 'database' => 'org_one_db']));

        $org = (new OrganizationService())->getOrganization();

        expect($org)->not->toBeNull();
        expect($org->id)->toBe('org-1');
    });

    it('switches the organization database connection and purges it', function () {
        $service = new OrganizationService();

        expect($service->setOrganizationDatabase('tenant_db'))->toBeTrue();
        expect(Config::get('database.connections.organization.database'))->toBe('tenant_db');
        expect($service->setOrganizationDatabase(''))->toBeNull();
    });

    it('resolves and caches organization metadata', function () {
        $service = new OrganizationService();

        $meta = $service->resolveOrganizationMeta('org-1');

        expect($meta)->toBe([
            'id' => 'org-1',
            'name' => 'Org One',
            'database' => 'org_one_db',
        ]);
        expect(Cache::has('org:meta:org-1'))->toBeTrue();
        expect($service->resolveOrganizationMeta('missing'))->toBeNull();
    });

    it('returns null metadata when the organization has no database', function () {
        Organization::fromMeta(['id' => 'org-2', 'name' => 'No DB', 'database' => ''])->setConnection('main')->save();

        expect((new OrganizationService())->resolveOrganizationMeta('org-2'))->toBeNull();
    });

    it('migrates and seeds an organization database via artisan', function () {
        $artisan = Mockery::mock(\Illuminate\Contracts\Console\Kernel::class);
        $artisan->shouldReceive('call')->once()->with('migrate', [
            '--path' => '/database/migrations/organization',
            '--database' => 'organization',
        ])->andReturn(0);
        Artisan::swap($artisan);

        $service = new OrganizationService();

        expect($service->migrateOrganizationByDatabase('tenant_db'))->toBe(0);
        expect($service->migrateOrganizationByDatabase(''))->toBeNull();
        expect($service->migrateOrganizationByOrganizationId(''))->toBeNull();
    });

    it('returns null when migrating an unknown organization id', function () {
        expect((new OrganizationService())->migrateOrganizationByOrganizationId('missing'))->toBeNull();
    });

    it('switches organization context in redis for a valid membership', function () {
        OrganizationUser::on('main')->create([
            'id' => 'ou-1',
            'organization_id' => 'org-1',
            'user_id' => 'user-1',
            'active' => true,
        ]);

        Config::set('session.token', 'plain-token');
        $key = 'at:' . hash('sha256', 'plain-token');

        Redis::shouldReceive('get')->once()->with($key)->andReturn(json_encode(['user_id' => 'user-1']));
        Redis::shouldReceive('ttl')->once()->with($key)->andReturn(120);
        Redis::shouldReceive('setex')->once()->with($key, 120, json_encode([
            'organization_id' => 'org-1',
            'user_id' => 'user-1',
        ]))->andReturn(true);

        $result = (new OrganizationService())->switchOrganization('org-1');

        expect($result['organization']->id)->toBe('org-1');
        expect($result['ttl'])->toBe(120);
    });

    it('uses a default ttl when redis returns no expiry', function () {
        OrganizationUser::on('main')->create([
            'id' => 'ou-2',
            'organization_id' => 'org-1',
            'user_id' => 'user-1',
            'active' => true,
        ]);

        Config::set('session.token', 'plain-token');
        $key = 'at:' . hash('sha256', 'plain-token');

        Redis::shouldReceive('get')->once()->with($key)->andReturn(json_encode(['user_id' => 'user-1']));
        Redis::shouldReceive('ttl')->once()->with($key)->andReturn(-1);
        Redis::shouldReceive('setex')->once()->with($key, 3600, json_encode([
            'organization_id' => 'org-1',
            'user_id' => 'user-1',
        ]))->andReturn(true);

        $result = (new OrganizationService())->switchOrganization('org-1');

        expect($result['ttl'])->toBe(3600);
    });

    it('returns null when switching without token, organization or membership', function () {
        $service = new OrganizationService();

        Config::set('session.token', null);
        expect($service->switchOrganization('org-1'))->toBeNull();

        Config::set('session.token', 'plain-token');
        expect($service->switchOrganization('missing'))->toBeNull();

        Redis::shouldReceive('get')->once()->andReturn(json_encode(['user_id' => 'stranger']));
        expect($service->switchOrganization('org-1'))->toBeNull();
    });
});

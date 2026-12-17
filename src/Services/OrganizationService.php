<?php

namespace Kesify\MicroserviceSkeleton\Services;

use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Kesify\MicroserviceSkeleton\Models\Organization;
use Kesify\MicroserviceSkeleton\Models\OrganizationUser;
use Kesify\MicroserviceSkeleton\Support\AccessToken;

class OrganizationService
{
    public function getOrganization(?string $organizationId = null): ?Organization
    {
        $id = $organizationId ?? (App::has('organization') ? App::get('organization')->id : null);

        if (!$id) {
            return null;
        }

        return Organization::query()
            ->with('databaseRecord:id,organization_id,db_name')
            ->find($id);
    }

    public function setOrganizationDatabase(string $db): ?true
    {
        if ($db) {
            Config::set('database.connections.organization.database', $db);
            DB::purge('organization');

            return true;
        }

        return null;
    }

    public function migrateAllOrganizations(): void
    {
        foreach ($this->organizationDatabases() as $organization) {
            $this->migrateOrganizationByDatabase($organization->database);
        }
    }

    public function seedAllOrganizations(): void
    {
        foreach ($this->organizationDatabases() as $organization) {
            $this->seedOrganizationByDatabase($organization->database);
        }
    }

    /**
     * Iterate organizations lazily with the database relation eager loaded.
     */
    private function organizationDatabases(): \Generator
    {
        $organizations = Organization::query()
            ->with('databaseRecord:id,organization_id,db_name')
            ->select(['id'])
            ->cursor();

        foreach ($organizations as $organization) {
            if ($organization->database) {
                yield $organization;
            }
        }
    }

    public function migrateOrganizationByOrganizationId(string $organizationId): ?int
    {
        if ($organizationId) {
            $organization = $this->getOrganization($organizationId);
            if (!$organization || !$organization->database) {
                return null;
            }

            return $this->migrateOrganizationByDatabase($organization->database);
        }

        return null;
    }

    public function migrateOrganizationByDatabase(string $database): ?int
    {
        if ($database) {
            $this->setOrganizationDatabase($database);

            return Artisan::call('migrate', [
                '--path' => '/database/migrations/organization',
                '--database' => 'organization',
            ]);
        }

        return null;
    }

    public function seedOrganizationByOrganizationId(string $organizationId): ?int
    {
        if ($organizationId && class_exists('Database\Seeders\OrganizationDatabaseSeeder')) {
            $organization = $this->getOrganization($organizationId);
            if (!$organization || !$organization->database) {
                return null;
            }

            return $this->seedOrganizationByDatabase($organization->database);
        }

        return null;
    }

    public function seedOrganizationByDatabase(string $database): ?int
    {
        if ($database && class_exists('Database\Seeders\OrganizationDatabaseSeeder')) {
            $this->setOrganizationDatabase($database);

            return Artisan::call('db:seed', [
                '--class' => 'Database\Seeders\OrganizationDatabaseSeeder',
            ]);
        }

        return null;
    }

    public function switchOrganization(string $organizationId): ?array
    {
        $token = Config::get('session.token');
        $organization = $this->getOrganization($organizationId);

        if (!$token || !$organization) {
            return null;
        }

        $key = 'at:' . AccessToken::hash($token);
        $raw = Redis::get($key);
        $ctx = $raw ? (json_decode($raw, true) ?: []) : [];

        $organizationUser = OrganizationUser::where([
            'organization_id' => $organizationId,
            'user_id' => $ctx['user_id'] ?? null,
        ])->first();

        if (!$organizationUser) {
            return null;
        }

        $ttl = (int) Redis::ttl($key);
        if ($ttl <= 0) {
            $ttl = 3600;
        }

        $payload = [
            'organization_id' => $organization->id,
            'user_id' => $organizationUser->user_id,
        ];

        Redis::setex($key, $ttl, json_encode($payload));

        return [
            'organization' => $organization,
            'ttl' => $ttl,
        ];
    }

    public function resolveOrganizationMeta(string $organizationId): ?array
    {
        $meta = Cache::remember("org:meta:{$organizationId}", 300, function () use ($organizationId) {
            $org = Organization::query()
                ->select(['id', 'name'])
                ->with(['databaseRecord:id,organization_id,db_name'])
                ->whereKey($organizationId)
                ->first();

            if (!$org) {
                return false;
            }

            $dbName = $org->databaseRecord?->db_name ?? $org->getRawOriginal('database');

            if (!$dbName) {
                return false;
            }

            return [
                'id' => (string) $org->id,
                'name' => (string) $org->name,
                'database' => (string) $dbName,
            ];
        });

        return $meta === false ? null : $meta;
    }
}

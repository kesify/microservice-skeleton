<?php

namespace Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kesify\MicroserviceSkeleton\MicroserviceSkeletonServiceProvider;
use Orchestra\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function getPackageProviders($app): array
    {
        return [MicroserviceSkeletonServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'main');

        foreach (['main', 'organization'] as $connection) {
            $app['config']->set("database.connections.{$connection}", [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ]);
        }

        $app['config']->set('gateway.hmac_secret', 'test-gateway-secret');
        $app['config']->set('gateway.skew', 60);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('filesystems.disks.s3', [
            'driver' => 'local',
            'root' => storage_path('framework/testing/disks/s3'),
        ]);

        $app['config']->set('permission.models.permission', \Spatie\Permission\Models\Permission::class);
        $app['config']->set('permission.models.role', \Spatie\Permission\Models\Role::class);
        $app['config']->set('permission.column_names.team_foreign_key', 'team_id');
        $app['config']->set('permission.cache.key', 'spatie.permission.cache');
        $app['config']->set('permission.cache.expiration_time', 24 * 60 * 60);
        $app['config']->set('permission.cache.store', 'default');
        $app['config']->set('permission.teams', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();
    }

    protected function createSchema(): void
    {
        Schema::connection('main')->create('organizations', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('name');
            $table->string('database')->nullable();
            $table->timestamps();
        });

        Schema::connection('main')->create('organization_database', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('organization_id');
            $table->string('db_name');
            $table->timestamps();
        });

        Schema::connection('main')->create('organization_users', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('organization_id');
            $table->string('user_id');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::connection('main')->create('microservices', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('name');
            $table->string('host');
            $table->string('path');
            $table->boolean('ssl')->default(false);
            $table->integer('port')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::connection('main')->create('modules', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('key');
            $table->string('label');
            $table->string('description')->nullable();
            $table->json('metadata')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::connection('main')->create('organization_modules', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('organization_id');
            $table->string('module_id');
            $table->string('status')->default('active');
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('deactivated_at')->nullable();
            $table->timestamps();
        });

        foreach (['main', 'organization'] as $connection) {
            Schema::connection($connection)->create('file_storages', function (Blueprint $table) {
                $table->string('id')->primary();
                $table->string('user_id')->nullable();
                $table->string('filename')->nullable();
                $table->string('generated_filename')->nullable();
                $table->string('extension')->nullable();
                $table->unsignedBigInteger('size')->nullable();
                $table->boolean('active')->default(true);
                $table->boolean('deleted')->default(false);
                $table->string('disk')->nullable();
                $table->string('path')->nullable();
                $table->string('configuration')->nullable();
                $table->timestamps();
            });
        }

        Schema::connection('organization')->create('number_ranges', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->integer('number')->default(0);
            $table->integer('offset')->default(0);
            $table->string('prefix')->nullable();
            $table->string('suffix')->nullable();
            $table->timestamps();
        });
    }
}

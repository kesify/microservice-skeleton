<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Kesify\MicroserviceSkeleton\Enums\ModuleStatus;
use Kesify\MicroserviceSkeleton\Enums\OrganizationModuleStatus;
use Kesify\MicroserviceSkeleton\Models\FileStorage;
use Kesify\MicroserviceSkeleton\Models\Module;
use Kesify\MicroserviceSkeleton\Models\NumberRange;
use Kesify\MicroserviceSkeleton\Models\Organization;
use Kesify\MicroserviceSkeleton\Models\OrganizationModule;

afterEach(function () {
    Carbon::setTestNow();
});

it('exposes module enum values', function () {
    expect(ModuleStatus::ACTIVE->value)->toBe('active');
    expect(ModuleStatus::INACTIVE->value)->toBe('inactive');

    expect(OrganizationModuleStatus::ACTIVE->value)->toBe('active');
    expect(OrganizationModuleStatus::INACTIVE->value)->toBe('inactive');
    expect(OrganizationModuleStatus::DELETED->value)->toBe('deleted');
    expect(OrganizationModuleStatus::BLOCKED->value)->toBe('blocked');
});

it('builds a lightweight organization from cached metadata', function () {
    $org = Organization::fromMeta(['id' => 'org-1', 'name' => 'Org', 'database' => 'tenant_db']);

    expect($org->id)->toBe('org-1');
    expect($org->name)->toBe('Org');
    expect($org->database)->toBe('tenant_db');
});

it('generates uuid primary keys via the UUID trait', function () {
    $module = Module::on('main')->create([
        'key' => 'prayer-times',
        'label' => 'Prayer Times',
        'status' => ModuleStatus::ACTIVE,
    ]);

    expect(Str::isUuid($module->id))->toBeTrue();
    expect($module->getIncrementing())->toBeFalse();
    expect($module->getKeyType())->toBe('string');
    expect($module->status)->toBe(ModuleStatus::ACTIVE);
    expect(Module::on('main')->find($module->id))->not->toBeNull();
});

it('casts organization module status and timestamps', function () {
    $module = Module::on('main')->create([
        'key' => 'vehicle-rental',
        'label' => 'Vehicle Rental',
        'status' => ModuleStatus::ACTIVE,
    ]);

    $orgModule = OrganizationModule::on('main')->create([
        'organization_id' => 'org-1',
        'module_id' => $module->id,
        'status' => OrganizationModuleStatus::BLOCKED,
        'activated_at' => now(),
    ]);

    expect($orgModule->status)->toBe(OrganizationModuleStatus::BLOCKED);
    expect($orgModule->activated_at)->toBeInstanceOf(Carbon::class);
    expect($orgModule->module->id)->toBe($module->id);
});

it('formats number range placeholders and adjusts the number', function () {
    Carbon::setTestNow('2026-03-05 10:00:00');

    $range = new NumberRange(['number' => 7, 'prefix' => 'RE-{YYYY}{MM}-', 'suffix' => '-X']);

    expect($range->formatted_prefix)->toBe('RE-202603-');
    expect($range->formatted_suffix)->toBe('-X');
});

it('increments and decrements number ranges', function () {
    $range = NumberRange::on('organization')->create([
        'name' => 'order',
        'number' => 3,
        'offset' => 0,
    ]);

    expect($range->increase())->toBe(4);
    expect($range->decrease())->toBe(3);
});

it('builds public file storage urls for public paths', function () {
    Storage::fake('s3');

    $file = new FileStorage([
        'path' => 'public/module/image.png',
        'disk' => 's3',
    ]);

    expect($file->url)->toContain('module/image.png');
    expect($file->url)->not->toContain('public/module');
});

it('returns null file storage urls without path or disk', function () {
    expect((new FileStorage())->url)->toBeNull();
});

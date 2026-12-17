<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Kesify\MicroserviceSkeleton\Models\FileStorage;
use Kesify\MicroserviceSkeleton\Models\Organization;
use Kesify\MicroserviceSkeleton\Services\FileStorageService;
use Symfony\Component\HttpFoundation\File\Exception\FormSizeFileException;

beforeEach(function () {
    Storage::fake('s3');
    app()->instance('organization', Organization::fromMeta([
        'id' => 'org-1',
        'name' => 'Org One',
        'database' => 'tenant_db',
    ]));
});

it('stores an uploaded file and persists its metadata', function () {
    $service = new FileStorageService();
    $file = UploadedFile::fake()->create('report.pdf', 12, 'application/pdf');

    $result = $service->store($file, 'default', ['module_id' => 'm-1']);

    expect($result)->toHaveKeys(['id', 'path', 'url']);
    expect($result['path'])->toStartWith('protected/organizations/org-1/default/');
    expect($result['path'])->toEndWith('.pdf');

    $record = FileStorage::on('organization')->find($result['id']);
    expect($record)->not->toBeNull();
    expect($record->filename)->toBe('report');
    expect($record->extension)->toBe('pdf');
    expect($record->disk)->toBe('s3');
    expect($record->configuration)->toBe('default');
    expect($record->active)->toBeTrue();
    expect($record->size)->toBeGreaterThan(0);
    Storage::disk('s3')->assertExists($result['path']);
});

it('throws for invalid files or unknown upload configurations', function () {
    $service = new FileStorageService();

    expect(fn () => $service->store('/does/not/exist.pdf', 'default'))
        ->toThrow(RuntimeException::class, 'Invalid file');

    $file = UploadedFile::fake()->create('a.pdf', 1);
    expect(fn () => $service->store($file, 'unknown-config'))
        ->toThrow(RuntimeException::class, "Upload configuration 'unknown-config' not found.");
});

it('rejects files larger than the configured maximum size', function () {
    config()->set('filestorage.type.default.maxSize', 1);

    $service = new FileStorageService();
    $file = UploadedFile::fake()->create('big.pdf', 50);

    expect(fn () => $service->store($file, 'default'))
        ->toThrow(FormSizeFileException::class);
});

it('reads stored file metadata and content', function () {
    $service = new FileStorageService();
    $stored = $service->store(UploadedFile::fake()->create('doc.txt', 1, 'text/plain'), 'default');

    $result = $service->get($stored['id'], 'default');

    expect($result['meta_data'])->toBeInstanceOf(FileStorage::class);
    expect($result['meta_data']->id)->toBe($stored['id']);
    expect($result['file_content'])->not->toBeFalse();

    expect($service->get('missing', 'default'))->toBeNull();
    expect($service->get('', 'default'))->toBeNull();
    expect($service->get($stored['id'], 'unknown-config'))->toBeNull();
});

it('finds stored files by filename', function () {
    $service = new FileStorageService();
    $stored = $service->store(UploadedFile::fake()->create('unique-name.txt', 1), 'default');

    $found = $service->getByFileName('unique-name', 'default');

    expect($found)->not->toBeNull();
    expect($found->id)->toBe($stored['id']);
    expect($service->getByFileName('nope', 'default'))->toBeNull();
    expect($service->getByFileName('', 'default'))->toBeNull();
});

it('moves a file to another configuration and deletes the old object', function () {
    config()->set('filestorage.type.copy', [
        'name' => 'copy',
        'connection' => 'organization',
        'disk' => 's3',
        'path' => 'protected/copies/{{generated_filename}}.{{extension}}',
        'maxSize' => 10000000,
        'markAsInactive' => false,
        'deleteRestOnSameConfiguration' => false,
    ]);

    $service = new FileStorageService();
    $stored = $service->store(UploadedFile::fake()->create('move-me.pdf', 2), 'default');

    $moved = $service->move($stored['id'], 'default', 'copy');

    expect($moved)->not->toBeNull();
    expect($moved['id'])->toBe($stored['id']);
    expect($moved['path'])->toStartWith('protected/copies/');
    expect($moved['path'])->toEndWith('.pdf');
    Storage::disk('s3')->assertMissing($stored['path']);
    Storage::disk('s3')->assertExists($moved['path']);

    $record = FileStorage::on('organization')->find($stored['id']);
    expect($record->configuration)->toBe('copy');
    expect($record->path)->toBe($moved['path']);
});

it('returns null when moving invalid files or configurations', function () {
    $service = new FileStorageService();

    expect($service->move('', 'default', 'module-image'))->toBeNull();
    expect($service->move('missing', 'default', 'copy'))->toBeNull();

    $stored = $service->store(UploadedFile::fake()->create('a.pdf', 1), 'default');
    expect($service->move($stored['id'], 'default', 'unknown'))->toBeNull();
});

it('soft deletes and hard deletes files', function () {
    $service = new FileStorageService();
    $stored = $service->store(UploadedFile::fake()->create('delete.pdf', 1), 'default');

    expect($service->softDelete($stored['id'], 'default'))->toBeTrue();
    expect(FileStorage::on('organization')->find($stored['id'])->deleted)->toBeTrue();
    Storage::disk('s3')->assertExists($stored['path']);

    expect($service->delete($stored['id'], 'default'))->toBeTrue();
    expect(FileStorage::on('organization')->find($stored['id']))->toBeNull();
    Storage::disk('s3')->assertMissing($stored['path']);

    expect($service->softDelete('missing', 'default'))->toBeTrue();
    expect($service->delete('missing', 'default'))->toBeTrue();
});

it('replaces previous active files when deleteRestOnSameConfiguration is enabled', function () {
    config()->set('filestorage.type.default.deleteRestOnSameConfiguration', true);
    config()->set('filestorage.type.default.markAsInactive', true);

    $service = new FileStorageService();
    $first = $service->store(UploadedFile::fake()->create('first.pdf', 1), 'default');
    $second = $service->store(UploadedFile::fake()->create('second.pdf', 1), 'default');

    expect(FileStorage::on('organization')->find($first['id'])->deleted)->toBeTrue();
    expect(FileStorage::on('organization')->find($second['id'])->active)->toBeFalse();
});

it('prepares paths and returns upload config', function () {
    $service = new FileStorageService();

    expect($service->preparePath('a/{{one}}/b/{{two}}', ['one' => 'x', 'two' => 2]))->toBe('a/x/b/2');
    expect($service->getUploadConfig('default'))->toBeArray();
    expect($service->getUploadConfig(null))->toBeNull();
});

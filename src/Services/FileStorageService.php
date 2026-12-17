<?php


namespace Kesify\MicroserviceSkeleton\Services;


use Illuminate\Http\UploadedFile;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Kesify\MicroserviceSkeleton\Models\FileStorage;
use Symfony\Component\HttpFoundation\File\Exception\FormSizeFileException;

class FileStorageService
{
    /**
     * Store a file and return its metadata and URL.
     *
     * @param array|string|UploadedFile $file
     */
    public function store(array|string|UploadedFile $file, ?string $configurationName = 'default', array $externFillables = []): array
    {
        $file = $this->prepareUploadedFile($file);
        if (!$file) {
            throw new \RuntimeException('Invalid file or file preparation failed.');
        }

        $configuration = $this->getUploadConfig($configurationName);
        if (!$configuration) {
            throw new \RuntimeException("Upload configuration '{$configurationName}' not found.");
        }

        if (!$this->validateFile($file, $configuration)) {
            throw new \RuntimeException('File validation failed.');
        }

        $fillables = $this->getFillables(array_merge([
            'filename' => pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
            'extension' => $file->getClientOriginalExtension(),
        ], $externFillables));

        $path = $this->preparePath($configuration['path'], $fillables);

        $stored = $this->storeFile($file, $path, $configuration['disk']);
        if (!$stored) {
            throw new \RuntimeException('File could not be stored.');
        }

        $createData = array_merge($fillables, [
            'size' => $file->getSize(),
            'extension' => $file->getClientOriginalExtension(),
            'path' => $path,
        ]);

        $metaData = $this->saveFileMetadata($createData, $configuration);
        $url = Storage::disk($configuration['disk'])->url($path);

        $returnData = array_merge($metaData, ['url' => $url]);

        if (isset($configuration['afterUpload']) && is_callable($configuration['afterUpload'])) {
            call_user_func($configuration['afterUpload'], [
                'upload' => $returnData,
                'fileData' => $createData,
            ]);
        }

        return $returnData;
    }

    public function get($fileId, $configurationName = 'default'): ?array
    {
        $configuration = $this->getUploadConfig($configurationName);
        if (!$configuration || !$fileId) {
            return null;
        }

        $fileMetaData = $this->getFileMetadata($fileId, $configuration);
        if (!$fileMetaData) {
            return null;
        }

        $fileContent = Storage::disk($fileMetaData->disk)->get($fileMetaData->path);

        return [
            'meta_data' => $fileMetaData,
            'file_content' => $fileContent,
        ];
    }

    public function getByFileName($fileName, $configurationName = 'default')
    {
        $configuration = $this->getUploadConfig($configurationName);
        if (!$configuration || !$fileName) {
            return null;
        }

        $connection = $configuration['connection'] ?? config('database.default');

        return FileStorage::on($connection)
            ->where('filename', $fileName)
            ->where('configuration', $configurationName)
            ->first();
    }

    /**
     * @throws \Exception
     */
    public function move($fileId, $fromConfigurationName, $toConfigurationName = 'default', $externFillables = []): ?array
    {
        $fromConfiguration = $this->getUploadConfig($fromConfigurationName);
        $toConfiguration = $this->getUploadConfig($toConfigurationName);
        if (!$fromConfiguration || !$toConfiguration || !$fileId) {
            return null;
        }

        $metadata = $this->getFileMetadata($fileId, $fromConfiguration);
        if (!$metadata) {
            return null;
        }

        $fileMetaData = $metadata->toArray();
        $oldDisk = $metadata->disk;
        $oldPath = $metadata->path;

        $fillables = $this->getFillables(array_merge([
            'filename' => $fileMetaData['filename'],
            'extension' => $fileMetaData['extension'],
        ], $externFillables));
        $path = $this->preparePath($toConfiguration['path'], $fillables);
        $moved = $this->moveFile($fileId, $fromConfiguration, $toConfiguration['disk'], $path);
        if (!$moved) {
            return null;
        }

        $metaData = $this->updateFileMetadata($fileId, ['path' => $path], $toConfiguration);

        if ($oldDisk !== $toConfiguration['disk'] || $oldPath !== $path) {
            try {
                $this->deleteFile($oldPath, $oldDisk);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $url = Storage::disk($toConfiguration['disk'])->url($path);

        $returnData = array_merge($metaData, ['url' => $url]);

        if (isset($toConfiguration['afterUpload']) && is_callable($toConfiguration['afterUpload'])) {
            call_user_func($toConfiguration['afterUpload'], array_merge(['upload' => $returnData], ['fileData' => $metaData]));
        }

        return $returnData;
    }

    private function validateFile($file, $config): bool
    {
        $size = $file->getSize();
        if (isset($config['maxSize']) && $size > $config['maxSize']) {
            throw new FormSizeFileException('File size too big', Response::HTTP_BAD_REQUEST);
        }
        return true;
    }

    private function getFillables($externFillables): array
    {
        $filename = $externFillables['filename'] ?? 'default';
        $extension = $externFillables['extension'] ?? '';
        $user_id = Auth::id();
        $organization = App::bound('organization') ? App::get('organization') : null;
        $generatedFileName = app(KeyService::class)->generateName(16);

        $array = [
            'filename' => $filename,
            'extension' => $extension,
            'user_id' => $user_id,
            'generated_filename' => $generatedFileName,
        ];

        if ($organization) {
            $array['organization_id'] = $organization->id;
            $array['organization_name'] = $organization->name;
        }

        return array_merge($array, $externFillables);
    }

    private function storeFile(UploadedFile $file, string $path, string $disk): bool
    {
        try {
            $directory = dirname($path);
            $directory = $directory === '.' ? '' : $directory;

            $stored = $file->storeAs($directory, basename($path), $disk);

            return $stored !== false;
        } catch (\Throwable $e) {
            throw new \Exception($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    private function deleteFile($path, $disk): void
    {
        try {
            Storage::disk($disk)->delete($path);
        } catch (\Throwable $e) {
            throw new \Exception($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * @throws \Exception
     */
    private function moveFile($fileId, $fromConfiguration, $toDisk, $toPath): ?bool
    {
        try {
            $fileMetaData = $this->getFileMetadata($fileId, $fromConfiguration);
            if (!$fileMetaData) {
                return null;
            }

            $source = Storage::disk($fileMetaData->disk)->readStream($fileMetaData->path);
            if (!$source) {
                return null;
            }

            try {
                return Storage::disk($toDisk)->writeStream($toPath, $source);
            } finally {
                if (is_resource($source)) {
                    fclose($source);
                }
            }
        } catch (\Throwable $e) {
            throw new \Exception($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    private function saveFileMetadata($data, $configuration): array
    {
        $connection = $configuration['connection'] ?? config('database.default');
        $query = FileStorage::on($connection);

        if ($configuration['deleteRestOnSameConfiguration'] ?? false) {
            $update = $query->where([
                'configuration' => $configuration['name'],
                'deleted' => 0,
            ]);

            if (!empty($data['user_id'])) {
                $update->where('user_id', $data['user_id']);
            }

            $update->update(['deleted' => 1]);
        }

        $file = $query->create([
            'user_id' => $data['user_id'],
            'filename' => $data['filename'],
            'extension' => $data['extension'],
            'generated_filename' => $data['generated_filename'],
            'size' => $data['size'],
            'disk' => $configuration['disk'],
            'path' => $data['path'],
            'configuration' => $configuration['name'],
            'active' => !($configuration['markAsInactive'] ?? false),
        ]);

        return ['id' => $file->id, 'path' => $file->path];
    }

    public function updateFileMetadata($fileId, $data, $configuration): array
    {
        $connection = $configuration['connection'] ?? config('database.default');
        $query = FileStorage::on($connection);
        $file = $query->findOrFail($fileId);

        if ($configuration['deleteRestOnSameConfiguration'] ?? false) {
            $update = $query->where([
                'configuration' => $configuration['name'],
                'deleted' => 0,
            ]);

            if (!empty($file->user_id)) {
                $update->where('user_id', $file->user_id);
            }

            $update->update(['deleted' => 1]);
        }

        $data = array_merge($data, [
            'disk' => $configuration['disk'],
            'configuration' => $configuration['name'],
            'active' => !($configuration['markAsInactive'] ?? false),
        ]);

        $file->update($data);

        return ['id' => $file->id, 'path' => $file->path];
    }

    public function getFileMetadata($fileId, $configuration): ?FileStorage
    {
        $connection = $configuration['connection'] ?? config('database.default');

        return FileStorage::on($connection)->find($fileId);
    }

    public function getUploadConfig($type = null): mixed
    {
        if ($type) {
            return config('filestorage.type.' . $type);
        }

        return $type;
    }

    public function preparePath($path, array $fillable): string
    {
        foreach ($fillable as $key => $value) {
            $path = str_replace('{{' . $key . '}}', (string) $value, $path);
        }

        return $path;
    }

    /**
     * @throws \Exception
     */
    public function softDelete(string $fileId, string $configurationName = 'default'): true
    {
        $configuration = $this->getUploadConfig($configurationName);
        $connection = $configuration['connection'] ?? config('database.default');

        $fileRecord = FileStorage::on($connection)->find($fileId);
        if ($fileRecord) {
            $fileRecord->update(['deleted' => 1]);
        }

        return true;
    }

    /**
     * @throws \Exception
     */
    public function delete(string $fileId, string $configurationName = 'default'): true
    {
        $configuration = $this->getUploadConfig($configurationName);
        $connection = $configuration['connection'] ?? config('database.default');

        $fileRecord = FileStorage::on($connection)->find($fileId);
        if ($fileRecord) {
            $this->deleteFile($fileRecord->path, $fileRecord->disk);
            $fileRecord->delete();
        }

        return true;
    }

    /**
     * Prepare the file as an UploadedFile instance.
     *
     * @param UploadedFile|string|array $file
     */
    protected function prepareUploadedFile($file): ?UploadedFile
    {
        if ($file instanceof UploadedFile) {
            return $file;
        }

        if (is_array($file) && isset($file['path'], $file['name'])) {
            return new UploadedFile(
                $file['path'],
                $file['name'],
                $file['mime'] ?? mime_content_type($file['path']),
                $file['error'] ?? 0,
                true
            );
        }

        if (is_string($file) && file_exists($file)) {
            return new UploadedFile(
                $file,
                basename($file),
                mime_content_type($file),
                0,
                true
            );
        }

        return null;
    }
}

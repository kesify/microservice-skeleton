<?php

namespace Kesify\MicroserviceSkeleton\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class AddEnvVariables extends Command
{
    protected $signature = 'ms:add-env';

    protected $description = 'Add required environment variables to the .env file';

    public function handle(): void
    {
        $envPath = $this->laravel->environmentFilePath();
        $envExamplePath = $this->laravel->basePath('.env.example');

        $variables = [
            'ORGANIZATION_DB_HOST' => 'db',
            'ORGANIZATION_DB_PORT' => '3306',
            'ORGANIZATION_DB_NAME' => 'organization_db',
            'ORGANIZATION_DB_USERNAME' => 'root',
            'ORGANIZATION_DB_PASSWORD' => '',
            'AWS_BUCKET_PRIVATE' => '',
            'AWS_BUCKET_PUBLIC' => '',
        ];

        if ($this->addVariablesToFile($envPath, $variables)) {
            $this->info('Environment variables have been added to .env.');
        } else {
            $this->error('.env file does not exist.');
        }

        if ($this->addVariablesToFile($envExamplePath, $variables)) {
            $this->info('Environment variables have been added to .env.example.');
        } else {
            $this->warn('.env.example file does not exist.');
        }
    }

    private function addVariablesToFile(string $path, array $variables): bool
    {
        if (!File::exists($path)) {
            return false;
        }

        $content = File::get($path);
        $append = '';

        foreach ($variables as $key => $value) {
            if (!preg_match('/^' . preg_quote($key, '/') . '=/m', $content)) {
                $append .= "\n{$key}={$value}";
            }
        }

        if ($append !== '') {
            File::append($path, $append);
        }

        return true;
    }
}

<?php

return [
    'database' => [
        'connections' => [
            'main' => [
                'driver' => 'mysql',
                'host' => env('DB_HOST', '127.0.0.1'),
                'port' => env('DB_PORT', '3306'),
                'database' => env('DB_DATABASE', env('DB_NAME', 'main')),
                'username' => env('DB_USERNAME', env('USERNAME', 'root')),
                'password' => env('DB_PASSWORD', ''),
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => true,
                'engine' => null,
                'options' => extension_loaded('pdo_mysql') ? array_filter([
                    PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
                ]) : [],
            ],
            'organization' => [
                'driver' => 'mysql',
                'host' => env('ORGANIZATION_DB_HOST', '127.0.0.1'),
                'port' => env('ORGANIZATION_DB_PORT', '3306'),
                'database' => env('ORGANIZATION_DB_NAME', ''),
                'username' => env('ORGANIZATION_DB_USERNAME', 'root'),
                'password' => env('ORGANIZATION_DB_PASSWORD', ''),
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => true,
                'engine' => null,
                'options' => extension_loaded('pdo_mysql') ? array_filter([
                    PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
                ]) : [],
            ],
        ]
    ],

];

<?php

use Illuminate\Container\Container;
use Kesify\MicroserviceSkeleton\Services\FileStorageService;
use Kesify\MicroserviceSkeleton\Services\KeyService;
use Kesify\MicroserviceSkeleton\Services\NumberRangesService;
use Kesify\MicroserviceSkeleton\Services\OrganizationService;

if (!function_exists('OrganizationService')) {
    function OrganizationService(): OrganizationService
    {
        return Container::getInstance()->make(OrganizationService::class);
    }
}

if (!function_exists('FileStorageService')) {
    function FileStorageService(): FileStorageService
    {
        return Container::getInstance()->make(FileStorageService::class);
    }
}

if (!function_exists('KeyService')) {
    function KeyService(): KeyService
    {
        return Container::getInstance()->make(KeyService::class);
    }
}

if (!function_exists('NumberRangesService')) {
    function NumberRangesService(): NumberRangesService
    {
        return Container::getInstance()->make(NumberRangesService::class);
    }
}

<?php

use Illuminate\Support\Facades\Route;
use Kesify\MicroserviceSkeleton\Http\Controllers\MicroserviceController;

/*
|--------------------------------------------------------------------------
| Example microservice routes
|--------------------------------------------------------------------------
| The prefix must match the "path" stored in the gateway `microservices`
| table (without leading slash), e.g. path "my-service" -> prefix "my-service".
| Gateway-signed requests carry no Bearer token, so protect routes with
| VerifyGatewaySignature (ResolveOrganization is expected as global middleware).
*/

Route::group(['prefix' => 'your_prefix', 'middleware' => ['VerifyGatewaySignature']], function () {
    Route::post('/install', [MicroserviceController::class, 'install']);
});

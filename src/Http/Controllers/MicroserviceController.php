<?php

namespace Kesify\MicroserviceSkeleton\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Kesify\MicroserviceSkeleton\Jobs\RunMicroserviceInstallMigrations;

class MicroserviceController extends Controller
{
    public function install(Request $request): JsonResponse
    {
        $organizationId = $request->get('organization_id')
            ?? $request->attributes->get('organization_id')
            ?? $request->attributes->get('ctx_org_id');

        if (!$organizationId || !is_string($organizationId)) {
            return $this->apiResponse([
                'success' => false,
                'result' => false,
                'message' => 'Microservice installation failed',
            ]);
        }

        try {
            RunMicroserviceInstallMigrations::dispatch($organizationId);
        } catch (\Throwable $e) {
            report($e);

            return $this->apiResponse([
                'success' => false,
                'result' => false,
                'message' => 'Microservice installation could not be queued',
                'error_code' => 'MS-INSTALL-0',
            ], 500);
        }

        return $this->apiResponse([
            'success' => true,
            'result' => true,
            'message' => 'Microservice installation queued',
        ], 202);
    }
}

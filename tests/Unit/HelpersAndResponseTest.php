<?php

use Illuminate\Http\JsonResponse;
use Kesify\MicroserviceSkeleton\Http\Controllers\MicroserviceController;
use Kesify\MicroserviceSkeleton\Services\FileStorageService;
use Kesify\MicroserviceSkeleton\Services\KeyService;
use Kesify\MicroserviceSkeleton\Services\NumberRangesService;
use Kesify\MicroserviceSkeleton\Services\OrganizationService;
use Kesify\MicroserviceSkeleton\Traits\APIResponse;

it('resolves package services through helper functions', function () {
    expect(OrganizationService())->toBeInstanceOf(OrganizationService::class);
    expect(OrganizationService())->toBe(app(OrganizationService::class));
    expect(FileStorageService())->toBeInstanceOf(FileStorageService::class);
    expect(KeyService())->toBeInstanceOf(KeyService::class);
    expect(NumberRangesService())->toBeInstanceOf(NumberRangesService::class);
});

it('builds standard api response envelopes', function () {
    $responder = new class {
        use APIResponse;

        public function success(array $data = [], int $status = 200): JsonResponse
        {
            return $this->apiResponse($data, $status);
        }

        public function error(): JsonResponse
        {
            return $this->respondError('Something broke', 500, new RuntimeException('boom'), 'E-1');
        }

        public function notFound(): JsonResponse
        {
            return $this->respondNotFound();
        }

        public function unauthorized(): JsonResponse
        {
            return $this->respondUnAuthorized();
        }
    };

    $ok = $responder->success(['success' => true, 'result' => ['id' => 1], 'message' => 'Done']);
    expect($ok->getStatusCode())->toBe(200);
    expect($ok->getData(true))->toMatchArray([
        'message' => 'Done',
        'result' => ['id' => 1],
    ]);

    $failed = $responder->error();
    expect($failed->getStatusCode())->toBe(500);
    expect($failed->getData(true)['error_code'])->toBe('E-1');
    expect($failed->getData(true)['message'])->toBe('Something broke');

    expect($responder->notFound()->getStatusCode())->toBe(404);
    expect($responder->unauthorized()->getStatusCode())->toBe(401);
});

it('parses given data defaults', function () {
    $responder = new class {
        use APIResponse;

        public function parse(array $data, int $status = 200): array
        {
            return $this->parseGivenData($data, $status);
        }
    };

    expect($responder->parse([], 201))->toBe([
        'content' => ['message' => 'failed', 'result' => null],
        'statusCode' => 201,
        'headers' => [],
    ]);

    expect($responder->parse(['success' => false], 400)['content']['error_code'])->toBe('K-0');
});

it('provides package response helpers through the base controller', function () {
    $controller = new class extends MicroserviceController {
        public function ok(): JsonResponse
        {
            return $this->respondSuccess('ok');
        }
    };

    expect($controller->ok()->getData(true))->toMatchArray(['message' => 'ok', 'result' => null]);
});

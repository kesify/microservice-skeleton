<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Redis;
use Kesify\MicroserviceSkeleton\Http\Middleware\JsonResponse;
use Kesify\MicroserviceSkeleton\Http\Middleware\LanguageMiddleware;
use Kesify\MicroserviceSkeleton\Http\Middleware\ResolveOrganization;
use Kesify\MicroserviceSkeleton\Http\Middleware\VerifyGatewaySignature;
use Kesify\MicroserviceSkeleton\Models\Organization;
use Kesify\MicroserviceSkeleton\Models\OrganizationDatabase;
use Kesify\MicroserviceSkeleton\Services\OrganizationService;
use Kesify\MicroserviceSkeleton\Support\GatewaySigner;
use Symfony\Component\HttpFoundation\Response;

function signedRequest(
    string $method,
    string $uri,
    array $headers = [],
    string $content = '',
    ?string $secret = 'test-gateway-secret',
    ?int $timestamp = null,
): Request {
    $request = Request::create($uri, $method, [], [], [], [], $content);
    $timestamp ??= time();

    $parts = [
        'user_id' => $headers['X-User-Id'] ?? '',
        'org_id' => $headers['X-Org-Id'] ?? '',
        'scopes' => $headers['X-Scopes'] ?? '',
        'token_id' => $headers['X-Token-Id'] ?? '',
        'timestamp' => (string) $timestamp,
        'method' => $request->getMethod(),
        'path' => $request->path(),
    ];

    $allHeaders = array_merge($headers, [
        'X-User-Id' => $parts['user_id'],
        'X-Org-Id' => $parts['org_id'],
        'X-Scopes' => $parts['scopes'],
        'X-Token-Id' => $parts['token_id'],
        'X-Timestamp' => $parts['timestamp'],
    ]);

    $bodySha = $headers['X-Body-SHA256'] ?? null;

    if ($bodySha === null && $content !== '' && !str_starts_with(strtolower($headers['Content-Type'] ?? ''), 'multipart/form-data')) {
        $bodySha = hash('sha256', $content);
        $allHeaders['X-Body-SHA256'] = $bodySha;
    }

    if ($bodySha !== null) {
        $parts['body_sha256'] = $bodySha;
    }

    $allHeaders['X-Signature'] = GatewaySigner::sign(GatewaySigner::canonical($parts), (string) $secret);

    $request->headers->add($allHeaders);
    $request->server->set('CONTENT_TYPE', $headers['Content-Type'] ?? '');

    return $request;
}

describe('JsonResponse middleware', function () {
    it('forces the accept header to json', function () {
        $request = Request::create('/test');
        $request->headers->set('Accept', 'text/html');

        $response = (new JsonResponse())->handle($request, fn ($req) => new Response($req->headers->get('Accept')));

        expect($response->getContent())->toBe('application/json');
    });
});

describe('LanguageMiddleware', function () {
    it('sets supported locales from Accept-Language', function (string $header, string $expected) {
        Config::set('app.fallback_locale', 'en');
        $request = Request::create('/test');
        $request->headers->set('Accept-Language', $header);

        (new LanguageMiddleware())->handle($request, fn () => new Response());

        expect(App::getLocale())->toBe($expected);
    })->with([
        'german' => ['de-DE,de;q=0.9', 'de'],
        'english' => ['en-US', 'en'],
        'turkish' => ['tr', 'tr'],
    ]);

    it('falls back to the configured locale for unsupported languages', function () {
        Config::set('app.fallback_locale', 'en');
        $request = Request::create('/test');
        $request->headers->set('Accept-Language', 'fr-FR');

        (new LanguageMiddleware())->handle($request, fn () => new Response());

        expect(App::getLocale())->toBe('en');
    });
});

describe('VerifyGatewaySignature middleware', function () {
    beforeEach(function () {
        Config::set('gateway.hmac_secret', 'test-gateway-secret');
        Config::set('gateway.skew', 60);
    });

    it('returns 500 when the gateway secret is missing', function () {
        Config::set('gateway.hmac_secret', '');

        $response = (new VerifyGatewaySignature())->handle(Request::create('/api/test', 'POST'), fn () => new Response());

        expect($response->getStatusCode())->toBe(500);
        expect($response->getData(true)['error_code'])->toBe('GWSIG-08');
    });

    it('returns 400 for missing signature, timestamp and invalid timestamps', function (array $headers, string $code) {
        $request = Request::create('/api/test', 'POST');
        $request->headers->add($headers);

        $response = (new VerifyGatewaySignature())->handle($request, fn () => new Response());

        expect($response->getStatusCode())->toBe(400);
        expect($response->getData(true)['error_code'])->toBe($code);
    })->with([
        'missing signature' => [['X-Timestamp' => '123', 'X-Signature' => ''], 'GWSIG-01'],
        'missing timestamp' => [['X-Signature' => 'sig'], 'GWSIG-02'],
        'invalid timestamp' => [['X-Signature' => 'sig', 'X-Timestamp' => 'abc'], 'GWSIG-02A'],
    ]);

    it('returns 401 for expired signatures', function () {
        $request = signedRequest('POST', '/api/test', [], '{}', timestamp: time() - 120);

        $response = (new VerifyGatewaySignature())->handle($request, fn () => new Response());

        expect($response->getStatusCode())->toBe(401);
        expect($response->getData(true)['error_code'])->toBe('GWSIG-03');
    });

    it('rejects non-empty bodies without a body hash header', function () {
        $request = Request::create('/api/test', 'POST', [], [], [], [], '{"a":1}');
        $ts = (string) time();
        $request->headers->add(['X-Timestamp' => $ts, 'X-Signature' => 'sig']);

        $response = (new VerifyGatewaySignature())->handle($request, fn () => new Response());

        expect($response->getStatusCode())->toBe(400);
        expect($response->getData(true)['error_code'])->toBe('GWSIG-07');
    });

    it('rejects bodies whose hash does not match', function () {
        $request = signedRequest('POST', '/api/test', [], '{"a":1}');
        $request->headers->set('X-Body-SHA256', hash('sha256', 'tampered'));

        $response = (new VerifyGatewaySignature())->handle($request, fn () => new Response());

        expect($response->getStatusCode())->toBe(400);
        expect($response->getData(true)['error_code'])->toBe('GWSIG-07');
    });

    it('returns 403 for an invalid signature', function () {
        $request = signedRequest('POST', '/api/test', [], '{"a":1}');
        $request->headers->set('X-Signature', str_repeat('0', 64));

        $response = (new VerifyGatewaySignature())->handle($request, fn () => new Response());

        expect($response->getStatusCode())->toBe(403);
        expect($response->getData(true)['error_code'])->toBe('GWSIG-04');
    });

    it('accepts a valid signed request and exposes ctx attributes', function () {
        $request = signedRequest('POST', '/api/test', [
            'X-User-Id' => 'user-1',
            'X-Org-Id' => 'org-1',
            'X-Scopes' => 'read write',
            'X-Token-Id' => 'token-1',
        ], '{"hello":"world"}');

        $captured = null;
        $response = (new VerifyGatewaySignature())->handle($request, function (Request $req) use (&$captured) {
            $captured = $req;

            return new Response('ok');
        });

        expect($response->getStatusCode())->toBe(200);
        expect($captured->attributes->get('ctx_user_id'))->toBe('user-1');
        expect($captured->attributes->get('ctx_org_id'))->toBe('org-1');
        expect($captured->attributes->get('ctx_scopes'))->toBe('read write');
        expect($captured->attributes->get('ctx_token_id'))->toBe('token-1');
    });

    it('accepts valid multipart requests without a body hash header', function () {
        $request = Request::create('/api/test', 'POST', [], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=xyz'], '--xyz--');
        $ts = (string) time();
        $payload = GatewaySigner::canonical([
            'method' => 'POST',
            'org_id' => '',
            'path' => 'api/test',
            'scopes' => '',
            'timestamp' => $ts,
            'token_id' => '',
            'user_id' => '',
        ]);
        $request->headers->add([
            'X-Timestamp' => $ts,
            'Content-Type' => 'multipart/form-data; boundary=xyz',
            'X-Signature' => GatewaySigner::sign($payload, 'test-gateway-secret'),
        ]);

        $response = (new VerifyGatewaySignature())->handle($request, fn () => new Response('ok'));

        expect($response->getStatusCode())->toBe(200);
    });
});

describe('ResolveOrganization middleware', function () {
    beforeEach(function () {
        Organization::fromMeta(['id' => 'org-1', 'name' => 'Org One', 'database' => 'tenant_db'])->setConnection('main')->save();
        OrganizationDatabase::on('main')->create([
            'id' => 'db-1',
            'organization_id' => 'org-1',
            'db_name' => 'tenant_db',
        ]);
    });

    it('does nothing without organization headers or bearer token', function () {
        $request = Request::create('/api/test');
        $captured = null;

        $response = (new ResolveOrganization())->handle($request, function (Request $req) use (&$captured) {
            $captured = $req;

            return new Response('ok');
        });

        expect($response->getStatusCode())->toBe(200);
        expect($captured->attributes->has('organization_id'))->toBeFalse();
    });

    it('resolves the organization from headers and switches the database', function () {
        $request = Request::create('/api/test');
        $request->headers->set('X-Org-Id', 'org-1');
        $request->headers->set('X-User-Id', 'user-1');

        $captured = null;
        $response = (new ResolveOrganization())->handle($request, function (Request $req) use (&$captured) {
            $captured = $req;

            return new Response('ok');
        });

        expect($response->getStatusCode())->toBe(200);
        expect($captured->attributes->get('organization_id'))->toBe('org-1');
        expect($captured->attributes->get('organization_name'))->toBe('Org One');
        expect($captured->attributes->get('organization_user_id'))->toBe('user-1');
        expect($captured->attributes->get('organization_database'))->toBe('tenant_db');
        expect($captured->attributes->get('organization'))->toBe([
            'organization_id' => 'org-1',
            'organization_name' => 'Org One',
            'user_id' => 'user-1',
            'database' => 'tenant_db',
        ]);
        expect(config('database.connections.organization.database'))->toBe('tenant_db');
        expect(App::bound('organization'))->toBeTrue();
        expect(App::get('organization'))->toBeInstanceOf(Organization::class);
        expect(App::get('organization')->id)->toBe('org-1');
    });

    it('prefers ctx attributes from the signature middleware', function () {
        $request = Request::create('/api/test');
        $request->attributes->add(['ctx_org_id' => 'org-1', 'ctx_user_id' => 'user-ctx']);
        $request->headers->set('X-Org-Id', 'other-org');
        $request->headers->set('X-User-Id', 'user-header');

        $captured = null;
        (new ResolveOrganization())->handle($request, function (Request $req) use (&$captured) {
            $captured = $req;

            return new Response('ok');
        });

        expect($captured->attributes->get('organization_id'))->toBe('org-1');
        expect($captured->attributes->get('organization_user_id'))->toBe('user-ctx');
    });

    it('returns 503 when the organization has no database configured', function () {
        $request = Request::create('/api/test');
        $request->headers->set('X-Org-Id', 'unknown');

        $response = (new ResolveOrganization())->handle($request, fn () => new Response('ok'));

        expect($response->getStatusCode())->toBe(503);
        expect($response->getData(true)['error_code'])->toBe('ORG-DB-0');
    });

    it('returns 500 when switching the organization database fails', function () {
        $mock = Mockery::mock(OrganizationService::class);
        $mock->shouldReceive('resolveOrganizationMeta')->andReturn([
            'id' => 'org-1',
            'name' => 'Org One',
            'database' => 'tenant_db',
        ]);
        $mock->shouldReceive('setOrganizationDatabase')->andThrow(new RuntimeException('db down'));
        $this->app->instance(OrganizationService::class, $mock);

        $request = Request::create('/api/test');
        $request->headers->set('X-Org-Id', 'org-1');

        $response = (new ResolveOrganization())->handle($request, fn () => new Response('ok'));

        expect($response->getStatusCode())->toBe(500);
        expect($response->getData(true)['error_code'])->toBe('ORG-DB-1');
    });

    it('resolves the organization from a redis bearer token context', function () {
        $token = 'plain-token';
        Redis::shouldReceive('get')
            ->once()
            ->with('at:' . hash('sha256', $token))
            ->andReturn(json_encode(['organization_id' => 'org-1', 'user_id' => 'user-1']));

        $request = Request::create('/api/test');
        $request->headers->set('Authorization', 'Bearer ' . $token);

        $captured = null;
        $response = (new ResolveOrganization())->handle($request, function (Request $req) use (&$captured) {
            $captured = $req;

            return new Response('ok');
        });

        expect($response->getStatusCode())->toBe(200);
        expect($captured->attributes->get('organization_id'))->toBe('org-1');
        expect($captured->attributes->get('organization_user_id'))->toBe('user-1');
    });

    it('continues without context when redis fails or has no context', function () {
        Redis::shouldReceive('get')->once()->andThrow(new RuntimeException('redis down'));

        $request = Request::create('/api/test');
        $request->headers->set('Authorization', 'Bearer token-a');

        $captured = null;
        $response = (new ResolveOrganization())->handle($request, function (Request $req) use (&$captured) {
            $captured = $req;

            return new Response('ok');
        });

        expect($response->getStatusCode())->toBe(200);
        expect($captured->attributes->has('organization_id'))->toBeFalse();

        Redis::shouldReceive('get')->once()->andReturn(null);
        $request = Request::create('/api/test');
        $request->headers->set('Authorization', 'Bearer token-b');
        $captured = null;
        $response = (new ResolveOrganization())->handle($request, function (Request $req) use (&$captured) {
            $captured = $req;

            return new Response('ok');
        });

        expect($response->getStatusCode())->toBe(200);
        expect($captured->attributes->has('organization_id'))->toBeFalse();
    });
});

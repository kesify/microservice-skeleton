<?php

use Illuminate\Http\Request;
use Kesify\MicroserviceSkeleton\Support\AccessToken;
use Kesify\MicroserviceSkeleton\Support\CurrentOrganization;
use Kesify\MicroserviceSkeleton\Support\GatewaySigner;
use Symfony\Component\HttpKernel\Exception\HttpException;

describe('AccessToken', function () {
    it('extracts a bearer token from the authorization header', function () {
        expect(AccessToken::fromRequest('Bearer abc123'))->toBe('abc123');
        expect(AccessToken::fromRequest('bearer abc123'))->toBe('abc123');
        expect(AccessToken::fromRequest('Bearer   abc123  '))->toBe('abc123');
    });

    it('returns null for missing or non-bearer headers', function () {
        expect(AccessToken::fromRequest(null))->toBeNull();
        expect(AccessToken::fromRequest(''))->toBeNull();
        expect(AccessToken::fromRequest('Basic abc123'))->toBeNull();
    });

    it('hashes tokens with sha256 for redis keys', function () {
        expect(AccessToken::hash('token'))->toBe(hash('sha256', 'token'));
        expect(AccessToken::hash('token'))->toHaveLength(64);
    });
});

describe('GatewaySigner', function () {
    it('sorts canonical parts by key and joins them with newlines', function () {
        expect(GatewaySigner::canonical(['b' => 2, 'a' => 1, 'method' => 'POST']))
            ->toBe("a=1\nb=2\nmethod=POST");
    });

    it('produces a deterministic hmac sha256 signature', function () {
        $payload = GatewaySigner::canonical(['a' => 1, 'b' => 2]);

        expect(GatewaySigner::sign($payload, 'secret'))->toBe(hash_hmac('sha256', "a=1\nb=2", 'secret'));
    });
});

describe('CurrentOrganization', function () {
    it('reads organization context from request attributes', function () {
        $request = Request::create('/');
        $request->attributes->add([
            'organization_id' => 'org-1',
            'organization_user_id' => 'user-1',
            'organization' => ['organization_id' => 'org-1', 'user_id' => 'user-1'],
        ]);

        $ctx = new CurrentOrganization($request);

        expect($ctx->id())->toBe('org-1');
        expect($ctx->userId())->toBe('user-1');
        expect($ctx->toArray())->toBe(['organization_id' => 'org-1', 'user_id' => 'user-1']);
        expect($ctx->requireId())->toBe('org-1');
    });

    it('overrides the organization context', function () {
        $request = Request::create('/');
        $ctx = new CurrentOrganization($request);

        $ctx->override(['organization_id' => 'org-2', 'user_id' => 'user-2']);

        expect($ctx->id())->toBe('org-2');
        expect($ctx->userId())->toBe('user-2');
        expect($ctx->toArray())->toBe(['organization_id' => 'org-2', 'user_id' => 'user-2']);
    });

    it('aborts with 428 when requireId has no organization', function () {
        $ctx = new CurrentOrganization(Request::create('/'));

        expect(fn () => $ctx->requireId())->toThrow(HttpException::class);
    });
});

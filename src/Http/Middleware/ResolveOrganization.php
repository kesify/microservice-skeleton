<?php

namespace Kesify\MicroserviceSkeleton\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Redis;
use Kesify\MicroserviceSkeleton\Models\Organization;
use Kesify\MicroserviceSkeleton\Services\OrganizationService;
use Kesify\MicroserviceSkeleton\Support\AccessToken;
use Kesify\MicroserviceSkeleton\Traits\APIResponse;

class ResolveOrganization
{
    use APIResponse;

    public function handle(Request $request, Closure $next)
    {
        $headersCfg = config('gateway.headers', []);

        $orgId = $request->attributes->get('ctx_org_id');
        $userId = $request->attributes->get('ctx_user_id');

        if (!$orgId) {
            $orgId = $request->header($headersCfg['org_id'] ?? 'X-Org-Id', '');
            $userId = $userId ?: $request->header($headersCfg['user_id'] ?? 'X-User-Id', '');
        }

        /** @var OrganizationService $orgSvc */
        $orgSvc = OrganizationService();

        if ($orgId) {
            return $this->resolveByOrganizationId($request, $next, $orgSvc, $orgId, $userId ?: null);
        }

        $authHeader = $request->header('Authorization');
        if (!$authHeader) {
            return $next($request);
        }

        $token = AccessToken::fromRequest($authHeader);
        if (!$token) {
            return $next($request);
        }

        try {
            $json = Redis::get('at:' . AccessToken::hash($token));
        } catch (\Throwable $e) {
            report($e);
            return $next($request);
        }

        $ctx = $json ? (json_decode($json, true) ?: []) : [];
        if (empty($ctx['organization_id'])) {
            return $next($request);
        }

        return $this->resolveByOrganizationId(
            $request,
            $next,
            $orgSvc,
            $ctx['organization_id'],
            $ctx['user_id'] ?? null
        );
    }

    private function resolveByOrganizationId(
        Request $request,
        Closure $next,
        OrganizationService $orgSvc,
        string $orgId,
        ?string $userId
    ) {
        $meta = $orgSvc->resolveOrganizationMeta($orgId);

        if (!$meta || empty($meta['database'])) {
            return $this->apiResponse([
                'success' => false,
                'message' => 'Organization database not configured',
                'error_code' => 'ORG-DB-0',
            ], 503);
        }

        try {
            $orgSvc->setOrganizationDatabase($meta['database']);
        } catch (\Throwable $e) {
            report($e);
            return $this->apiResponse([
                'success' => false,
                'message' => 'Failed to switch organization database',
                'error_code' => 'ORG-DB-1',
            ], 500);
        }

        $ctx = [
            'organization_id' => $meta['id'],
            'organization_name' => $meta['name'],
            'user_id' => $userId ?: null,
            'database' => $meta['database'],
        ];

        $request->attributes->add([
            'organization' => $ctx,
            'organization_id' => $ctx['organization_id'],
            'organization_name' => $ctx['organization_name'],
            'organization_user_id' => $ctx['user_id'],
            'organization_database' => $ctx['database'],
        ]);

        if (function_exists('setPermissionsTeamId')) {
            setPermissionsTeamId($ctx['organization_id']);
        }
        App::instance('organization', Organization::fromMeta($meta));

        return $next($request);
    }
}

# AGENTS.md — Microservice Skeleton

Operational and integration documentation for this package. Read this before changing code or
onboarding a new microservice. The goal: every agent (and developer) can understand how the
skeleton is wired to `kesify-gateway`, how to use its services/models, and what must not be
broken.

Related repository: `../kesify-gateway` (Laravel gateway that issues tokens, stores the
organization context in Redis and signs requests to microservices).

---

## 1. What this package is

`kesify/microservice-skeleton` is a shared Laravel package (`Kesify\MicroserviceSkeleton\`) used
by Kesify microservices. It provides:

- Organization resolution and per-request switching to the organization database
- Gateway HMAC request verification
- Cached organization metadata and Redis token-context lookup
- Base models (`Organization`, `OrganizationUser`, `User`, `FileStorage`, `Module`, ...)
- File storage abstraction (`FileStorageService`)
- Number ranges (`NumberRangesService`)
- Consistent JSON response helpers (`APIResponse` trait)
- Organization migration/seed artisan commands
- Queued installation migrations (`RunMicroserviceInstallMigrations`)

Package auto-discovery registers `MicroserviceSkeletonServiceProvider` (see `composer.json`
`extra.laravel.providers`). It merges `microservice`, `filestorage` and `gateway` configs,
registers middleware aliases, commands, singletons and `ContextServiceProvider`.

---

## 2. Repository map

| Path | Purpose |
|---|---|
| `src/MicroserviceSkeletonServiceProvider.php` | Registration/boot: config merge, bindings, commands, middleware aliases, publishing |
| `src/Providers/ContextServiceProvider.php` | Scoped `CurrentOrganization` binding |
| `src/Support/CurrentOrganization.php` | Read org context from request attributes |
| `src/Support/AccessToken.php` | Extract Bearer token, `sha256` Redis key hash |
| `src/Support/GatewaySigner.php` | Canonical string + HMAC-SHA256 signing |
| `src/Http/Middleware/VerifyGatewaySignature.php` | Verifies signed gateway headers/body |
| `src/Http/Middleware/ResolveOrganization.php` | Resolves org (headers or Redis context), switches org DB |
| `src/Http/Middleware/JsonResponse.php` | Forces `Accept: application/json` |
| `src/Http/Middleware/LanguageMiddleware.php` | Sets locale from `Accept-Language` (`en`, `de`, `tr`) |
| `src/Http/Controllers/MicroserviceController.php` | `install()` endpoint (dispatches queued job) |
| `src/Jobs/RunMicroserviceInstallMigrations.php` | Queued main + organization migrations |
| `src/Services/OrganizationService.php` | Org lookup/meta cache, DB switch, migrate/seed helpers, switch org context |
| `src/Services/FileStorageService.php` | Upload, move, delete, metadata (main or organization connection) |
| `src/Services/NumberRangesService.php` | Transactional locked next-number generation |
| `src/Services/KeyService.php` | Random codes/tokens/filenames (CSPRNG) |
| `src/Traits/APIResponse.php` | Standard JSON envelope |
| `src/Traits/UUID.php` | UUID primary keys (`Str::orderedUuid()`) |
| `src/Models/*` | Eloquent models (see table below) |
| `src/Console/Commands/*` | `ms:add-env`, `organization:migrate`, `organization:rollback`, `organization:seed` |
| `src/Config/*` | Default configs merged by the provider |
| `src/routes/api.php` | Example routes (publish target) |
| `src/migrations/*` | Publishable data migrations |

---

## 3. Gateway <-> microservice contract (CRITICAL)

Source of truth for signing on the gateway side:
`kesify-gateway/app/Services/MicroserviceService.php`.
Verification on the microservice side:
`src/Http/Middleware/VerifyGatewaySignature.php`.

### 3.1 Request flow (gateway -> microservice)

1. Gateway resolves the target `Microservice` row (`name`, `host`, `ssl`, `port`, `path`).
   `path` is stored **without** leading slash and must equal the microservice route prefix.
   Full URL = `url` (host[:port]/path) + `/` + `action` (e.g. `install`).
2. Gateway signs and sends these headers (names configurable via `config/gateway.php`,
   defaults match on both sides):

| Header | Canonical key | Notes |
|---|---|---|
| `X-User-Id` | `user_id` | Gateway user id (UUID) or `''` |
| `X-Org-Id` | `org_id` | Organization id or `''` |
| `X-Scopes` | `scopes` | Scope string or `''` |
| `X-Token-Id` | `token_id` | Passport token id or `''` |
| `X-Timestamp` | `timestamp` | Unix timestamp (seconds), max skew `gateway.skew` = 60s |
| `X-Body-SHA256` | `body_sha256` | Hex SHA-256 of raw JSON body; only included in canonical payload when present |
| `X-Signature` | — | Hex HMAC-SHA256 of canonical payload using `GATEWAY_HMAC_SECRET` |

3. **Canonical payload**: `ksort($parts)` then `key=value` lines joined with `\n` (no trailing
   newline). Keys: `user_id`, `org_id`, `scopes`, `token_id`, `timestamp`, `method`, `path`,
   plus `body_sha256` only if the header is present.
4. **`path`** must equal Laravel's `$request->path()` on the microservice: no leading slash,
   no query string. Example: gateway `microservice.path = "my-service"`, action `"install"`
   => signed path `"my-service/install"` => microservice route prefix `my-service` +
   `/install`.
5. **Body hash rules**:
   - Gateway sends raw JSON bodies for POST/PUT/PATCH/DELETE (non-multipart) and includes
     `X-Body-SHA256`.
   - Microservice rejects non-empty non-multipart bodies **without** `X-Body-SHA256`
     (`GWSIG-07`). Multipart requests (`Content-Type: multipart/form-data`) are exempt
     because Guzzle generates the multipart boundary/body.
   - If `X-Body-SHA256` is present, the microservice recomputes and compares with
     `hash_equals`.
6. **Errors**: JSON envelope with `success: false`, `message`, `error_code`:
   `GWSIG-01` missing signature, `GWSIG-02` missing timestamp, `GWSIG-02A` bad timestamp,
   `GWSIG-03` expired (401), `GWSIG-04` invalid signature (403), `GWSIG-07` body hash
   missing/mismatch, `GWSIG-08` secret missing (500).
7. On success the middleware writes request attributes: `ctx_user_id`, `ctx_org_id`,
   `ctx_scopes`, `ctx_token_id`.

### 3.2 Redis token context

- Key format: **`at:{sha256(raw_bearer_token)}`** (NO `:org` suffix). Written by the gateway
  on login / `auth/selectOrganization`, deleted on logout. Value:
  `{"organization_id":"...","user_id":"..."}` with TTL = access-token lifetime.
- `ResolveOrganization` uses the signed `ctx_org_id`/`ctx_user_id` attributes first. Only if
  no org id was provided by the signature middleware does it fall back to reading the Bearer
  token and looking up `at:{sha256(token)}` in Redis.
- If you change this key format in the skeleton, you must change it in the gateway too
  (`AuthController`, `OrganizationService::switchOrganization`, `ResolveOrganization`).

### 3.3 Organization resolution

`ResolveOrganization` (global middleware, appended after `JsonResponse`/`LanguageMiddleware`):

1. Determines `orgId`/`userId` from request attributes (`ctx_*`) or headers
   (`config('gateway.headers')`).
2. Loads cached metadata via `OrganizationService::resolveOrganizationMeta($orgId)`:
   cache key `org:meta:{orgId}`, TTL 300s, value
   `['id','name','database']`; eager-loads `databaseRecord` relation for `db_name`
   (falls back to a raw `database` column if present). Missing config returns HTTP 503
   `ORG-DB-0`.
3. Switches the `organization` DB connection: `OrganizationService::setOrganizationDatabase($db)`
   updates `database.connections.organization.database` and calls `DB::purge('organization')`
   (lazy reconnect on first query).
4. Adds request attributes: `organization` (array context), `organization_id`,
   `organization_name`, `organization_user_id`, `organization_database`.
5. Sets Spatie permission team id (`setPermissionsTeamId`) if the helper exists.
6. Binds a lightweight `Organization` model (no DB query) via `App::instance('organization', Organization::fromMeta($meta))`
   — used by `FileStorageService` for `organization_id`/`organization_name` placeholders.
7. On Redis/DB switch failures returns 500 `ORG-DB-1`.
8. Cache invalidation: whenever an organization's database name changes, run
   `Cache::forget("org:meta:{$organizationId}")`.

### 3.4 Install flow (async)

1. Gateway `POST /module/install/{moduleId}` marks `OrganizationModule` PENDING and calls each
   installable microservice: signed `POST {microservice.path}/install` with JSON body =
   request data + `organization_id` (gateway `ModuleController` enhanced to include it).
2. Microservice route (see `src/routes/api.php`):
   `Route::post('/install', [MicroserviceController::class, 'install'])->middleware('VerifyGatewaySignature')`
   inside `prefix => '<microservice.path>'`.
3. `MicroserviceController::install()` reads `organization_id` from request input, or
   `organization_id`/`ctx_org_id` request attributes set by the middleware. If missing =>
   200 `{success:false, result:false}`. Otherwise dispatches
   `RunMicroserviceInstallMigrations::dispatch($organizationId)` and returns **202**
   `{success:true, result:true, message:"Microservice installation queued"}`.
   If dispatching fails => 500 with `error_code: MS-INSTALL-0`.
4. `RunMicroserviceInstallMigrations` (`ShouldQueue`, `ShouldBeUnique` per organization,
   `tries=3`, `backoff=30`, `timeout=300`):
   - `Artisan::call('migrate', ['--force' => true])` (main DB)
   - resolves the organization, switches organization DB, then
     `Artisan::call('migrate', ['--database' => 'organization', '--path' => 'database/migrations/organization', '--force' => true])`
   - throws if org/database is missing so the queue retries.
5. **A queue worker must be running** (`php artisan queue:work`; `QUEUE_CONNECTION` in
   `.env.microservice-example` is `database`). The gateway marks the module ACTIVE as soon as
   it receives the 202 — migrations finish asynchronously in the worker.
6. Gateway `ModuleController::install` evaluates success via `success === true` and
   `result !== false`; error envelopes (`success:false`) are correctly reported as failed.

### 3.5 Gateway proxy routes

Gateway `MicroserviceService::microserviceRequest()` normalizes the signed path to match
Laravel `$request->path()` (trims leading/trailing slashes from `basePath`, joins action with
`/`) and casts all signed header values to strings. If you add a new proxy/caller in the
gateway, always use `MicroserviceService` (not manual Guzzle calls) so canonical signing,
body hash and header names stay consistent.

---

## 4. Setting up a new microservice

1. `composer.json` of the microservice:
   ```json
   "repositories": [{"type": "vcs", "url": "git@github.com:kesify/microservice-skeleton.git"}]
   ```
   then `composer require kesify/microservice-skeleton`.
2. Publish assets (optional, defaults work without publishing because the provider merges them):
   ```bash
   php artisan vendor:publish --tag=microservice-skeleton
   ```
   Publishes `config/microservice.php`, `config/filestorage.php`, `config/gateway.php`,
   `routes/api.php`, `.env.microservice-example`, migrations (timestamped) and `lang/`.
3. Environment (`.env` / `.env.microservice-example`):
   - `GATEWAY_HMAC_SECRET` — **must equal the gateway secret**, otherwise all signed requests
     fail with `GWSIG-04` (or `GWSIG-08` if empty).
   - `DB_CONNECTION=main`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`
     (config also accepts legacy `DB_NAME`/`USERNAME`).
   - `ORGANIZATION_DB_HOST`, `ORGANIZATION_DB_PORT`, `ORGANIZATION_DB_NAME`,
     `ORGANIZATION_DB_USERNAME`, `ORGANIZATION_DB_PASSWORD` (the request middleware swaps the
     database name per organization, other credentials stay from env).
   - Redis (`CACHE_STORE=redis`, `QUEUE_CONNECTION=database`, `REDIS_*`).
   - AWS S3 credentials/buckets for file storage.
4. `bootstrap/app.php`:
   ```php
   ->withRouting(api: __DIR__.'/../routes/api.php')
   ->withMiddleware(function ($middleware) {
       $middleware->append(\Kesify\MicroserviceSkeleton\Http\Middleware\JsonResponse::class);
       $middleware->append(\Kesify\MicroserviceSkeleton\Http\Middleware\LanguageMiddleware::class);
       $middleware->append(\Kesify\MicroserviceSkeleton\Http\Middleware\ResolveOrganization::class);
   })
   ```
   Middleware aliases already registered by the provider: `ResolveOrganization`,
   `LanguageMiddleware`, `JsonResponse`, `VerifyGatewaySignature`.
   For gateway-facing routes use `->middleware('VerifyGatewaySignature')` (gateway requests
   have **no** Bearer token; do not use `auth:api` there). If you use both on a route, order
   them `['VerifyGatewaySignature', 'ResolveOrganization']`.
5. `config/auth.php`:
   - `api` guard: `driver => passport`, `provider => users`
   - users provider model: `Kesify\MicroserviceSkeleton\Models\User::class`
6. Copy `storage/oauth-public.key` and `storage/oauth-private.key` from the gateway.
7. Define routes matching gateway `microservices.path` (see `src/routes/api.php` example).
8. Run a queue worker for async install migrations.
9. CLI helpers: `php artisan ms:add-env` adds missing org DB / AWS bucket env keys
   (does not overwrite existing keys).

---

## 5. Usage reference

### 5.1 Services & helper functions

Helpers (global, defined in `src/Helpers/helpers.php`): `OrganizationService()`,
`FileStorageService()`, `KeyService()`, `NumberRangesService()` resolve singletons from the
container. Prefer constructor injection with class names
(`Kesify\MicroserviceSkeleton\Services\OrganizationService`); both resolve the same singleton.

**OrganizationService**
```php
$org = OrganizationService()->getOrganization($id);            // eager-loads databaseRecord
$meta = OrganizationService()->resolveOrganizationMeta($id);   // cached ['id','name','database']|null
OrganizationService()->setOrganizationDatabase($database);      // updates config + purges connection
OrganizationService()->migrateAllOrganizations();               // cursor over orgs
OrganizationService()->seedAllOrganizations();
OrganizationService()->migrateOrganizationByOrganizationId($id);
OrganizationService()->migrateOrganizationByDatabase($db);
OrganizationService()->seedOrganizationByOrganizationId($id);
OrganizationService()->seedOrganizationByDatabase($db);
OrganizationService()->switchOrganization($orgId);             // updates at:{sha256(session.token)} context
```

**CurrentOrganization** (resolve via container or inject):
```php
$ctx = app(\Kesify\MicroserviceSkeleton\Support\CurrentOrganization::class);
$ctx->id(); $ctx->userId(); $ctx->toArray(); $ctx->requireId(); $ctx->override([...]);
```
Request context array keys: `organization_id`, `organization_name`, `user_id`, `database`.

**APIResponse trait** (use in controllers/middleware):
```php
return $this->apiResponse(['success' => true, 'result' => $data, 'message' => 'ok'], 200);
return $this->respondSuccess('done');
return $this->respondCreated(['success' => true, 'result' => $model]);
return $this->respondError('failed', 422, null, 'MY-ERR-1');
return $this->respondValidationErrors($validationException); // 422, errors array
// also: respondWithResource, respondWithResourceCollection, respondNotFound,
// respondForbidden, respondUnAuthorized, respondInternalError,
// respondNoContent, respondNoContentResource, respondNoContentResourceCollection
```
Envelope: `{message, result, [errors], [alerts], [error_code], [exception in non-prod]}`.
When `success=false`, `error_code` defaults to `K-0`.

**FileStorageService**
```php
$upload = FileStorageService()->store($uploadedFile, 'module-image', ['module_id' => $id]);
// => ['id' => ..., 'path' => ..., 'url' => ...]
FileStorageService()->get($fileId, 'default');          // ['meta_data' => FileStorage, 'file_content' => ...]
FileStorageService()->getByFileName($name, 'default');
FileStorageService()->move($fileId, 'default', 'other-config');
FileStorageService()->updateFileMetadata($fileId, ['path' => ...], $config);
FileStorageService()->softDelete($fileId, 'default');
FileStorageService()->delete($fileId, 'default');       // deletes S3 object + row
FileStorageService()->preparePath($template, $fillables);
```
Config types live in `config/filestorage.php` `type.<name>`:
- `name`, `connection` (`main` or `organization`), `disk` (`s3`), `path` template with
  `{{placeholders}}` (`organization_id`, `organization_name`, `user_id`, `generated_filename`,
  `extension`, plus extern fillables like `module_id`), `maxSize` (bytes), `markAsInactive`
  (bool), `deleteRestOnSameConfiguration` (bool — updates scoped by `user_id` when present).
Uploads are streamed (`storeAs`/`writeStream`), not loaded into memory.
`FileStorage` model appends `url` (`Storage::url` for `public/*` keys, 10-min temporary URL
otherwise).

**NumberRangesService**
```php
$next = NumberRangesService()->getNextNumber('invoice'); // DB transaction + lockForUpdate
```
Uses `organization` connection (`NumberRange` model), applies `formatted_prefix` /
`formatted_suffix` (`{YYYY}`, `{MM}`), increments `number`.

**KeyService** (CSPRNG): `createAlphanumericCode($len)`, `createToken($len)`,
`createTokenWithoutSpecialCharacters($len)`, `generateName($len)`.

**GatewaySigner / AccessToken**
```php
$payload = GatewaySigner::canonical(['user_id' => ..., 'org_id' => ..., /* ... */]);
$sig = GatewaySigner::sign($payload, $secret); // hex hmac-sha256
$token = AccessToken::fromRequest($request->header('Authorization'));
$hash = AccessToken::hash($token); // sha256 -> Redis key "at:{$hash}"
```

### 5.2 Models

| Model | Connection | Table | Notes |
|---|---|---|---|
| `Organization` | `main` | default | UUID; hidden `is_user_in_organization`; appends `database`, `addresses`; relations `databaseRecord`, `users`, `addresses`, `fileStorageDark/Light`; `fromMeta()` for cached no-query instance |
| `OrganizationDatabase` | default | `organization_database` | `db_name`, `organization_id` |
| `OrganizationUser` | default | `organization_users` | appends `name`, `logo_light`, `logo_dark`, `database` via cached relations |
| `OrganizationAddress` | default | `organization_address` | |
| `OrganizationModule` | `main` | `organization_modules` | casts `status` enum + datetime `activated_at`/`deactivated_at` |
| `Module` | `main` | `modules` | casts `metadata` array, `status` enum; `organizationModules()`, `imageDark()`, `imageLight()` |
| `Microservice` | `main` | `microservices` | UUID; casts `ssl`,`active`,`online`; appends `url` built from host/port/path |
| `User` | default | `users` | Passport `HasApiTokens`, Spatie `HasRoles`; casts `password` hashed, `active`/`deleted` bool; appends `avatar` via `avatarFile()` relation |
| `FileStorage` | default (use `->on($connection)`) | default | UUID; casts `size` int, `active`/`deleted` bool; appends `url` |
| `NumberRange` | `organization` | default | appends `formatted_prefix`,`formatted_suffix`; `increase()`, `decrease()` |

`UUID` trait sets UUID primary key on creating, non-incrementing string key.
`Organization` context is also available via `App::get('organization')` during a request.

### 5.3 Artisan commands

| Command | Description |
|---|---|
| `php artisan ms:add-env` | Appends missing organization DB / AWS bucket keys to `.env` and `.env.example` |
| `php artisan organization:migrate [--organizationId=] [--database=] [--rollback] [--with-output]` | Runs (or rolls back with `--rollback`) `database/migrations/organization` for one/all organizations; logs output at info level |
| `php artisan organization:rollback [--organizationId=] [--database=] [--batch=]` | Rollback organization migrations (`--batch` maps to `--step`) |
| `php artisan organization:seed [--organizationId=] [--database=] [--class=...]` | Seeds org DB(s) using `Database\Seeders\OrganizationDatabaseSeeder` by default; sets `organization_seed_data` Redis flag with TTL and always deletes it |

Organization migration path used by commands/jobs: `/database/migrations/organization`
(relative to app base, Laravel trims leading slash).

---

## 6. Important decisions / invariants (do not break)

1. **Redis key** is `at:{sha256(raw_token)}` — keep in sync with gateway.
2. **Canonical signature string** must stay `ksort` + `key=value` joined by `\n`, with
   `body_sha256` only present when header is present. Header names come from
   `config/gateway.php`.
3. **Signed path** equals `$request->path()` (no leading slash) = gateway `microservices.path`
   (trimmed of `/`) + `/` + action.
4. **Body hash** required for non-empty non-multipart bodies; multipart exempt.
5. **Config merging**: provider merges `microservice`, `filestorage`, `gateway`; all three
   must remain listed in `mergeConfig()`.
6. **Install endpoint is async**: returns 202 and dispatches a unique queued job; queue worker
   is required. Do not re-add synchronous `Artisan::call` in the controller.
7. **Middleware aliases** registered in provider: `ResolveOrganization`, `LanguageMiddleware`,
   `JsonResponse`, `VerifyGatewaySignature`.
8. **FileStorage connection**: `main` configs use `FileStorage::on('main')`, `organization`
   configs use the per-request switched `organization` connection. `softDelete`/`delete` accept
   optional configuration name (default `default`).
9. **No Adapter/DB queries on serialization**: `Organization::is_user_in_organization` is
   hidden and intentionally not appended; keep relation-aware accessors to avoid N+1.
10. **S3 dependency** `league/flysystem-aws-s3-v3` stays required because configs use
    `s3` disks (even if a microservice does not upload files).
11. **Migrations** `add_microservice.php` / `add_module.php` are publishable data migrations;
    `add_module.php` requires placeholder values (`here_ms_name`, `here_module_name`, icons in
    `storage/app/public/images`) to be replaced before use.

---

## 7. Verification checklist for agents

```bash
# 1. Syntax check all PHP files
find src -name '*.php' -print0 | xargs -0 -n1 php -l | grep -v 'No syntax errors' || true

# 2. Validate composer files
composer validate --no-check-publish

# 3. Runtime smoke test (requires vendor/)
php -r '
require "vendor/autoload.php";
$k = new Kesify\MicroserviceSkeleton\Services\KeyService;
assert(strlen($k->generateName(16)) === 16);
assert(Kesify\MicroserviceSkeleton\Support\GatewaySigner::canonical(["b"=>2,"a"=>1]) === "a=1\nb=2");
$org = Kesify\MicroserviceSkeleton\Models\Organization::fromMeta(["id"=>"o1","name"=>"N","database"=>"db"]);
assert($org->database === "db");
echo "smoke ok\n";
'

# 4. Check for stale patterns
grep -rn "SetOrganization\|DB::setDatabaseName\|rand(\|dd(" src || true
```

Manual integration test with gateway:
1. Same `GATEWAY_HMAC_SECRET` in gateway and microservice `.env`.
2. Gateway `microservices` row: `name`, host/port, `path` = microservice route prefix (no `/`),
   `active=1`.
3. Login on gateway (writes `at:{hash}` in Redis), select org, call module install.
4. Microservice logs should show no `GWSIG-*` errors; job runs in queue worker; response is 202
   `{success:true,result:true}`.
5. Without queue worker the endpoint still returns 202 but migrations stay queued (check
   `jobs` table).

---

## 8. Known gaps / possible next steps

- No automated test suite yet (`require-dev`/phpunit not configured); only lint + smoke test.
- `FileStorage` still appends a temporary URL on serialization (potentially expensive);
  refactor only together with API consumers.
- Gateway marks module ACTIVE right after queuing install; if strict completion tracking is
  needed, add a status callback/endpoint and keep module PENDING until migrations finish.
- `composer audit` may report advisories on transitive locked packages; avoid unrelated
  dependency upgrades unless requested.

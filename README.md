# Microservice Skeleton

Shared Laravel package for Kesify microservices: organization resolution, gateway HMAC
verification, multi-tenant organization database switching, base models, file storage,
number ranges, API response helpers, organization commands and queued install migrations.

> **For agents and maintainers:** see [`AGENTS.md`](AGENTS.md) for the full integration
> contract with `kesify-gateway`, invariants, verification checklist and known gaps.

---

## Requirements

- **PHP:** ^8.4
- **Laravel:** ^12 (illuminate ^12.21)
- **Services:** MySQL (main + per-organization databases), Redis, S3-compatible storage
- **Dependencies:** `illuminate/*` (support, auth, cache, redis, bus, queue, routing, config,
  filesystem, database, notifications), `laravel/passport`, `spatie/laravel-permission`,
  `league/flysystem-aws-s3-v3`

---

## Installation

1. Add the package as a VCS repository in the microservice's `composer.json`:

   ```json
   "repositories": [
       {
           "type": "vcs",
           "url": "git@github.com:kesify/microservice-skeleton.git"
       }
   ]
   ```

2. Install:

   ```bash
   composer require kesify/microservice-skeleton
   ```

3. Optional: publish configs, example routes, migrations, lang files and `.env` example:

   ```bash
   php artisan vendor:publish --tag=microservice-skeleton
   ```

   Defaults are merged automatically even without publishing (`microservice`, `filestorage`,
   `gateway` configs).

---

## Setup

1. **Environment** — start from `src/.env.microservice-example`:
   - `GATEWAY_HMAC_SECRET` must match the gateway secret (required for signed requests).
   - Main DB: `DB_CONNECTION=main`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`,
     `DB_PASSWORD` (legacy `DB_NAME`/`USERNAME` still accepted).
   - Organization DB: `ORGANIZATION_DB_HOST`, `ORGANIZATION_DB_PORT`,
     `ORGANIZATION_DB_NAME`, `ORGANIZATION_DB_USERNAME`, `ORGANIZATION_DB_PASSWORD`.
     The database name is switched per request via `ResolveOrganization`.
   - Redis (`CACHE_STORE=redis`), queue (`QUEUE_CONNECTION=database`), AWS S3 credentials
     and buckets.
   - `php artisan ms:add-env` appends missing org DB / AWS keys without overwriting.

2. **Routing** in `bootstrap/app.php`:

   ```php
   ->withRouting(api: __DIR__.'/../routes/api.php')
   ```

3. **Middleware** in `bootstrap/app.php`:

   ```php
   $middleware->append(\Kesify\MicroserviceSkeleton\Http\Middleware\JsonResponse::class);
   $middleware->append(\Kesify\MicroserviceSkeleton\Http\Middleware\LanguageMiddleware::class);
   $middleware->append(\Kesify\MicroserviceSkeleton\Http\Middleware\ResolveOrganization::class);
   ```

   Registered route middleware aliases: `ResolveOrganization`, `LanguageMiddleware`,
   `JsonResponse`, `VerifyGatewaySignature`.

   Gateway-facing routes must use `VerifyGatewaySignature` (gateway requests carry no Bearer
   token, so do not add `auth:api`):

   ```php
   Route::group(['prefix' => 'your_prefix', 'middleware' => ['VerifyGatewaySignature']], function () {
       Route::post('/install', [\Kesify\MicroserviceSkeleton\Http\Controllers\MicroserviceController::class, 'install']);
   });
   ```

   The prefix must match `microservices.path` in the gateway database (without leading slash).

4. **Auth** in `config/auth.php`:
   - `api` guard: `driver => passport`, `provider => users`
   - `users` provider model: `Kesify\MicroserviceSkeleton\Models\User::class`

5. **Passport keys:** copy `oauth-public.key` and `oauth-private.key` from the gateway into
   `/storage`.

6. **Queue worker:** the install endpoint dispatches `RunMicroserviceInstallMigrations`
   (202 Accepted). Run `php artisan queue:work` in the microservice so main and organization
   migrations actually execute.

---

## Gateway integration at a glance

- Gateway signs requests with HMAC-SHA256 over a canonical `key=value\n` payload
  (`user_id`, `org_id`, `scopes`, `token_id`, `timestamp`, `method`, `path`, optional
  `body_sha256`) and sends `X-User-Id`, `X-Org-Id`, `X-Scopes`, `X-Token-Id`, `X-Timestamp`,
  `X-Signature`, plus `X-Body-SHA256` for raw JSON bodies.
- `VerifyGatewaySignature` validates signature, timestamp skew (60s by default) and body hash.
- `ResolveOrganization` resolves the organization from signed headers or, as fallback, the
  Redis token context `at:{sha256(bearer_token)}` and switches the `organization` DB connection.
- Organization metadata is cached for 300s under `org:meta:{orgId}`.

Full details, usage examples for all services/models, invariants and the agent verification
checklist are in [`AGENTS.md`](AGENTS.md).

---

## Commands

| Command | Description |
|---|---|
| `php artisan ms:add-env` | Add missing env variables to `.env` / `.env.example` |
| `php artisan organization:migrate` | Run (or `--rollback`) organization migrations for one/all orgs (`--organizationId=`, `--database=`, `--with-output`) |
| `php artisan organization:rollback` | Rollback organization migrations (`--organizationId=`, `--database=`, `--batch=`) |
| `php artisan organization:seed` | Seed organization database(s) (`--organizationId=`, `--database=`, `--class=`) |

---

## Tests

The package test suite is written with [Pest](https://pestphp.com) and uses
`orchestra/testbench` with in-memory SQLite connections (`main` and `organization`), fake
storage and mocked facades. No real HTTP, database or Redis access is required.

```bash
composer install
./vendor/bin/pest --colors=always
```

The same command runs in CI (`.github/workflows/pr-checks.yml`). Additional static checks:

```bash
find src -name '*.php' -print0 | xargs -0 -n1 php -l
composer validate --no-check-publish
```

Tests cover the signer/token helpers, services (organization, file storage, number ranges,
keys), gateway middleware (signature verification and organization resolution), the install
controller/job, models/enums and the service provider registration.

---

## License

This package is licensed under the [MIT License](LICENSE).

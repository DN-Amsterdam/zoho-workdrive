# ADR-002: Cache OAuth tokens and configure regional WorkDrive hosts

## Status
Accepted

## Date
2026-12-10

## Context

[ADR-001](ADR-001-s3-style-paths-for-workdrive-adapter.md) records the adapter's path model and WorkDrive file operations. It does not record how the adapter obtains and reuses OAuth access tokens, or how the OAuth, API, download and upload endpoints are configured independently.

ADR-001's statement that there is no cache between operations refers to path-to-resource resolution; it does not describe OAuth access-token caching.

`WorkDriveAdapter::fromConfig()` builds a `CachedSelfClient` from disk configuration. The token client uses Laravel's cache facade, while the adapter talks to distinct WorkDrive API, download and upload hosts. The README also documents the required Zoho scopes and regional environment variables.

The repository does not establish a precise chronology between ADR-001 and the implementation: ADR-001 and the related source changes are staged together. This record supplements ADR-001 with decisions visible in the current source, configuration and tests; it does not claim that those decisions were made after ADR-001.

## Decision

### 1. Reuse access tokens in Laravel's cache

`CachedSelfClient::generateAccessToken()` reads the token from Laravel's cache before refreshing. Its cache key is a SHA-256 hash of the OAuth base URL, client ID, client secret and refresh token, so different credentials or OAuth regions do not share cached tokens.

- On a cache miss, an atomic cache lock serializes refreshes for that key. The client checks the cache again after obtaining the lock before making a refresh request.
- The lock lasts 60 seconds, and a caller waits up to 10 seconds to acquire it.
- When `expires_in` is an integer, the cached lifetime subtracts the refresh request's elapsed time and a 60-second safety margin. Tokens with missing expiry information or no positive remaining lifetime are returned but not cached.
- A failed refresh is not cached; the cache lock is released through Laravel's lock callback lifecycle.

### 2. Configure each regional endpoint independently

`fromConfig()` accepts `oauth_base_url`, `base_url`, `download_base_url` and `upload_base_url`. The OAuth endpoint defaults to `https://accounts.zoho.com`; the adapter defaults to the US API, download and upload hosts. Regional configurations can override each host independently, because these services use different hostnames.

### 3. Treat OAuth scopes as grants on the refresh token

The README documents `ZOHO_SCOPE` for authorization and notes that downloads need `WorkDrive.files.READ` (or `WorkDrive.files.ALL`) together with `ZohoFiles.files.READ`. Changing the configured scope does not add a permission to an already-issued refresh token; authorization must be performed again when the grant is insufficient.

### 4. Verify behavior with local tests, not live-account claims

`CachedSelfClientTest` covers token reuse between client instances, separation by credentials, expiry handling, failed refreshes and a regional OAuth host. The adapter compliance test runs Flysystem's shared test suite against an in-memory WorkDrive fake. These tests do not establish behavior against a live Zoho account or every Laravel cache backend.

## Consequences

- Deployments must use a Laravel cache backend that supports atomic locks. Multi-server deployments need a shared cache for token reuse and refresh coordination.
- The cache contains bearer access tokens. Restrict access to the cache and protect its backend; the cache key itself is a hash of the credentials, not the credentials in plain text.
- Refresh requests are avoided while a valid cached token exists. A token response without usable expiry data is not cached, so subsequent calls can refresh again.
- Region configuration must keep the OAuth, API, download and upload hosts aligned with the account's data center. A 401 alone does not establish that the cause is a missing scope.
- Compatibility declarations are not consistent: the README says Laravel 8.x or higher and displays a Flysystem V2 badge, while `composer.json` requires `illuminate/cache` and `illuminate/http` `^13.0`, declares `league/flysystem` as `^^3.0`, and the compliance test utilities are on the 3.x line. Only Flysystem 3 compliance is exercised by the checked-in suite; the README claims do not establish compatibility with Laravel 8 or Flysystem 2.
- Automated HTTP behavior is tested with fakes. Cache behavior across distributed production workers and the documented Zoho API response details still require verification with the intended cache backend and, where needed, a test account.

## Follow-up

- Reconcile the Composer Flysystem constraint, the README's Flysystem V2 badge and Laravel 8+ claim, then verify the supported dependency matrix.
- Validate the cache-lock and token-refresh behavior with the production cache backend and a Zoho test account before treating those integrations as live-provider verified.

# Login / logout flow

This document walks through exactly what happens on the wire and in your database when a user logs
in with Reducates Account, what can go wrong, and how token refresh works afterwards.

## Sequence

```text
Browser                     Laravel app                          Reducates Account server
-------                     ------------                          ---------------
  |  GET /reducates-account/redirect        |                                     |
  |------------------------------->|                                     |
  |                                | generate state (32 random bytes)   |
  |                                | generate PKCE verifier + S256      |
  |                                | store both in the session          |
  |<-------------------------------|                                     |
  |  302 -> /oauth/authorize?response_type=code                       |
  |         &client_id&redirect_uri&scope=profile email                |
  |         &state&code_challenge&code_challenge_method=S256           |
  |----------------------------------------------------------------------->|
  |                                |                        user signs in |
  |                                |                        consent screen|
  |<-----------------------------------------------------------------------|
  |  302 -> https://your-app/reducates-account/callback?code=...&state=...        |
  |------------------------------->|                                     |
  |  GET /reducates-account/callback         |                                     |
  |                                | pull + forget state & verifier      |
  |                                | compare state (hash_equals)        |
  |                                | POST /oauth/token (code,           |
  |                                |      verifier, Basic auth)         |
  |                                |------------------------------------>|
  |                                |          access + refresh tokens   |
  |                                |<------------------------------------|
  |                                | GET /api/v1/userinfo (Bearer)      |
  |                                |------------------------------------>|
  |                                |          sub, name, email, ...     |
  |                                |<------------------------------------|
  |                                | resolver: link or provision user   |
  |                                | store tokens (encrypted)           |
  |                                | Auth::login + session regenerate   |
  |<-------------------------------|                                     |
  |  302 -> intended() or redirects.after_login                          |
```

## Routes

| Route | Name | Purpose |
| --- | --- | --- |
| `GET /reducates-account/redirect` | `reducates-account.login` | Starts the flow. Link your "Login with Reducates Account" button here (`<x-reducates-account::button />` does this for you). |
| `GET /reducates-account/callback` | `reducates-account.callback` | Handles the authorization server's redirect. |
| `GET /reducates-account/register` | `reducates-account.register` | Starts the flow at account registration (`prompt=create`). |
| `GET /reducates-account/silent` | `reducates-account.silent` | Signs in without a login page when the user already has a Reducates Account session (`prompt=none`). |
| `GET /reducates-account/error` | `reducates-account.error` | Shows why a login failed, with a link to try again. |
| `POST /reducates-account/logout` | `reducates-account.logout` | Local logout, token revocation, and by default the end of the Reducates Account session. Registered only when `routes.logout_enabled` is `true`. |

They run inside the `web` middleware group (configurable via `routes.middleware`), so the logout form
needs `@csrf`. The prefix is configurable via `routes.prefix`. The webhook and app launcher routes
are described in [webhooks.md](webhooks.md) and the [README](../README.md#app-launcher).

## Session keys

| Key | Written by | Lifetime |
| --- | --- | --- |
| `reducates-account-sso.error` | callback / middleware | Flash — one request, shown by the error page |

## Sign-ins under way

Each sign-in is kept on its own, not in the session. A browser that opens several tabs at once starts
one in every tab, often before it has a session, and all of them can finish.

| Where | What | Lifetime |
| --- | --- | --- |
| Your default cache store, under a hash of the state | PKCE verifier, page to return to, whether it is a silent check | 10 minutes, single use: pulled by the callback |
| Cookie `reducates_account_sso_flow_…`, one per sign-in, on the route prefix | The state, encrypted by Laravel's `EncryptCookies` | 10 minutes, cleared by the callback |

The cache store must be shared by all your web servers; `array` does not work. At most ten sign-ins
are kept per browser, and the oldest go first.

The callback *pulls* the entry, so a second visit to the callback URL (a refresh, a replayed
bookmark) can never complete the exchange and aborts with **419 Page Expired**. This is the
single-use guarantee for both the CSRF state and the PKCE verifier.

## What happens at each step

1. **Redirect.** A 32-byte random hex `state` and a PKCE verifier (64 random bytes, base64url) are
   generated and stored as described above; the user is redirected to `/oauth/authorize` with the S256
   code challenge — the verifier itself never leaves the server.
2. **Callback, authorization error.** If Reducates Account redirects back with an `error` query parameter
   (for example `error=access_denied` when the user rejected consent, or `access_denied` when an
   admin revoked the client), the callback flashes `error_description` (or `error`) to the
   `reducates-account-sso.error` session key and redirects to the route named by
   `redirects.on_error`. No exception is thrown; the error page shows the message.
3. **Callback, state mismatch.** Missing/unknown `state`, no cookie for it in this browser, or a
   non-matching comparison (constant-time via `hash_equals`) aborts with **419**. This is the CSRF
   defense for the flow.
4. **Token exchange.** The code + verifier are posted to `/oauth/token` with HTTP Basic client
   authentication. Transport failures (connection errors, 5xx) are retried with jittered backoff;
   `429` raises `RateLimited`; OAuth error responses raise typed exceptions
   (`TokenExchangeFailed`, `InvalidGrant`).
5. **Userinfo.** The access token is exchanged for claims at `/api/v1/userinfo`
   (`sub`, `name`, `picture`, `email`, `email_verified`, `updated_at`).
6. **Resolution.** The bound `UserResolver` (default: `DefaultUserResolver`) maps the identity to a
   local user inside a `lockForUpdate` transaction keyed on `reducates_account_sub`:
   - Existing active link → return the linked user, refresh the profile snapshot.
   - Existing link with status `suspended`/`deleted` → `AccountLinkageDenied`.
   - Stale link (local user deleted) → link row removed, continue as first login.
   - First login, email not verified (and `user.require_verified_email`) → `EmailNotVerified`.
   - First login, verified email matching an existing local user (case-insensitive on
     `user.email_column`) → auto-link when `user.auto_link_verified_email`, otherwise
     `AccountLinkageDenied`.
   - Otherwise → JIT-provision a local user from `user.attributes`.

   **`AccountLinkageDenied` (and its subclass `EmailNotVerified`) is handled gracefully**: the
   message is flashed to `reducates-account-sso.error` and the user is redirected to the route named by
   `redirects.on_error` — no 500, no leaked exception details.
7. **Login.** Tokens are persisted encrypted (see below), `Auth::login()` runs, the session ID is
   regenerated (session fixation defense), and the user lands on `redirect()->intended()` — i.e.
   the URL they originally tried to reach when redirected by `auth` middleware — falling back to
   the `redirects.after_login` path (`/home` by default).

## Logout

`POST /reducates-account/logout` (`reducates-account.logout`):

1. Looks up the user's `reducates_account_accounts` row.
2. Best-effort revokes the refresh token, then the access token, at `/oauth/revoke`. Failures
   (network, 4xx) are logged as warnings and swallowed — logout must never be blocked by the
   identity server being down.
3. Clears the locally stored tokens regardless of the revocation outcome.
4. Runs `Auth::logout()`, invalidates the session, and regenerates the CSRF token.
5. With `logout.global` (the default), redirects to `/oauth/logout` on the server with a signed
   request, which ends the Reducates Account session and returns the browser to
   `logout.post_logout_redirect_uri` when that address is registered on your client. Without it,
   redirects to the `redirects.after_logout` path (`/` by default).

The reverse direction reaches you as well: when the user signs out at Reducates Account, the
`user.signed_out` webhook tells your application, and a listener can end the local session. See
[webhooks.md](webhooks.md#back-channel-logout-usersigned_out). The security trade-offs, and the
`middleware.enforce_status` + webhooks pattern for immediate local kill-off, are discussed in
[security.md](security.md#session--token-lifetime).

## Token storage

The callback persists a `LinkedAccount` row (keyed uniquely on `reducates_account_sub`, morph-linked to
your user): profile snapshot, granted scopes, `access_token`, `refresh_token`, and
`access_expires_at`. Both token columns use Laravel's `encrypted` cast — at rest they are
ciphertext keyed to `APP_KEY`. Access tokens live roughly 15 minutes (`expires_in` is 900s by
default); refresh tokens are single-use and rotate on every refresh.

## Refreshing tokens

Call `TokenService::refresh()` when you need a live access token for an API call:

```php
use Illuminate\Support\Facades\Auth;
use ReducatesAccount\Sso\Exceptions\InvalidGrant;
use ReducatesAccount\Sso\Models\LinkedAccount;
use ReducatesAccount\Sso\Tokens\TokenService;

/** @var LinkedAccount $account */
$account = LinkedAccount::query()->forUser($user)->firstOrFail();

try {
    $tokens = app(TokenService::class)->refresh($account);
    // $tokens->accessToken is now valid for ~15 minutes; the stored row
    // was updated with the rotated refresh token.
} catch (InvalidGrant $exception) {
    // The refresh-token family was revoked (reused, expired, or revoked
    // server-side). The stored tokens have been cleared.
    // Contract: log the user out and start a new authorization flow.
    // NEVER retry the same grant — it will fail forever.
    Auth::logout();
    return redirect()->route('reducates-account.login');
}
```

The `invalid_grant` → **logout + re-login** contract is absolute: Reducates Account rotates the refresh
token on every use and revokes the whole family on reuse, so an `invalid_grant` response is
permanent for that token lineage. `TokenService::refresh()` already clears the stored tokens
before rethrowing, so the next login starts clean. See also
[security.md](security.md#replay--reuse-the-invalid_grant-contract) for why retrying the grant is harmful.

## Error display

Every user-facing failure path funnels into one convention — a flashed `reducates-account-sso.error`
message plus a redirect to the route named by `redirects.on_error`. By default that is the package's
own error page. To show the message on your login page instead, set `redirects.on_error` to the name
of that route and render the message there. Do not combine this with the
`reducates-account.exclusive` middleware on the same route: it sends guests on to Reducates Account
before they can read the message.

```blade
@if (session('reducates-account-sso.error'))
    <div class="alert alert-danger" role="alert">
        {{ session('reducates-account-sso.error') }}
    </div>
@endif

<x-reducates-account::button class="btn btn-primary" />
```

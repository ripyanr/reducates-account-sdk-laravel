# reducates-account/sdk

Laravel client SDK for [Reducates Account](https://github.com/ripyanr/reducates-account)
(`account.reducates.com`). Node and Next.js applications should use
[`@reducates-account/sdk`](https://github.com/ripyanr/reducates-account-sdk).

See [the upgrade and release guide](docs/upgrading.md) for the package-name migration.

[![run-tests](https://github.com/ripyanr/reducates-account-sdk-laravel/actions/workflows/run-tests.yml/badge.svg)](https://github.com/ripyanr/reducates-account-sdk-laravel/actions/workflows/run-tests.yml)
[![Packagist](https://img.shields.io/packagist/v/reducates-account/sdk.svg)](https://packagist.org/packages/reducates-account/sdk)

SDK for [Reducates Account](https://account.reducates.com), the Reducates identity provider: single
sign-on, tokens, webhooks, directory, and app launcher for Laravel 13 applications.

## Features

- **Login flow**: redirect → callback → local session login, with CSRF `state` and PKCE S256 enforced.
- **User resolution**: links or provisions local users keyed on the stable `sub` claim; auto-links
  verified emails; fully customizable resolver.
- **Token lifecycle**: encrypted at-rest storage, rotation-aware refresh (`invalid_grant` = logout,
  never retry), best-effort revocation on logout.
- **Webhooks**: HMAC-SHA256 signature verification, ±5 min replay window, event-id deduplication,
  Laravel events for user created/updated/suspended/reactivated/deleted, plus `user.signed_out`
  (back-channel logout).
- **Directory sync**: client-credentials M2M token with caching, cursor pagination,
  `DirectoryUserRetrieved` event stream, `reducates-account:directory:sync` command.
- **App launcher**: a Blade component listing the Reducates products the signed-in user can open.
- **Ops**: `reducates-account:check` diagnostics command, status middleware, exclusive-SSO middleware.
- **Octane-ready**: no static state; tokens in encrypted columns; machine tokens in your cache store.

## Requirements

- PHP 8.3+
- Laravel 13
- A confidential Reducates Account client (client id/secret + registered redirect URI)

## Installation

```bash
composer require reducates-account/sdk
php artisan vendor:publish --tag=reducates-account-sso-migrations
php artisan migrate
```

The service provider and `ReducatesAccount` facade are auto-discovered. The package merges its own
defaults, so publish the other files only when you change them:

```bash
php artisan vendor:publish --tag=reducates-account-sso-config   # settings without an env var
php artisan vendor:publish --tag=reducates-account-sso-views    # login button, launcher and error page
```

## Quickstart

1. **Register your application** with the Reducates Account admin: name, logo, redirect URI
   `https://your-app/reducates-account/callback`, scopes `profile email`, client type *confidential*.
   You receive a client id and secret.

2. **Set the environment variables.** All four are required:

   ```env
   REDUCATES_ACCOUNT_SSO_SERVER_URL=https://account.reducates.com
   REDUCATES_ACCOUNT_SSO_CLIENT_ID=your-client-id
   REDUCATES_ACCOUNT_SSO_CLIENT_SECRET=your-client-secret
   REDUCATES_ACCOUNT_SSO_REDIRECT_URI=https://your-app/reducates-account/callback
   ```

   Point the server URL at another HTTPS address to use a staging or private instance.

3. **Add the login button** to your login page:

   ```blade
   <x-reducates-account::button class="btn btn-primary" />
   ```

   The first login links the identity to the local user with the same verified email, or creates
   one. To decide this yourself, see [Custom resolver](docs/configuration.md#custom-resolver).

4. **Add a logout form.** The route accepts `POST` only:

   ```blade
   <form method="POST" action="{{ route('reducates-account.logout') }}">
       @csrf
       <button type="submit">Log out</button>
   </form>
   ```

   It revokes the stored tokens, ends the local session, then ends the Reducates Account session
   too. Set `logout.global` to `false` in the config to end only the local session.

5. **Verify the setup:**

   ```bash
   php artisan reducates-account:check
   ```

   It checks the configuration, the callback route, the tables and the connection to the server,
   and prints a hint for each check that fails. A failed check gives a non-zero exit code, so you
   can run it in a deploy pipeline.

A login that fails (consent rejected, email not verified, account suspended) ends on the package's
error page. To show the message on your own page instead, see
[Error display](docs/login-flow.md#error-display).

### Make SSO the only way in

Append both middleware to your `web` group:

```php
// bootstrap/app.php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->web(append: [
        \ReducatesAccount\Sso\Http\Middleware\RedirectAuthRoutesToSso::class,
        \ReducatesAccount\Sso\Http\Middleware\EnsureReducatesAccountActive::class,
    ]);
})
```

and enable status enforcement in `config/reducates-account-sso.php` (there is no env var for this key):

```php
'middleware' => ['enforce_status' => true],
```

A suspension on the server reaches your application through [webhooks](docs/webhooks.md), so enable
those as well.

## Middleware and commands

| Middleware alias | Behavior |
| --- | --- |
| `reducates-account.active` | With `middleware.enforce_status`, logs out users whose linked account is suspended or deleted. Requests without a session get a `401`. Guests and local users without a link pass. |
| `reducates-account.exclusive` | Sends guests from your local login, register and password routes (`exclusive.routes`) to Reducates Account. |
| `reducates-account.silent` | Signs in guests who already have a Reducates Account session, without showing a login page. |

| Command | Purpose |
| --- | --- |
| `reducates-account:check` | Diagnose configuration, database and connectivity. |
| `reducates-account:directory:sync {--since=}` | Walk the user directory, in full or from a point in time. See [Directory sync](docs/directory-sync.md). |
| `reducates-account:prune-webhooks {--days=30}` | Delete old webhook records. Schedule it daily. |

The routes are listed in [Login/logout flow](docs/login-flow.md#routes), the events in
[Webhooks](docs/webhooks.md#events-dispatched). To call Reducates Account APIs as the user, see
[Refreshing tokens](docs/login-flow.md#refreshing-tokens).

## App launcher

A grid menu that lists the Reducates products the signed-in user can open. Reducates Account serves
the element, its icons and the product list; each application only answers whether a user has access.

1. Implement the access rule. Return the path to open, or `null` for no access:

```php
namespace App\Sso;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use ReducatesAccount\Sso\Contracts\LauncherAccess;

final class ProductLauncherAccess implements LauncherAccess
{
    public function pathFor(?Authenticatable $user, string $sub): ?string
    {
        // $user is null when this identity has not signed in here yet.
        return $user instanceof User && $user->canManageMail() ? '/admin' : null;
    }
}
```

2. Register it in `config/reducates-account-sso.php`. Without an `access` class the application is listed for
   nobody:

```php
'launcher' => [
    'access' => \App\Sso\ProductLauncherAccess::class,
],
```

3. Render the menu in your top bar:

```blade
<x-reducates-account::launcher />
```

The component renders nothing for guests or when no server URL is configured. It accepts a `nonce`
for the script tag and passes other attributes to its 40px wrapper.

`pathFor()` answers a server-to-server request, so there is no session or authenticated user. A
linked identity that is suspended or deleted here, or whose local user no longer exists (soft
deletes included), is denied before your class runs. The path must start with a single `/` and
contain no backslash or control characters.

| Route | Name | Caller |
| --- | --- | --- |
| `GET /reducates-account/launcher` | `reducates-account.launcher` | The element, with the user's session |
| `POST /reducates-account/launcher/access` | `reducates-account.launcher.access` | Reducates Account, signed with your client secret |

Both follow `routes.prefix` and are
controlled by `launcher.enabled`, not `routes.enabled`.

If your application loads the client credentials or server URL in a middleware (for example from
database settings), add it to **both** stacks. Keep the throttle entries when you override them:

```php
'launcher' => [
    'access' => \App\Sso\ProductLauncherAccess::class,
    'middleware' => ['web', \App\Http\Middleware\HydrateSsoConfig::class, 'throttle:60,1'],
    'access_middleware' => [\App\Http\Middleware\HydrateSsoConfig::class, 'throttle:600,1,launcher-access'],
],
```

The third throttle argument gives the probe its own counter. Without it, Laravel counts probes and
webhooks from the Reducates Account address together.

With a Content Security Policy, allow the Reducates Account origin in `script-src` and `img-src`.

## Troubleshooting

Start with `php artisan reducates-account:check`.

| Symptom | Cause and fix |
| --- | --- |
| `server.base_url is not configured` | `REDUCATES_ACCOUNT_SSO_SERVER_URL` is empty. It has no default. |
| `419` on the callback | The callback was refreshed or opened twice, or the sign-in took longer than ten minutes. State and PKCE verifier work once: start again from the login button. If it happens every time, check that the browser keeps the application's cookies and that the default cache store is shared by all web servers (not `array`). |
| Login ends on the error page | The page shows the reason, usually a rejected consent, an email that is not verified, or a suspended account. |
| `405` on logout | The logout route accepts `POST` only. Use a form with `@csrf`. |
| Webhooks answer `200` but nothing happens | A delivery that fails verification is dropped without an error status. The reason is in your application log: a wrong secret, or a clock more than 300 seconds off. |
| `check` fails on the server URL in local development | The command accepts only `https://`, even when `REDUCATES_ACCOUNT_SSO_ALLOW_INSECURE` lets the login itself use `http://`. |
| `InvalidGrant` while refreshing a token | The grant was revoked. Log the user out and start a new login, never retry. |

## Documentation

- [Documentation index](docs/README.md)
- [Installation](docs/installation.md)
- [Configuration reference](docs/configuration.md)
- [Login/logout flow](docs/login-flow.md)
- [Webhooks](docs/webhooks.md)
- [Directory sync](docs/directory-sync.md)
- [Security model](docs/security.md)
- [Octane notes](docs/octane.md)
- [Upgrading](docs/upgrading.md)

## Security

If you discover a security vulnerability, please review [docs/security.md](docs/security.md) and
report it privately using this repository's *Report a vulnerability* feature (the **Security**
tab → **Report a vulnerability**, i.e. [GitHub private security advisories](https://docs.github.com/en/code-security/security-advisories/guidance-on-reporting-and-writing-information-about-vulnerabilities/privately-reporting-a-security-vulnerability)) — do not open a public issue.

## License

The MIT License (MIT). See [LICENSE](LICENSE) for more information.
This client library is MIT-licensed. The Reducates Account identity server
and the other Reducates product repositories are proprietary.

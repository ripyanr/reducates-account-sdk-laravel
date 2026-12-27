<?php

namespace ReducatesAccount\Sso\Flow;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Keeps the sign-ins that are under way, each on its own.
 *
 * A browser that opens several tabs at once starts a sign-in in every one of
 * them, often before it has a session. A single place in the session would
 * leave at most the last of them able to finish. So the flow is in the cache
 * under its state, and a cookie named after that state ties it to the browser.
 */
final class LoginFlowStore
{
    public const COOKIE_PREFIX = 'reducates_account_sso_flow_';

    public const TTL_SECONDS = 600;

    /** Under way in one browser. The oldest go first, or the cookies would outgrow the request header. */
    private const MAX_FLOWS = 10;

    public function __construct(
        private readonly Repository $cache,
    ) {}

    /**
     * Remembers the flow and returns the cookies for the redirect.
     *
     * @return list<Cookie>
     */
    public function put(Request $request, LoginFlow $flow): array
    {
        $this->cache->put($this->cacheKey($flow->state), [
            'verifier' => $flow->verifier,
            'silent' => $flow->silent,
            'return_to' => $flow->returnTo,
        ], self::TTL_SECONDS);

        $names = array_values(array_filter(
            array_map(strval(...), $request->cookies->keys()),
            static fn (string $name): bool => str_starts_with($name, self::COOKIE_PREFIX),
        ));

        // A browser sends the oldest cookie first.
        $surplus = array_slice($names, 0, max(0, count($names) - self::MAX_FLOWS + 1));

        return [
            ...array_map(fn (string $name): Cookie => $this->cookie($request, $name, '', time() - 3600), $surplus),
            $this->cookie($request, $this->cookieName($flow->state), $flow->state, time() + self::TTL_SECONDS),
        ];
    }

    /**
     * The flow this callback belongs to, once: null when another browser
     * started it, when it is too old, or when it was finished before.
     */
    public function pull(Request $request): ?LoginFlow
    {
        $state = $request->query('state');

        if (! is_string($state) || $state === '') {
            return null;
        }

        $known = $request->cookie($this->cookieName($state));

        if (! is_string($known) || ! hash_equals($known, $state)) {
            return null;
        }

        $stored = $this->cache->pull($this->cacheKey($state));

        if (! is_array($stored) || ! is_string($stored['verifier'] ?? null)) {
            return null;
        }

        $returnTo = $stored['return_to'] ?? null;

        return new LoginFlow(
            $state,
            $stored['verifier'],
            ($stored['silent'] ?? false) === true,
            is_string($returnTo) && $returnTo !== '' ? $returnTo : null,
        );
    }

    public function forgetCookie(Request $request, LoginFlow $flow): Cookie
    {
        return $this->cookie($request, $this->cookieName($flow->state), '', time() - 3600);
    }

    private function cookieName(string $state): string
    {
        return self::COOKIE_PREFIX.substr(hash('sha256', $state), 0, 16);
    }

    private function cacheKey(string $state): string
    {
        return 'reducates-account-sso:flow:'.hash('sha256', $state);
    }

    private function cookie(Request $request, string $name, string $value, int $expires): Cookie
    {
        $path = $request->getBasePath().'/'.trim((string) config('reducates-account-sso.routes.prefix', 'reducates-account'), '/');

        return new Cookie($name, $value, $expires, $path, null, $request->isSecure(), true, false, Cookie::SAMESITE_LAX);
    }
}

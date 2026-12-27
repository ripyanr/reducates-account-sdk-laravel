<?php

namespace ReducatesAccount\Sso\Flow;

/**
 * One sign-in that is under way.
 */
final readonly class LoginFlow
{
    public function __construct(
        public string $state,
        public string $verifier,
        public bool $silent = false,
        public ?string $returnTo = null,
    ) {}
}

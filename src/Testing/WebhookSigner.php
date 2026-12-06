<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Testing;

use AlsoAsked\Api\Internal\Stub;

/**
 * Signs webhook bodies for tests of your own webhook handler. Never use it outside tests.
 */
final class WebhookSigner
{
    private function __construct() {}

    /**
     * Return the headers AlsoAsked would send with a body: the timestamp and the signature.
     *
     * @param string   $rawBody    the body to sign, for example sampleBody()
     * @param string   $signingKey a test signing key
     * @param null|int $timestamp  Unix seconds; default now. Use an old one to test the tolerance
     *
     * @return array<string, string>
     */
    public static function sign(
        string $rawBody,
        #[\SensitiveParameter]
        string $signingKey,
        ?int $timestamp = null,
    ): array {
        Stub::notImplemented();
    }

    /**
     * A sample v1.1 webhook body for a complete search, to sign in tests.
     */
    public static function sampleBody(): string
    {
        Stub::notImplemented();
    }
}

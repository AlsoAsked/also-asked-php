<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Testing;

use AlsoAsked\Api\Internal\Operation\WebhookVerifier;
use AlsoAsked\Api\Internal\Time\SystemClock;

/**
 * Signs webhook bodies for tests of your own webhook handler. Never use it outside tests.
 */
final class WebhookSigner
{
    // phpcs:disable Generic.Files.LineLength -- one JSON document on one line
    private const SAMPLE_BODY = <<<'JSON'
        {"event_id":"4Jk2mQ9xVb7NzR1cT8yHp3LdWs6FgE0a","event_type":"search_succeeded","environment":"sandbox","id":"9J1VrsN0ku2E6xW8M5Xh3zylpfZgIcba","language":"en","region":"gb","latitude":null,"longitude":null,"status":"success","deleted":false,"depth":2,"cached":false,"created_at":"2026-12-01T12:00:00+00:00","updated_at":"2026-12-01T12:00:10+00:00","cached_at":null,"queries":[{"term":"when to plant broad beans","status":"success","language_fallback":false,"region_fallback":false,"results":[{"question":"When should broad beans be planted?","position":[1],"answer_excerpt":"Broad beans can be planted out from mid-April to mid-May.","answer_href":"https://example.com/broad-beans","answer_page_title":"Broad beans","ai_overview":false,"ai_overview_hrefs":[],"ai_overview_page_titles":[],"results":[]}]}]}
        JSON;
    // phpcs:enable Generic.Files.LineLength

    private function __construct() {}

    /**
     * Return the headers AlsoAsked would send with a body: the timestamp and the signature.
     *
     * ```php
     * use AlsoAsked\Api\Testing\WebhookSigner;
     * use AlsoAsked\Api\Webhooks;
     *
     * $body = WebhookSigner::sampleBody();
     * $headers = WebhookSigner::sign($body, 'a-test-signing-key');
     * $event = Webhooks::verify($body, $headers, 'a-test-signing-key');
     * ```
     *
     * @param string $rawBody the body to sign, for example sampleBody()
     * @param string $signingKey a test signing key
     * @param null|int $timestamp Unix seconds; default now. Use an old one to test the tolerance
     *
     * @return array{'x-alsoasked-timestamp': string, 'x-alsoasked-signature': string}
     */
    public static function sign(
        string $rawBody,
        #[\SensitiveParameter]
        string $signingKey,
        ?int $timestamp = null,
    ): array {
        $stamp = (string) ($timestamp ?? (int) (new SystemClock())->now());

        return [
            'x-alsoasked-timestamp' => $stamp,
            'x-alsoasked-signature' => WebhookVerifier::signature($rawBody, $signingKey, $stamp),
        ];
    }

    /**
     * A sample v1.1 webhook body for a complete search, to sign in tests.
     *
     * ```php
     * $body = \AlsoAsked\Api\Testing\WebhookSigner::sampleBody();
     * ```
     */
    public static function sampleBody(): string
    {
        return self::SAMPLE_BODY;
    }
}

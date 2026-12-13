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
        {"event_id":"k3N8y7xBDvJMlXgy19pzKr14jGZamoQg","event_type":"search_succeeded","environment":"live","id":"k3N8y7xBDvJMlXgY6JpzKr14jGZamoQg","language":"en","region":"gb","latitude":51.5072,"longitude":-0.1276,"status":"success","deleted":false,"depth":3,"cached":false,"created_at":"2026-12-01T12:00:00+00:00","updated_at":"2026-12-01T12:00:21+00:00","cached_at":null,"queries":[{"term":"When to plant out broad beans?","status":"success","language_fallback":false,"region_fallback":false,"results":[{"question":"When to plant out broad beans?","position":[1],"answer_excerpt":"An answer to the question When to plant out broad beans?","answer_href":"https:\/\/example.com\/broad-beans\/r1","answer_page_title":"When to plant out broad beans? - Example Gardening","ai_overview":true,"ai_overview_hrefs":["https:\/\/example.com\/broad-beans\/r1","https:\/\/example.org\/beans"],"ai_overview_page_titles":["When to plant out broad beans? - Example Gardening","Beans - Example Org"],"results":[{"question":"When can I transplant broad beans?","position":[1,1],"answer_excerpt":"An answer to the question When can I transplant broad beans?","answer_href":"https:\/\/example.com\/broad-beans\/r1-1","answer_page_title":"When can I transplant broad beans? - Example Gardening","ai_overview":false,"ai_overview_hrefs":null,"ai_overview_page_titles":null,"results":[{"question":"Do you get a second crop of broad beans?","position":[1,1,1],"answer_excerpt":"An answer to the question Do you get a second crop of broad beans?","answer_href":"https:\/\/example.com\/broad-beans\/r1-1-1","answer_page_title":"Do you get a second crop of broad beans? - Example Gardening","ai_overview":false,"ai_overview_hrefs":null,"ai_overview_page_titles":null,"results":[]},{"question":"What not to plant with broad beans?","position":[1,1,2],"answer_excerpt":"An answer to the question What not to plant with broad beans?","answer_href":"https:\/\/example.com\/broad-beans\/r1-1-2","answer_page_title":"What not to plant with broad beans? - Example Gardening","ai_overview":false,"ai_overview_hrefs":null,"ai_overview_page_titles":null,"results":[]}]},{"question":"Do broad beans need to be dried before planting?","position":[1,2],"answer_excerpt":"An answer to the question Do broad beans need to be dried before planting?","answer_href":"https:\/\/example.com\/broad-beans\/r1-2","answer_page_title":"Do broad beans need to be dried before planting? - Example Gardening","ai_overview":false,"ai_overview_hrefs":null,"ai_overview_page_titles":null,"results":[]}]},{"question":"How deep do you plant broad beans?","position":[2],"answer_excerpt":"An answer to the question How deep do you plant broad beans?","answer_href":"https:\/\/example.com\/broad-beans\/r2","answer_page_title":"How deep do you plant broad beans? - Example Gardening","ai_overview":false,"ai_overview_hrefs":null,"ai_overview_page_titles":null,"results":[{"question":"Can you plant broad beans too deep?","position":[2,1],"answer_excerpt":"An answer to the question Can you plant broad beans too deep?","answer_href":"https:\/\/example.com\/broad-beans\/r2-1","answer_page_title":"Can you plant broad beans too deep? - Example Gardening","ai_overview":false,"ai_overview_hrefs":null,"ai_overview_page_titles":null,"results":[]}]}]}]}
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
     * A sample v1.1 webhook body to sign in tests: the recorded `search_succeeded` event of a complete depth-3 search.
     *
     * It is the live environment's event for search `k3N8y7xBDvJMlXgY6JpzKr14jGZamoQg`, byte for byte the
     * conformance contract's recorded body, so it verifies and decodes like a real delivery.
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

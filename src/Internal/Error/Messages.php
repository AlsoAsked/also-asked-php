<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Error;

use AlsoAsked\Api\Exception\RateLimitException;
use AlsoAsked\Api\Internal\Defaults;
use AlsoAsked\Api\Internal\Http\Response;
use AlsoAsked\Api\Internal\Time\Moment;

/**
 * The message text of the SDK's own errors, in PHP's call forms, as the contract's "Messages" sections word them.
 *
 * @internal
 */
final class Messages
{
    private function __construct() {}

    /**
     * The `performSearch()` call that fetches a search again by its idempotency key.
     */
    public static function performWithKey(string $key): string
    {
        return 'performSearch($terms, new SearchOptions(idempotencyKey: "'.$key.'"))';
    }

    /**
     * A count of attempts, as `1 attempt` or `3 attempts`.
     */
    public static function attempts(int $attempts): string
    {
        return $attempts === 1 ? '1 attempt' : "{$attempts} attempts";
    }

    /**
     * The first characters of a body, cut at a code point and with invalid bytes replaced.
     */
    public static function excerpt(string $body, #[\SensitiveParameter] string $apiKey = ''): string
    {
        if ($apiKey !== '') {
            $body = \str_replace($apiKey, '[redacted]', $body);
        }
        // Four bytes per code point is the most there is, and a cut inside a character becomes U+FFFD.
        $head = \substr($body, 0, Defaults::BODY_EXCERPT_LENGTH * 4);
        $encoded = \json_encode($head, JSON_INVALID_UTF8_SUBSTITUTE);
        $decoded = \json_decode(\is_string($encoded) ? $encoded : '""', false);
        $text = \is_string($decoded) ? $decoded : '';

        return \preg_match('/^.{0,'.Defaults::BODY_EXCERPT_LENGTH.'}/su', $text, $match) === 1 ? $match[0] : '';
    }

    /**
     * What a search that may exist asks of the caller: resend the call with its key.
     */
    public static function outcomeUnknown(UnknownOutcome $unknown, CallFacts $facts): string
    {
        $detail = '. The search may have been created and charged.';
        $lead = 'To get it without paying twice, call';
        if ($facts->lastResponseConflict) {
            $minutes = Defaults::IDEMPOTENCY_KEY_CLAIM_TIMEOUT / 60;
            $detail = ': another request is still using the idempotency key. '
                .'The search may have been created and charged. '
                ."The key becomes usable again within {$minutes} minutes.";
            $lead = 'To get the search without paying twice, call';
        }
        $retention = new \DateInterval('PT'.Defaults::IDEMPOTENCY_KEY_RETENTION.'S');
        $retryBefore = $unknown->firstSentAt->add($retention);

        return 'No usable response from POST /search after '.self::attempts($facts->attempts).$detail.' '.$lead.' '
            .self::performWithKey($unknown->key).' again before '.Moment::rfc3339($retryBefore)
            .', with the same terms in the same order and the same options.'.$facts->identity->suffix();
    }

    /**
     * What a search that is still running asks of the caller: wait for it, don't perform it again.
     */
    public static function waitTimeout(string $searchId, ?RequestIdentity $identity): string
    {
        $message = "Search {$searchId} is still running. Call waitForSearch(\"{$searchId}\") to keep waiting; "
            ."don't perform it again.";
        if ($identity === null) {
            return $message.' No request was sent, GET /search/'.\rawurlencode($searchId).'.';
        }

        return $message.$identity->suffix();
    }

    /**
     * A search that the API reports as deleted in the response to its own `POST /search`.
     */
    public static function deletedOnStart(string $searchId, RequestIdentity $identity): string
    {
        return "Search {$searchId} was deleted. Perform a new search with a new idempotencyKey.".$identity->suffix();
    }

    /**
     * A search that was deleted while the call polled it.
     */
    public static function deletedWhileWaiting(string $searchId, RequestIdentity $identity): string
    {
        return "Search {$searchId} was deleted while waiting for it. Perform a new search to get results."
            .$identity->suffix();
    }

    /**
     * A 2xx body that doesn't decode; after an attempt of unknown outcome it also asks for the resend with the key.
     *
     * @param null|string $resendKey the key of a search that may exist, or null when none can
     * @param null|string $encoding the `Content-Encoding` the SDK can't decode, which explains the failure
     */
    public static function decodeFailure(
        int $status,
        RequestIdentity $identity,
        ?string $resendKey,
        ?string $encoding,
    ): string {
        $reason = $encoding === null ? '' : " This runtime can't decode its content encoding '{$encoding}'.";
        if ($resendKey === null) {
            return "The AlsoAsked API returned HTTP {$status} with a body that doesn't decode."
                .$reason.$identity->suffix();
        }

        $hours = Defaults::IDEMPOTENCY_KEY_RETENTION / 3600;

        return "POST /search returned {$status} with a body that doesn't decode, "
            .'after an attempt whose outcome was unknown. '
            .'The search may have been created and charged. To get it without paying twice, call '
            .self::performWithKey($resendKey)
            .' again within '.$hours.' hours of the first attempt, '
            .'with the same terms in the same order and the same options.'
            .$reason.$identity->suffix();
    }

    /**
     * A redirect, which the SDK never follows.
     */
    public static function redirect(?string $location, RequestIdentity $identity): string
    {
        $text = $location === null
            ? 'The API redirected without a Location header; redirects are never followed.'
            : "The API redirected to {$location}; redirects are never followed.";

        return $text.$identity->suffix();
    }

    /**
     * No response arrived, or its body broke, after the retries.
     */
    public static function noResponse(RequestIdentity $identity): string
    {
        return 'No response from the AlsoAsked API.'.$identity->suffix();
    }

    /**
     * An attempt that timed out, after the retries.
     */
    public static function timeout(RequestIdentity $identity): string
    {
        return 'The request timed out.'.$identity->suffix();
    }

    /**
     * The caller's deadline passing before any response arrived, or before the first request could be sent.
     */
    public static function deadlineTimeout(RequestIdentity $identity, int $attempts): string
    {
        return "The call's deadline passed before a response arrived."
            .($attempts === 0 ? $identity->notSent() : $identity->suffix());
    }

    /**
     * What a search that `performSearch()` created asks of the caller after a poll failed: wait for it again.
     */
    public static function searchKnown(string $searchId): string
    {
        return "Search {$searchId} was created. To keep waiting for it, call waitForSearch(\"{$searchId}\"); "
            ."don't perform it again.";
    }

    /**
     * The message of an error response, with the sentence about waiting and the request IDs.
     *
     * @param Classification $classified the response's class and, when typed, its message
     */
    public static function forResponse(
        Classification $classified,
        Response $response,
        ?float $retryAfter,
        RequestIdentity $identity,
        #[\SensitiveParameter]
        string $apiKey = '',
    ): string {
        $class = $classified->class;
        $typedMessage = $classified->message;

        return ($typedMessage ?? self::untyped($response, $retryAfter, $apiKey))
            .self::waitSentence($class, $typedMessage, $response, $retryAfter)
            .$identity->suffix();
    }

    /**
     * The message of an error response that has no typed body: Cloudflare's, an HTML page, an empty body.
     */
    public static function untyped(
        Response $response,
        ?float $retryAfter,
        #[\SensitiveParameter]
        string $apiKey = '',
    ): string {
        if ($response->unsupportedEncoding !== null) {
            $encoding = self::scrub($response->unsupportedEncoding, $apiKey);

            return "The response used the Content-Encoding '{$encoding}', "
                ."which this SDK can't decode.";
        }
        $body = $response->errorBody();
        if ($body->hasNumericStatus()) {
            return self::cloudflare($response, $retryAfter, $apiKey);
        }
        $message = $body->string('message');

        return $message === null ? self::bySituation($response, $apiKey) : self::scrub($message, $apiKey);
    }

    /**
     * The sentence about when to retry that follows a rate-limit message.
     *
     * @param class-string $class
     */
    private static function waitSentence(
        string $class,
        ?string $typedMessage,
        Response $response,
        ?float $retryAfter,
    ): string {
        if ($class !== RateLimitException::class) {
            return '';
        }
        if ($typedMessage === null && self::statesWait($response, $retryAfter)) {
            return '';
        }
        if ($retryAfter === null) {
            return ' The response had no Retry-After; wait before retrying.';
        }

        return ' Retry after '.(int) \ceil($retryAfter).' seconds.';
    }

    /**
     * Whether the untyped message already says when to retry: a Cloudflare 429 with a Retry-After.
     */
    private static function statesWait(Response $response, ?float $retryAfter): bool
    {
        return $response->status === 429 && $retryAfter !== null && $response->errorBody()->hasNumericStatus();
    }

    /**
     * Cloudflare's own error body: its error code and Ray ID, and the wait of a 429.
     */
    private static function cloudflare(
        Response $response,
        ?float $retryAfter,
        #[\SensitiveParameter]
        string $apiKey = '',
    ): string {
        $body = $response->errorBody();
        $code = self::scrub($body->scalarText('error_code') ?? 'unknown', $apiKey);
        $ray = self::scrub($response->observedRayId() ?? 'unknown', $apiKey);
        $text = "Cloudflare returned error {$code} ({$response->status}). Ray ID {$ray}.";
        if ($response->status !== 429 || $retryAfter === null) {
            return $text;
        }

        return $text.' Retry after '.(int) \ceil($retryAfter).' seconds.';
    }

    /**
     * The message for a response that names nothing: by its status and what its content type says.
     */
    private static function bySituation(Response $response, #[\SensitiveParameter] string $apiKey = ''): string
    {
        $status = $response->status;
        $rawContentType = $response->contentType();
        $contentType = $rawContentType === null ? null : self::scrub($rawContentType, $apiKey);
        if ($status === 404 || $status === 405) {
            return "The AlsoAsked API didn't send this {$status} response. Check the base URL and the HTTP method.";
        }
        if ($status === 403) {
            return "The request was blocked before it reached the AlsoAsked API ({$status}, "
                .($contentType ?? 'no content type').').';
        }
        if ($contentType === null) {
            return "The AlsoAsked API returned {$status} with an empty body.";
        }

        return "The AlsoAsked API returned {$status} with a {$contentType} body.";
    }

    /**
     * The text with every occurrence of the API key replaced.
     */
    private static function scrub(string $text, string $apiKey): string
    {
        return $apiKey === '' ? $text : \str_replace($apiKey, '[redacted]', $text);
    }
}

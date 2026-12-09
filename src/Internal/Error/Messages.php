<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Error;

use AlsoAsked\Api\Internal\Defaults;

/**
 * The message text of the SDK's own errors, in PHP's call forms.
 *
 * @internal
 */
final class Messages
{
    private function __construct() {}

    /**
     * RFC 3339 in UTC to the second.
     */
    public static function moment(float $timestamp): string
    {
        $date = (new \DateTimeImmutable('@'.(int) \floor($timestamp)));

        return $date->format('Y-m-d\TH:i:s\Z');
    }

    public static function rfc3339(\DateTimeInterface $moment): string
    {
        return \DateTimeImmutable::createFromInterface($moment)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    public static function performWithKey(string $key): string
    {
        return 'performSearch($terms, new SearchOptions(idempotencyKey: "'.$key.'"))';
    }

    public static function attempts(int $attempts): string
    {
        return $attempts === 1 ? '1 attempt' : "{$attempts} attempts";
    }

    public static function excerpt(string $body): string
    {
        // Four bytes per code point is the most there is, and a cut inside a character becomes U+FFFD.
        $head = \substr($body, 0, Defaults::BODY_EXCERPT_LENGTH * 4);
        $encoded = \json_encode($head, JSON_INVALID_UTF8_SUBSTITUTE);
        $decoded = \json_decode(\is_string($encoded) ? $encoded : '""', false);
        $text = \is_string($decoded) ? $decoded : '';

        return \preg_match('/^.{0,'.Defaults::BODY_EXCERPT_LENGTH.'}/su', $text, $match) === 1 ? $match[0] : '';
    }

    public static function outcomeUnknown(
        ?string $key,
        \DateTimeImmutable $firstSentAt,
        bool $conflict,
        int $attempts,
        RequestIdentity $identity,
    ): string {
        $retryBefore = $firstSentAt->add(new \DateInterval('PT24H'));
        if ($conflict) {
            $detail = ': another request is still using the idempotency key. The search may have been created and charged. '
                .'The key becomes usable again within 6 minutes.';
            $lead = 'To get the search without paying twice, call';
        } else {
            $detail = '. The search may have been created and charged.';
            $lead = 'To get it without paying twice, call';
        }

        return 'No usable response from POST /search after '.self::attempts($attempts).$detail.' '.$lead.' '
            .self::performWithKey($key ?? '').' again before '.self::rfc3339($retryBefore)
            .', with the same terms in the same order and the same options.'.$identity->suffix();
    }

    public static function waitTimeout(string $searchId, ?RequestIdentity $identity): string
    {
        return "Search {$searchId} is still running. Call waitForSearch(\"{$searchId}\") to keep waiting; don't perform it again."
            .($identity?->suffix() ?? '');
    }

    public static function deleted(string $searchId, RequestIdentity $identity, bool $whileWaiting): string
    {
        $text = $whileWaiting
            ? "Search {$searchId} was deleted while waiting for it. Perform a new search to get results."
            : "Search {$searchId} was deleted. Perform a new search with a new idempotencyKey.";

        return $text.$identity->suffix();
    }

    public static function decodeFailure(int $status, RequestIdentity $identity, ?string $resendKey, ?string $encoding): string
    {
        $reason = $encoding === null ? '' : " This runtime can't decode its content encoding '{$encoding}'.";
        if ($resendKey !== null) {
            return "POST /search returned {$status} with a body that doesn't decode, after an attempt whose outcome was unknown. "
                .'The search may have been created and charged. To get it without paying twice, call '
                .self::performWithKey($resendKey)
                .' again within 24 hours of the first attempt, with the same terms in the same order and the same options.'
                .$reason.$identity->suffix();
        }

        return "The AlsoAsked API returned HTTP {$status} with a body that doesn't decode.".$reason.$identity->suffix();
    }
}

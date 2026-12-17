<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Operation;

use AlsoAsked\Api\Enum\WebhookVerificationReason;
use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Exception\WebhookMalformedBodyException;
use AlsoAsked\Api\Exception\WebhookVerificationException;
use AlsoAsked\Api\Internal\Decode\DecodeFailure;
use AlsoAsked\Api\Internal\Decode\WebhookEventHydrator;
use AlsoAsked\Api\Internal\Defaults;
use AlsoAsked\Api\Internal\Http\Headers;
use AlsoAsked\Api\Model\WebhookEvent;

/**
 * Verifies a webhook's headers, timestamp and signature against a clock, then parses the body.
 *
 * @internal
 */
final class WebhookVerifier
{
    /** The signature header and a webhook signing key are both 96 hexadecimal characters. */
    private const HEX96 = '/^[0-9a-fA-F]{96}$/D';

    /** The message of a signature that doesn't match when the key is a signing key. */
    private const MISMATCH = "The webhook signature doesn't match the body. The usual cause is a body that was parsed "
        .'and serialised again: verify the raw request body.';

    /** The message of a signature that doesn't match when the key doesn't look like a signing key. */
    private const MISMATCH_WITH_API_KEY = "The webhook signature doesn't match the body, and the signing key doesn't "
        .'look like a webhook signing key (96 hex characters); this looks like an API key.';

    private function __construct() {}

    /**
     * The signature AlsoAsked sends: HMAC-SHA384 of the raw body, a dot and the timestamp, in lowercase hex.
     */
    public static function signature(
        string $rawBody,
        #[\SensitiveParameter]
        string $signingKey,
        string $timestamp,
    ): string {
        $mac = \hash_init('sha384', HASH_HMAC, $signingKey);
        \hash_update($mac, $rawBody);
        \hash_update($mac, '.');
        \hash_update($mac, $timestamp);

        return \hash_final($mac);
    }

    /**
     * Check a webhook request's headers, timestamp, tolerance and signature, in the contract's order, and parse its
     * body.
     *
     * @param array<array-key, mixed> $headers the request headers, with any name casing
     * @param float $now the clock's Unix seconds
     *
     * @throws ConfigurationException
     * @throws WebhookMalformedBodyException
     * @throws WebhookVerificationException
     */
    public static function verify(
        string $rawBody,
        array $headers,
        #[\SensitiveParameter]
        string $signingKey,
        float $now,
    ): WebhookEvent {
        if (\preg_match('/^[\x21-\x7E](?:.*[\x21-\x7E])?$/sD', $signingKey) !== 1) {
            throw new ConfigurationException(
                'The webhook signing key is empty, or its first or last character is a space, a control character or '
                ."isn't printable ASCII.",
            );
        }
        [$timestamp, $signature] = self::signatureHeaders($headers);
        if (\abs($now - (float) $timestamp) > Defaults::WEBHOOK_TOLERANCE) {
            throw new WebhookVerificationException(
                'The webhook timestamp is more than '.Defaults::WEBHOOK_TOLERANCE.' seconds old or ahead.',
                WebhookVerificationReason::TimestampOutsideTolerance,
            );
        }
        self::checkSignature($rawBody, $signingKey, $timestamp, $signature);

        try {
            return WebhookEventHydrator::hydrate($rawBody);
        } catch (DecodeFailure $failure) {
            throw new WebhookMalformedBodyException(
                \str_contains($failure->getMessage(), 'API v1')
                    ? $failure->getMessage()
                    : 'The webhook body is authentic but empty, not a JSON object or can\'t be decoded.',
                $failure,
            );
        }
    }

    /**
     * The timestamp and signature headers of a request, which must be there and well formed.
     *
     * @param array<array-key, mixed> $headers
     *
     * @return array{0: string, 1: string} the timestamp and the signature
     *
     * @throws WebhookVerificationException
     */
    private static function signatureHeaders(array $headers): array
    {
        $timestamp = self::firstElement(Headers::lookup($headers, 'X-AlsoAsked-Timestamp'));
        $signature = self::firstElement(Headers::lookup($headers, 'X-AlsoAsked-Signature'));
        if ($timestamp === null || $signature === null) {
            throw new WebhookVerificationException(
                'The webhook signature or timestamp header is missing.',
                WebhookVerificationReason::MissingHeader,
            );
        }
        if (\preg_match('/^[0-9]{1,12}$/D', $timestamp) !== 1) {
            throw new WebhookVerificationException(
                "The webhook timestamp header isn't 1 to 12 ASCII digits.",
                WebhookVerificationReason::InvalidTimestamp,
            );
        }
        if (\preg_match(self::HEX96, $signature) !== 1) {
            throw new WebhookVerificationException(
                "The webhook signature header isn't 96 hexadecimal characters.",
                WebhookVerificationReason::InvalidSignatureFormat,
            );
        }

        return [$timestamp, $signature];
    }

    /**
     * The first element of a header value that joins several with commas, trimmed of spaces and tabs.
     *
     * It is null when the header is missing or empty after trimming, which counts as a missing header.
     */
    private static function firstElement(?string $value): ?string
    {
        $first = $value === null ? '' : \trim(\explode(',', $value, 2)[0], " \t");

        return $first === '' ? null : $first;
    }

    /**
     * Fail unless the signature header matches the body, naming the likely mistake when the key is not a signing key.
     *
     * @throws WebhookVerificationException
     */
    private static function checkSignature(
        string $rawBody,
        #[\SensitiveParameter]
        string $signingKey,
        string $timestamp,
        string $signature,
    ): void {
        if (\hash_equals(self::signature($rawBody, $signingKey, $timestamp), \strtolower($signature))) {
            return;
        }

        $keyIsSigningKey = \preg_match(self::HEX96, $signingKey) === 1;

        throw new WebhookVerificationException(
            $keyIsSigningKey ? self::MISMATCH : self::MISMATCH_WITH_API_KEY,
            WebhookVerificationReason::SignatureMismatch,
        );
    }
}

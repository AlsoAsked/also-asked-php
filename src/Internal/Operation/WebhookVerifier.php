<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Operation;

use AlsoAsked\Api\Enum\WebhookVerificationReason;
use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Exception\WebhookMalformedBodyException;
use AlsoAsked\Api\Exception\WebhookVerificationException;
use AlsoAsked\Api\Internal\Decode\DecodeFailure;
use AlsoAsked\Api\Internal\Decode\Decoder;
use AlsoAsked\Api\Internal\Defaults;
use AlsoAsked\Api\Model\WebhookEvent;

/**
 * Verifies a webhook's signature and timestamp against a clock, then parses the body.
 *
 * @internal
 */
final class WebhookVerifier
{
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
     * @param array<array-key, mixed> $headers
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
        if ($signingKey === '' || \trim($signingKey) !== $signingKey) {
            throw new ConfigurationException('The webhook signing key is empty or has leading or trailing whitespace.');
        }
        $timestamp = self::header($headers, 'X-AlsoAsked-Timestamp');
        $signature = self::header($headers, 'X-AlsoAsked-Signature');
        if ($timestamp === null || $signature === null) {
            throw new WebhookVerificationException('The webhook signature or timestamp header is missing.', WebhookVerificationReason::MissingHeader);
        }
        if (\preg_match('/^[0-9]{1,12}$/D', $timestamp) !== 1) {
            throw new WebhookVerificationException("The webhook timestamp header isn't 1 to 12 ASCII digits.", WebhookVerificationReason::InvalidTimestamp);
        }
        if (\preg_match('/^[0-9a-fA-F]{96}$/D', $signature) !== 1) {
            throw new WebhookVerificationException("The webhook signature header isn't 96 hexadecimal characters.", WebhookVerificationReason::InvalidSignatureFormat);
        }
        if (!\hash_equals(self::signature($rawBody, $signingKey, $timestamp), \strtolower($signature))) {
            throw new WebhookVerificationException(
                \preg_match('/^[0-9a-fA-F]{96}$/D', $signingKey) === 1
                    ? "The webhook signature doesn't match the body. The usual cause is a body that was parsed and serialised again: verify the raw request body."
                    : "The webhook signature doesn't match the body, and the signing key doesn't look like a webhook signing key (96 hex characters); this looks like an API key.",
                WebhookVerificationReason::SignatureMismatch,
            );
        }
        if (\abs($now - (float) $timestamp) > Defaults::WEBHOOK_TOLERANCE) {
            throw new WebhookVerificationException(
                'The webhook is authentic but its timestamp is more than 300 seconds old or ahead.',
                WebhookVerificationReason::TimestampOutsideTolerance,
            );
        }

        try {
            return Decoder::webhook($rawBody);
        } catch (DecodeFailure $failure) {
            throw new WebhookMalformedBodyException('The webhook body is authentic but empty, not a JSON object or can\'t be decoded.', $failure);
        }
    }

    /**
     * The first value of a header, found without regard to case and trimmed of spaces and tabs.
     *
     * @param array<array-key, mixed> $headers
     */
    private static function header(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (!\is_string($key) || \strcasecmp($key, $name) !== 0) {
                continue;
            }
            if (\is_array($value)) {
                $first = \array_key_first($value);
                $value = $first === null ? null : $value[$first];
            }

            return \is_string($value) ? \trim($value, " \t") : null;
        }

        return null;
    }
}

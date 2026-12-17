<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Enum\WebhookFormat;
use AlsoAsked\Api\Enum\WebhookVerificationReason;
use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Exception\WebhookMalformedBodyException;
use AlsoAsked\Api\Exception\WebhookVerificationException;
use AlsoAsked\Api\Internal\Operation\WebhookVerifier;
use AlsoAsked\Api\Testing\WebhookSigner;
use AlsoAsked\Api\Webhooks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(Webhooks::class)]
#[CoversClass(WebhookSigner::class)]
#[CoversClass(WebhookVerifier::class)]
final class WebhooksTest extends TestCase
{
    private const KEY = 'a4eada62142bd9a915beed71244e83bb7651c34e0d1d29f30c40ed07480134d41b3844904db156b903ec130d1cb0a5cf';

    public function testSignedSampleBodyVerifies(): void
    {
        $body = WebhookSigner::sampleBody();
        $headers = WebhookSigner::sign($body, self::KEY);

        $event = Webhooks::verify($body, $headers, self::KEY);

        self::assertSame('k3N8y7xBDvJMlXgy19pzKr14jGZamoQg', $event->eventId);
        self::assertTrue($event->format->is(WebhookFormat::V11));
        self::assertTrue($event->search->isComplete());
    }

    public function testHeaderNamesMatchInAnyCaseAndValuesInLists(): void
    {
        $body = WebhookSigner::sampleBody();
        $signed = WebhookSigner::sign($body, self::KEY);
        $headers = ['X-Alsoasked-Timestamp' => [' '.$signed['x-alsoasked-timestamp'].' '], 'X-AlsoAsked-Signature' => [$signed['x-alsoasked-signature']]];

        self::assertSame('search_succeeded', Webhooks::verify($body, $headers, self::KEY)->type?->value);
    }

    public function testAParsedAndSerialisedBodyIsASignatureMismatch(): void
    {
        $body = WebhookSigner::sampleBody();
        $headers = WebhookSigner::sign($body, self::KEY);
        $reserialised = \json_encode(\json_decode($body, true, 512, JSON_THROW_ON_ERROR), JSON_PRETTY_PRINT);

        try {
            Webhooks::verify((string) $reserialised, $headers, self::KEY);
            self::fail('The body was changed, so the signature must not match');
        } catch (WebhookVerificationException $error) {
            self::assertSame(WebhookVerificationReason::SignatureMismatch, $error->reason);
            self::assertStringContainsString('verify the raw request body', $error->getMessage());
        }
    }

    public function testTheToleranceKeepsTheClocksFraction(): void
    {
        $body = WebhookSigner::sampleBody();
        $headers = WebhookSigner::sign($body, self::KEY, 1_800_000_000 - 300);

        self::assertSame('success', WebhookVerifier::verify($body, $headers, self::KEY, 1_800_000_000.0)->search->status?->value);
        self::assertSame('success', WebhookVerifier::verify($body, $headers, self::KEY, 1_799_999_999.5)->search->status?->value);

        try {
            WebhookVerifier::verify($body, $headers, self::KEY, 1_800_000_000.5);
            self::fail('An event 300.5 s old is outside the tolerance');
        } catch (WebhookVerificationException $error) {
            self::assertSame(WebhookVerificationReason::TimestampOutsideTolerance, $error->reason);
            self::assertStringNotContainsString('authentic', \strtolower($error->getMessage()));
        }
    }

    public function testTheToleranceIsInclusiveAndSymmetric(): void
    {
        $body = WebhookSigner::sampleBody();
        foreach ([-300, 300] as $offset) {
            $headers = WebhookSigner::sign($body, self::KEY, 1_800_000_000 + $offset);
            self::assertSame('success', WebhookVerifier::verify($body, $headers, self::KEY, 1_800_000_000)->search->status?->value);
        }
        foreach ([-301, 301] as $offset) {
            $headers = WebhookSigner::sign($body, self::KEY, 1_800_000_000 + $offset);

            try {
                WebhookVerifier::verify($body, $headers, self::KEY, 1_800_000_000);
                self::fail("An offset of {$offset} seconds is outside the tolerance");
            } catch (WebhookVerificationException $error) {
                self::assertSame(WebhookVerificationReason::TimestampOutsideTolerance, $error->reason);
            }
        }
    }

    public function testAnAuthenticEmptyBodyIsMalformed(): void
    {
        $headers = WebhookSigner::sign('', self::KEY);

        $this->expectException(WebhookMalformedBodyException::class);
        Webhooks::verify('', $headers, self::KEY);
    }

    public function testAnAuthenticVersionOneBodyWithObjectQueriesIsMalformed(): void
    {
        $body = '{"id":"s-1","status":"success","queries":{"x":{"term":"a","results":[]}}}';
        $headers = WebhookSigner::sign($body, self::KEY);

        try {
            Webhooks::verify($body, $headers, self::KEY);
            self::fail('A version one body is malformed');
        } catch (WebhookMalformedBodyException $error) {
            self::assertStringContainsString('API v1', $error->getMessage());
        }
    }

    public function testAHeaderThatJoinsSeveralValuesWithACommaUsesTheFirst(): void
    {
        $body = WebhookSigner::sampleBody();
        $signed = WebhookSigner::sign($body, self::KEY);
        $headers = ['X-AlsoAsked-Timestamp' => $signed['x-alsoasked-timestamp'].', 1', 'X-AlsoAsked-Signature' => $signed['x-alsoasked-signature'].', '.\str_repeat('0', 96)];

        self::assertSame('search_succeeded', Webhooks::verify($body, $headers, self::KEY)->type?->value);
    }

    public function testABlankOrPaddedSigningKeyIsAConfigurationError(): void
    {
        foreach (['', ' ', self::KEY.' '] as $key) {
            try {
                Webhooks::verify('{}', [], $key);
                self::fail('A bad signing key must fail at once');
            } catch (ConfigurationException $error) {
                self::assertStringNotContainsString(self::KEY, $error->getMessage());
            }
        }
    }

    public function testAnApiKeyAsSigningKeyGetsAHint(): void
    {
        $body = WebhookSigner::sampleBody();
        $headers = WebhookSigner::sign($body, self::KEY);

        try {
            Webhooks::verify($body, $headers, 'aa-sandbox-conformance0000000000000000000000000000');
            self::fail('The signature was made with another key');
        } catch (WebhookVerificationException $error) {
            self::assertStringContainsString('this looks like an API key', $error->getMessage());
        }
    }

    public function testTheWebhookChecksRunInTheContractOrder(): void
    {
        $body = WebhookSigner::sampleBody();
        $signed = WebhookSigner::sign($body, self::KEY, 1_800_000_000 - 301);
        $staleAndWrong = ['X-AlsoAsked-Timestamp' => $signed['x-alsoasked-timestamp'], 'X-AlsoAsked-Signature' => \str_repeat('0', 96)];

        try {
            Webhooks::verify($body, $staleAndWrong, self::KEY);
            self::fail('A stale request is outside the tolerance before its signature is checked');
        } catch (WebhookVerificationException $error) {
            self::assertSame(WebhookVerificationReason::TimestampOutsideTolerance, $error->reason);
        }

        $malformedSignature = ['X-AlsoAsked-Timestamp' => $signed['x-alsoasked-timestamp'], 'X-AlsoAsked-Signature' => 'not-a-signature'];

        try {
            Webhooks::verify($body, $malformedSignature, self::KEY);
            self::fail('The signature format is checked before the tolerance');
        } catch (WebhookVerificationException $error) {
            self::assertSame(WebhookVerificationReason::InvalidSignatureFormat, $error->reason);
        }

        $malformedTimestamp = ['X-AlsoAsked-Timestamp' => 'not-a-timestamp', 'X-AlsoAsked-Signature' => 'not-a-signature'];

        try {
            Webhooks::verify($body, $malformedTimestamp, self::KEY);
            self::fail('The timestamp format is checked before the signature format');
        } catch (WebhookVerificationException $error) {
            self::assertSame(WebhookVerificationReason::InvalidTimestamp, $error->reason);
        }

        try {
            Webhooks::verify($body, ['X-AlsoAsked-Timestamp' => 'not-a-timestamp'], self::KEY);
            self::fail('Both headers must be present before either format is checked');
        } catch (WebhookVerificationException $error) {
            self::assertSame(WebhookVerificationReason::MissingHeader, $error->reason);
        }
    }
}

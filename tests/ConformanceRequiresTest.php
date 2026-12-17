<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Tests\Conformance\Support;
use GuzzleHttp\ClientInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Manifest `requires` conditions and the reasons a socket stack may report a scenario not-applicable.
 *
 * @internal
 */
#[CoversNothing]
final class ConformanceRequiresTest extends TestCase
{
    public function testManifestRequiresCarriesScenarioAndCaseConditions(): void
    {
        if (!Support::present()) {
            self::markTestSkipped('Run git submodule update --init for the conformance suite.');
        }

        self::assertSame(
            ["the HTTP stack doesn't resend a request after a connection reset"],
            Support::manifestRequires('wire/reset-before-write', null),
        );
        self::assertSame([], Support::manifestRequires('wire/injected-client-timeouts', null));
        self::assertSame([], Support::manifestRequires('wire/proxy-connect', null));
    }

    public function testNotApplicableReasonIsOnlyThePolicyOrAnUnmetManifestRequires(): void
    {
        if (!Support::present()) {
            self::markTestSkipped('Run git submodule update --init for the conformance suite.');
        }
        $reason = new \ReflectionMethod(ConformanceSocketTest::class, 'notApplicableReason');

        self::assertSame(
            'symfony-psr18: a PSR-18 client owns its timeouts, and the stack only takes the scenarios that inject a client',
            $reason->invoke(null, 'symfony-psr18', 'wire/proxy-connect', null),
        );
        self::assertNull($reason->invoke(null, 'guzzle-curl', 'wire/proxy-connect', null));
        self::assertSame(
            "symfony-curl: the HTTP stack doesn't resend a request after a connection reset",
            $reason->invoke(null, 'symfony-curl', 'wire/reset-before-write', null),
        );
        self::assertSame(
            "symfony-native: Symfony's native client reports a header timeout and a connection reset as the same TransportException, so the timeout class has no native type",
            $reason->invoke(null, 'symfony-native', 'wire/slow-headers', null),
        );
        $guzzleMajor = \defined(ClientInterface::class.'::MAJOR_VERSION')
            ? (int) \constant(ClientInterface::class.'::MAJOR_VERSION')
            : 7;
        self::assertSame(
            $guzzleMajor < 8
                ? "guzzle-stream: Guzzle 7's stream handler reports a header timeout and a connection reset as the same ConnectException, so the timeout class has no native type"
                : null,
            $reason->invoke(null, 'guzzle-stream', 'wire/slow-headers', null),
        );
        self::assertSame(
            'symfony-psr18: a PSR-18 client owns its timeout, so a one-term performSearch POST is asynchronous',
            $reason->invoke(null, 'symfony-psr18', 'requests/user-agent-and-accept-injected', null),
        );
    }
}

<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Testing\WebhookSigner;
use AlsoAsked\Api\Webhooks;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The API key appears in no debug form of the client or of an error (`print_r`, `var_dump`, `var_export`,
 * `json_encode` of the trace and of the client, `serialize`, the string form), nor in its previous chain, on the
 * SDK-built client and on injected Guzzle and Symfony clients. The check runs in its own process with exception trace
 * arguments on, which is the PHP default of the official image.
 *
 * @internal
 */
#[CoversNothing]
final class SecretFormsTest extends TestCase
{
    public function testNoFormOfTheClientOrOfItsErrorsShowsTheKey(): void
    {
        $process = \proc_open(
            [PHP_BINARY, '-d', 'zend.exception_ignore_args=0', '-d', 'memory_limit=1G', '-d', 'error_reporting='.(E_ALL & ~E_DEPRECATED), __DIR__.'/secret-forms.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $stdout = $pipes[1] ?? self::fail('The process has no output');
        $stderr = $pipes[2] ?? self::fail('The process has no error output');
        $output = (string) \stream_get_contents($stdout).(string) \stream_get_contents($stderr);
        \proc_close($process);

        self::assertSame("ok\n", $output);
    }

    public function testTheApiKeyAndSigningKeyParametersAreMarkedSensitive(): void
    {
        foreach ([
            [AlsoAskedClient::class, '__construct', 'apiKey'],
            [Webhooks::class, 'verify', 'signingKey'],
            [WebhookSigner::class, 'sign', 'signingKey'],
        ] as [$class, $method, $parameter]) {
            $parameters = \array_filter(
                (new \ReflectionMethod($class, $method))->getParameters(),
                static fn (\ReflectionParameter $item): bool => $item->getName() === $parameter,
            );
            $found = \reset($parameters);
            self::assertInstanceOf(\ReflectionParameter::class, $found, "{$class}::{$method} has no {$parameter}");
            self::assertNotSame([], $found->getAttributes(\SensitiveParameter::class));
        }
    }
}

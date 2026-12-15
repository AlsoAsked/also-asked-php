<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

/*
 * Builds clients with a recognisable API key and prints a `leak` line for every debug form that shows it, or `ok`.
 * Run by tests/SecretFormsTest.php in its own process, with `zend.exception_ignore_args=0` as in php.ini-development and
 * a shallow stack, because print_r and var_dump of an exception with its trace arguments are large.
 *
 *     php -d zend.exception_ignore_args=0 tests/secret-forms.php
 */

use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception\ApiConnectionException;
use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Internal\ClientFactory;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Http\Transport\PsrTransport;
use AlsoAsked\Api\Internal\Seams;
use AlsoAsked\Api\Internal\Time\SystemClock;
use AlsoAsked\Api\Internal\Tuning;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Component\HttpClient\Psr18Client;

require \dirname(__DIR__).'/vendor/autoload.php';

const KEY = 'aa-sandbox-SECRETabcdefghijklmnopqrstuvwxyz0123';

/**
 * The names of the forms of the value, and of each exception in its previous chain, that show the key.
 *
 * @return list<string>
 */
$leaks = static function (object $value): array {
    $found = [];
    for ($item = $value; $item !== null; $item = $item instanceof \Throwable ? $item->getPrevious() : null) {
        $forms = ['print_r' => \print_r($item, true)];
        \ob_start();
        \var_dump($item);
        $forms['var_dump'] = (string) \ob_get_clean();
        // var_export warns about a circular reference in a trace and prints the rest.
        $forms['var_export'] = @\var_export($item, true);
        $forms['json_encode'] = (string) \json_encode($item, JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($item instanceof \Stringable) {
            $forms['string'] = (string) $item;
        }
        if ($item instanceof \Throwable) {
            $forms['trace json'] = (string) \json_encode($item->getTrace(), JSON_PARTIAL_OUTPUT_ON_ERROR);
            $forms['trace print_r'] = \print_r($item->getTrace(), true);
        }

        try {
            $forms['serialize'] = \serialize($item);
        } catch (\Throwable) {
            // A form that refuses to serialise holds nothing.
        }
        foreach ($forms as $name => $text) {
            if (\str_contains($text, 'SECRET')) {
                $found[] = $item::class." {$name}";
            }
        }
    }

    return $found;
};

$problems = [];

try {
    new AlsoAskedClient(KEY."\n", Environment::Sandbox);
    $problems[] = 'a key with a newline was accepted';
} catch (ConfigurationException $error) {
    foreach ($leaks($error) as $leak) {
        $problems[] = "bad key: {$leak}";
    }
}

$factoryClient = ClientFactory::create(
    new Config(KEY, Environment::Sandbox, 'http://127.0.0.1/v1.1', new Tuning(null, 2, 60, null)),
    new PsrTransport(
        new class implements ClientInterface {
            #[\Override]
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw new \LogicException('No request is sent.');
            }
        },
        new class implements RequestFactoryInterface {
            /**
             * @throws \RuntimeException
             */
            #[\Override]
            public function createRequest(string $method, mixed $uri): RequestInterface
            {
                throw new \RuntimeException('bad request');
            }
        },
        new HttpFactory(),
        new SystemClock(),
    ),
    new Seams(),
);

try {
    $factoryClient->startSearch('one');
    $problems[] = 'a failing PSR-17 factory was accepted';
} catch (ConfigurationException $error) {
    foreach ($leaks($error) as $leak) {
        $problems[] = "failing PSR-17 factory: {$leak}";
    }
}

$clients = [
    'the SDK-built client' => null,
    'an injected Guzzle client' => new GuzzleClient(),
    'an injected Symfony client' => HttpClient::create(),
    'an injected Symfony curl client' => new CurlHttpClient(),
    'an injected Symfony native client' => new NativeHttpClient(),
    'an injected Symfony Psr18Client' => new Psr18Client(HttpClient::create(['max_redirects' => 0])),
];
foreach ($clients as $name => $http) {
    $client = new AlsoAskedClient(KEY, baseUrl: 'http://127.0.0.1:1/v1.1', maxRetries: 0, httpClient: $http);
    foreach ($leaks($client) as $leak) {
        $problems[] = "{$name}: {$leak}";
    }

    try {
        $client->getAccount();
        $problems[] = "{$name} reached a closed port";
    } catch (ApiConnectionException $error) {
        foreach ($leaks($error) as $leak) {
            $problems[] = "{$name}: {$leak}";
        }
        if (!\str_contains($error->getPrevious()?->getMessage() ?? '', '\\')) {
            $problems[] = "{$name} lost its cause's class name or message";
        }
    }
}

\fwrite(STDOUT, $problems === [] ? "ok\n" : \implode("\n", $problems)."\n");

exit($problems === [] ? 0 : 1);

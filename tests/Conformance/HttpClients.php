<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

use AlsoAsked\Api\Internal\Http\Transport\GuzzleTransport;
use AlsoAsked\Api\Internal\Http\Transport\SymfonyTransport;
use AlsoAsked\Api\Internal\Http\Transport\Transport;
use AlsoAsked\Api\Internal\Http\Transport\TransportFactory;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\HandlerStack;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Component\HttpClient\Psr18Client;

/**
 * The real HTTP stacks the socket pass runs through, by name.
 *
 * A scenario's `client.options.httpClient` picks what is injected into the client: nothing (`sdk`, the stack the SDK
 * builds), the stack's default client, the README's form, a default client with a 2 s timeout, one with default
 * headers or one wrapped to add `X-Injected-Client: 1` (`marker-header`). The injected object goes through
 * `TransportFactory::create()`, the same path as the constructor.
 */
final class HttpClients
{
    public const NAMES = ['guzzle-curl', 'guzzle-stream', 'symfony-curl', 'symfony-native', 'symfony-psr18'];

    private const INJECTED_HEADERS = ['User-Agent' => 'injected-client/1.0', 'Accept' => 'text/html'];

    private function __construct() {}

    /**
     * The stacks the socket tests run through: all of them, or those ALSOASKED_HTTP_CLIENTS lists.
     *
     * @return list<string>
     */
    public static function enabled(): array
    {
        $list = \getenv('ALSOASKED_HTTP_CLIENTS');
        if (!\is_string($list) || $list === '') {
            return self::NAMES;
        }

        return \array_values(\array_intersect(self::NAMES, \explode(',', $list)));
    }

    /**
     * The transport the client under test sends through: what the constructor makes of the injected client, or for
     * the SDK's own client the stack's equivalent.
     */
    public static function transport(string $name, string $form = 'sdk'): Transport
    {
        $injected = self::injected($name, $form);
        if ($injected !== null) {
            return TransportFactory::create($injected);
        }

        return match ($name) {
            'guzzle-curl' => TransportFactory::create(null),
            'guzzle-stream' => new GuzzleTransport(new Client(['handler' => HandlerStack::create(new StreamHandler())])),
            'symfony-curl' => new SymfonyTransport(new CurlHttpClient()),
            'symfony-native' => new SymfonyTransport(new NativeHttpClient()),
            'symfony-psr18' => TransportFactory::create(new Psr18Client(new CurlHttpClient(['max_redirects' => 0]))),
            default => throw new \InvalidArgumentException("Unknown HTTP client {$name}"),
        };
    }

    /**
     * The client a scenario's `httpClient` form injects on a stack, or null for the SDK's own.
     */
    public static function injected(string $name, string $form): ?object
    {
        if ($form === 'sdk') {
            return null;
        }
        if ($form === 'marker-header') {
            return self::marked($name);
        }
        $options = match ($form) {
            'default' => [],
            'readme-form' => ['redirects' => false],
            'default-timeout-2s' => ['timeout' => 2.0],
            'default-with-headers' => ['headers' => self::INJECTED_HEADERS],
            default => throw new \InvalidArgumentException("Unknown httpClient form {$form}"),
        };

        return match ($name) {
            'guzzle-curl' => self::guzzle(new CurlHandler(), $options),
            'guzzle-stream' => self::guzzle(new StreamHandler(), $options),
            'symfony-curl' => new CurlHttpClient(self::symfonyOptions($options)),
            'symfony-native' => new NativeHttpClient(self::symfonyOptions($options)),
            'symfony-psr18' => new Psr18Client(new CurlHttpClient(self::symfonyOptions($options + ['redirects' => false]))),
            default => throw new \InvalidArgumentException("Unknown HTTP client {$name}"),
        };
    }

    /**
     * Why a stack takes no part in a scenario, or null when it does: a PSR-18 client owns its timeouts, so the SDK
     * can't hold it to the scenario's request timeout, and the stack only takes the scenarios that inject a client.
     * It also can't see a PSR-18 client's timeout, so the SDK sends a one-term performSearch's first POST with
     * `async: true`; scenarios that expect the shared synchronous `async: false` POST are left out. This is the
     * runner's choice of stacks, not a runtime condition of the contract; the results check runs only the Guzzle curl
     * stack, which takes every scenario.
     *
     * @param array<string, mixed> $scenario
     */
    public static function inapplicable(string $name, array $scenario): ?string
    {
        if (\str_starts_with((string) $scenario['id'], 'controls/')) {
            return null;
        }
        if ($name === 'symfony-native' && $scenario['id'] === 'wire/slow-headers') {
            return "Symfony's native client reports a header timeout and a connection reset as the same TransportException, so the timeout class has no native type";
        }
        if ($name === 'guzzle-stream' && $scenario['id'] === 'wire/slow-headers' && self::guzzleMajor() < 8) {
            return "Guzzle 7's stream handler reports a header timeout and a connection reset as the same ConnectException, so the timeout class has no native type";
        }
        if ($name !== 'symfony-psr18') {
            return null;
        }
        $form = $scenario['client']['options']['httpClient'] ?? 'sdk';

        if ($form === 'sdk' || $scenario['id'] === 'wire/injected-client-timeouts') {
            return 'a PSR-18 client owns its timeouts, and the stack only takes the scenarios that inject a client';
        }

        return self::expectsSynchronousOneTermSearch($scenario)
            ? 'a PSR-18 client owns its timeout, so a one-term performSearch POST is asynchronous'
            : null;
    }

    /**
     * Whether a stack meets a runtime condition of contract/requires.json for a scenario. Symfony's curl client
     * resends a GET, HEAD, OPTIONS, TRACE or QUERY request itself, up to twice, when the connection resets before any
     * response bytes (CurlResponse::perform), so the server sees more requests than the SDK made attempts; it doesn't
     * resend a POST. Every other condition holds on every PHP stack, and a condition this runner doesn't know holds,
     * so the scenario runs.
     *
     * @param array<string, mixed> $scenario
     */
    public static function meets(string $name, string $requires, array $scenario): bool
    {
        return match ($requires) {
            "the HTTP stack doesn't resend a request after a connection reset" => !\in_array($name, ['symfony-curl', 'symfony-psr18'], true)
                || !self::resetsAnIdempotentRequest($scenario),
            default => true,
        };
    }

    /**
     * The installed Guzzle major, defaulting to 7 when the interface has no version constant.
     */
    private static function guzzleMajor(): int
    {
        return \defined(ClientInterface::class.'::MAJOR_VERSION')
            ? (int) \constant(ClientInterface::class.'::MAJOR_VERSION')
            : 7;
    }

    /**
     * Whether any exchange expects the shared one-term `performSearch` synchronous POST.
     *
     * @param array<string, mixed> $scenario
     */
    private static function expectsSynchronousOneTermSearch(array $scenario): bool
    {
        foreach ($scenario['exchanges'] ?? [] as $exchange) {
            $request = $exchange['request'] ?? null;
            if (!\is_array($request) || ($request['method'] ?? null) !== 'POST' || ($request['path'] ?? null) !== '/search') {
                continue;
            }
            $body = $request['body']['json'] ?? null;
            if (\is_array($body) && ($body['async'] ?? null) === false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $scenario
     */
    private static function resetsAnIdempotentRequest(array $scenario): bool
    {
        foreach ($scenario['exchanges'] ?? [] as $exchange) {
            $fault = $exchange['reply']['fault'] ?? null;
            if (\is_string($fault) && \str_starts_with($fault, 'reset') && \in_array($exchange['request']['method'] ?? '', ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'QUERY'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The stack's client wrapped to add the marker header.
     */
    private static function marked(string $name): object
    {
        return match ($name) {
            'guzzle-curl' => MarkerClients::guzzle(new CurlHandler()),
            'guzzle-stream' => MarkerClients::guzzle(new StreamHandler()),
            'symfony-curl' => MarkerClients::symfony(new CurlHttpClient()),
            'symfony-native' => MarkerClients::symfony(new NativeHttpClient()),
            'symfony-psr18' => MarkerClients::psr18(new Psr18Client(new CurlHttpClient(['max_redirects' => 0]))),
            default => throw new \InvalidArgumentException("Unknown HTTP client {$name}"),
        };
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function guzzle(CurlHandler|StreamHandler $handler, array $options): Client
    {
        $config = ['handler' => HandlerStack::create($handler)];
        if (isset($options['redirects'])) {
            $config['allow_redirects'] = $options['redirects'];
        }
        if (isset($options['timeout'])) {
            $config['timeout'] = $options['timeout'];
        }
        if (isset($options['headers'])) {
            $config['headers'] = $options['headers'];
        }

        return new Client($config);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private static function symfonyOptions(array $options): array
    {
        $config = [];
        if (isset($options['redirects'])) {
            $config['max_redirects'] = 0;
        }
        if (isset($options['timeout'])) {
            $config['timeout'] = $options['timeout'];
        }
        if (isset($options['headers'])) {
            $config['headers'] = $options['headers'];
        }

        return $config;
    }
}

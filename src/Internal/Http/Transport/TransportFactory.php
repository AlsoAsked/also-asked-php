<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Internal\Time\Clock;
use AlsoAsked\Api\Internal\Time\SystemClock;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Client\ClientInterface as PsrClient;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Picks the transport for an injected client, or builds a default one: Guzzle when it is installed, else Symfony.
 *
 * @internal
 */
final class TransportFactory
{
    private function __construct() {}

    /**
     * The transport for an injected client, or a default one when there is none.
     *
     * @throws ConfigurationException when no client is given and neither Guzzle nor Symfony HttpClient is installed, or
     *                                a PSR-18 client comes with no PSR-17 factory installed
     */
    public static function create(?object $client): Transport
    {
        $clock = new SystemClock();
        if ($client === null) {
            return self::build($clock);
        }
        if ($client instanceof ClientInterface) {
            return new GuzzleTransport($client, null, $clock);
        }
        if ($client instanceof HttpClientInterface) {
            return new SymfonyTransport($client, $clock);
        }
        if ($client instanceof PsrClient) {
            $factory = self::factory();

            return new PsrTransport($client, $factory, $factory, $clock);
        }

        throw new ConfigurationException(
            'httpClient must be a PSR-18 client, a Guzzle client or a Symfony HttpClientInterface.',
        );
    }

    /**
     * The default transport: Guzzle with the handler that fits the runtime, or else Symfony HttpClient.
     *
     * @throws ConfigurationException
     */
    private static function build(Clock $clock): Transport
    {
        return \class_exists(Client::class) ? self::guzzle($clock) : self::withoutGuzzle($clock);
    }

    /**
     * The default Guzzle transport, on the handler that fits the runtime.
     */
    private static function guzzle(Clock $clock): Transport
    {
        $handler = self::handler();

        return new GuzzleTransport(
            new Client(['handler' => HandlerStack::create($handler)]),
            $handler instanceof CurlHandler,
            $clock,
        );
    }

    /**
     * Guzzle's curl handler, or its stream handler where ext-curl is missing.
     *
     * @codeCoverageIgnore The stream handler is chosen only without ext-curl, which the test images always have.
     */
    private static function handler(): CurlHandler|StreamHandler
    {
        return \extension_loaded('curl') ? new CurlHandler() : new StreamHandler();
    }

    /**
     * The default transport where Guzzle isn't installed: Symfony HttpClient, or else a configuration error.
     *
     * @throws ConfigurationException
     *
     * @codeCoverageIgnore Reached only without Guzzle, which every install of the test suite has.
     */
    private static function withoutGuzzle(Clock $clock): Transport
    {
        if (\class_exists(HttpClient::class)) {
            return new SymfonyTransport(HttpClient::create(), $clock);
        }

        throw new ConfigurationException(
            'No HTTP client is installed. Run `composer require guzzlehttp/guzzle` '
            .'(or `composer require symfony/http-client`), or pass httpClient.',
        );
    }

    /**
     * The PSR-17 factories for a PSR-18 client: Guzzle's, or else Nyholm's.
     *
     * @throws ConfigurationException
     */
    private static function factory(): RequestFactoryInterface&StreamFactoryInterface
    {
        return \class_exists(HttpFactory::class) ? new HttpFactory() : self::otherFactory();
    }

    /**
     * Nyholm's PSR-17 factory, or else a configuration error.
     *
     * @throws ConfigurationException
     *
     * @codeCoverageIgnore Reached only without guzzlehttp/psr7, which every install of the test suite has.
     */
    private static function otherFactory(): RequestFactoryInterface&StreamFactoryInterface
    {
        if (\class_exists(Psr17Factory::class)) {
            return new Psr17Factory();
        }

        throw new ConfigurationException(
            'No PSR-17 factory is installed for this PSR-18 client. '
            .'Run `composer require guzzlehttp/psr7` or `composer require nyholm/psr7`.',
        );
    }
}

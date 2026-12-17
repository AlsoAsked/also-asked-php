<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

use AlsoAsked\Api\Exception\ConfigurationException;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Client\ClientInterface as PsrClient;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Picks the transport for an injected client, or builds the default Guzzle transport.
 *
 * @internal
 */
final class TransportFactory
{
    private function __construct() {}

    /**
     * The transport for an injected client, or a default one when there is none.
     *
     * @throws ConfigurationException when the injected client isn't a Guzzle, Symfony or PSR-18 client
     */
    public static function create(?object $client): Transport
    {
        if ($client === null) {
            return self::guzzle();
        }
        if ($client instanceof ClientInterface) {
            return new GuzzleTransport($client);
        }
        if ($client instanceof HttpClientInterface) {
            return new SymfonyTransport($client);
        }
        if ($client instanceof PsrClient) {
            $factory = self::factory();

            return new PsrTransport($client, $factory, $factory);
        }

        throw new ConfigurationException(
            'httpClient must be a PSR-18 client, a Guzzle client or a Symfony HttpClientInterface.',
        );
    }

    /**
     * The default Guzzle transport, on the handler that fits the runtime.
     */
    private static function guzzle(): Transport
    {
        return new GuzzleTransport(new Client(['handler' => HandlerStack::create(self::handler())]));
    }

    /**
     * Guzzle's curl handler, or its stream handler where ext-curl is missing.
     */
    private static function handler(): CurlHandler|StreamHandler
    {
        return \extension_loaded('curl') ? new CurlHandler() : new StreamHandler();
    }

    /**
     * The PSR-17 factories for a PSR-18 client: Guzzle's.
     */
    private static function factory(): RequestFactoryInterface&StreamFactoryInterface
    {
        return new HttpFactory();
    }
}

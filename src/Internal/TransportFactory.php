<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\Exception\ConfigurationException;
use GuzzleHttp\HandlerStack;
use Psr\Http\Client\ClientInterface as PsrClient;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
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
     * @throws ConfigurationException when no client is given and neither Guzzle nor Symfony HttpClient is installed, or
     *                                a PSR-18 client comes with no PSR-17 factory installed
     */
    public static function create(object|null $client): Transport
    {
        if ($client === null) {
            return self::build();
        }
        if ($client instanceof \GuzzleHttp\ClientInterface) {
            return new GuzzleTransport($client, false);
        }
        if ($client instanceof HttpClientInterface) {
            return new SymfonyTransport($client);
        }
        if ($client instanceof PsrClient) {
            $factory = self::factory();

            return new PsrTransport($client, $factory, $factory);
        }

        throw new ConfigurationException('httpClient must be a PSR-18 client, a Guzzle client or a Symfony HttpClientInterface.');
    }

    /**
     * @throws ConfigurationException
     */
    private static function build(): Transport
    {
        if (class_exists(\GuzzleHttp\Client::class)) {
            $curl = \extension_loaded('curl');
            $handler = $curl && class_exists(\GuzzleHttp\Handler\CurlHandler::class)
                ? new \GuzzleHttp\Handler\CurlHandler()
                : new \GuzzleHttp\Handler\StreamHandler();

            return new GuzzleTransport(new \GuzzleHttp\Client(['handler' => HandlerStack::create($handler)]), $curl);
        }
        if (class_exists(\Symfony\Component\HttpClient\HttpClient::class)) {
            return new SymfonyTransport(\Symfony\Component\HttpClient\HttpClient::create());
        }

        throw new ConfigurationException(
            'No HTTP client is installed. Run `composer require guzzlehttp/guzzle` (or `composer require symfony/http-client nyholm/psr7`), or pass httpClient.',
        );
    }

    /**
     * @throws ConfigurationException
     */
    private static function factory(): RequestFactoryInterface&StreamFactoryInterface
    {
        foreach ([\GuzzleHttp\Psr7\HttpFactory::class, \Nyholm\Psr7\Factory\Psr17Factory::class] as $class) {
            if (class_exists($class)) {
                $factory = new $class();
                if ($factory instanceof RequestFactoryInterface && $factory instanceof StreamFactoryInterface) {
                    return $factory;
                }
            }
        }

        throw new ConfigurationException(
            'No PSR-17 factory is installed for this PSR-18 client. Run `composer require guzzlehttp/psr7` or `composer require nyholm/psr7`.',
        );
    }
}

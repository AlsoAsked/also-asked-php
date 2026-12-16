<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Internal\Error\ErrorFactory;
use AlsoAsked\Api\Internal\Http\Transport\Transport;
use AlsoAsked\Api\Internal\Http\Transport\TransportFactory;
use AlsoAsked\Api\Internal\Operation\History;
use AlsoAsked\Api\Internal\Operation\Resources;
use AlsoAsked\Api\Internal\Operation\ResponseReader;
use AlsoAsked\Api\Internal\Operation\SearchLifecycle;
use AlsoAsked\Api\Internal\Retry\Requester;
use AlsoAsked\Api\Internal\Time\Deadlines;
use Psr\Http\Client\ClientInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Builds the parts of a client, and a client over a given transport and seams for the SDK's own tests and runner.
 *
 * @internal
 */
final class ClientFactory
{
    private function __construct() {}

    /**
     * The parts of a client over a configuration and the HTTP client the caller gave, or the one found installed.
     *
     * @throws ConfigurationException when no HTTP client is given or installed
     */
    public static function production(
        Config $config,
        ClientInterface|HttpClientInterface|null $httpClient,
    ): Engine {
        return self::engine($config, TransportFactory::create($httpClient), new Seams());
    }

    /**
     * The parts of a client, wired over one configuration, transport and set of seams.
     */
    public static function engine(Config $config, Transport $transport, Seams $seams): Engine
    {
        $deadlines = new Deadlines($seams->clock);
        $errors = new ErrorFactory($seams->clock, $config->apiKey());
        $reader = new ResponseReader($errors);
        $requester = new Requester($config, $transport, $seams, $errors);

        return new Engine(
            $config,
            $seams,
            new Resources($config, $requester, $reader, $deadlines),
            new History($config, $requester, $reader, $deadlines),
            new SearchLifecycle($config, $requester, $reader, $errors, $deadlines),
        );
    }

    /**
     * The same client as one the public constructor built, over `$transport` and `$seams`.
     *
     * It is the seam through which the conformance runner attaches its transport, clock, randomness and keys to a
     * client it constructed as a caller would.
     */
    public static function withSeams(AlsoAskedClient $client, Transport $transport, Seams $seams): AlsoAskedClient
    {
        return self::create(self::config($client), $transport, $seams);
    }

    /**
     * The resolved configuration of a client, which the conformance runner reads its defaults from.
     */
    public static function config(AlsoAskedClient $client): Config
    {
        $engine = (new \ReflectionProperty(AlsoAskedClient::class, 'engine'))->getValue($client);
        \assert($engine instanceof Engine);

        return $engine->config;
    }

    /**
     * A client over `$transport` and `$seams`, with no HTTP client chosen from the installed packages.
     *
     * The public constructor takes neither a transport nor seams on purpose, so that no caller can swap them. The
     * client is therefore made without its constructor and its engine is set through a closure bound to its class; this
     * is the only place that does it, which keeps the SDK's public surface free of a test-only way in.
     */
    public static function create(Config $config, Transport $transport, Seams $seams): AlsoAskedClient
    {
        $client = (new \ReflectionClass(AlsoAskedClient::class))->newInstanceWithoutConstructor();
        $engine = self::engine($config, $transport, $seams);
        \Closure::bind(static function (AlsoAskedClient $client, Engine $engine): void {
            $client->engine = $engine;
        }, null, AlsoAskedClient::class)($client, $engine);

        return $client;
    }
}

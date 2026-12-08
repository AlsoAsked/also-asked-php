<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\AlsoAskedClient;

/**
 * Builds the parts of a client, and a client over a given transport and seams for the SDK's own tests and runner.
 *
 * @internal
 */
final class ClientFactory
{
    private function __construct() {}

    public static function engine(Config $config, Transport $transport, Seams $seams): Engine
    {
        $deadlines = new Deadlines($seams->clock);
        $errors = new ErrorFactory($seams->clock);
        $reader = new ResponseReader($errors);
        $requester = new Requester($config, $transport, $seams, $errors);

        return new Engine(
            $config,
            $seams,
            $deadlines,
            new Resources($config, $requester, $reader, $deadlines),
            new History($config, $seams, $requester, $reader, $errors, $deadlines),
            new SearchLifecycle($config, $seams, $requester, $reader, $errors, $deadlines),
        );
    }

    /**
     * A client over `$transport` and `$seams`, with no HTTP client chosen from the installed packages.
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

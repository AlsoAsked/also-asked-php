<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

use AlsoAsked\Api\Internal\GuzzleTransport;
use AlsoAsked\Api\Internal\SymfonyTransport;
use AlsoAsked\Api\Internal\Transport;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\HandlerStack;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\NativeHttpClient;

/**
 * The real HTTP stacks the socket pass runs through, by name.
 */
final class HttpClients
{
    public const NAMES = ['guzzle-curl', 'guzzle-stream', 'symfony-curl', 'symfony-native'];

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

    public static function transport(string $name): Transport
    {
        return match ($name) {
            'guzzle-curl' => new GuzzleTransport(new Client(['handler' => HandlerStack::create(new CurlHandler())]), true),
            'guzzle-stream' => new GuzzleTransport(new Client(['handler' => HandlerStack::create(new StreamHandler())]), false),
            'symfony-curl' => new SymfonyTransport(new CurlHttpClient()),
            'symfony-native' => new SymfonyTransport(new NativeHttpClient()),
            default => throw new \InvalidArgumentException("Unknown HTTP client {$name}"),
        };
    }
}

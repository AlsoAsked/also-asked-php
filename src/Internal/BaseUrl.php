<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\Exception\ConfigurationException;

/**
 * The checks of a custom base URL, from the contract's "Requests" section.
 *
 * The URL is parsed with PHP's standard URL parser; one trailing slash comes off its path, and paths are appended to
 * that path. Messages never contain the URL's user information.
 *
 * @internal
 */
final class BaseUrl
{
    private const EXAMPLE = 'https://alsoaskedapi.com/v1.1';

    private function __construct() {}

    /**
     * The base URL without a trailing slash, which must be https, or http to a loopback host, and have a usable path.
     *
     * @throws ConfigurationException
     */
    public static function validate(string $baseUrl): string
    {
        if ($baseUrl === '') {
            throw new ConfigurationException(
                'The base URL has no path. Include the API version, for example '.self::EXAMPLE.'.',
            );
        }
        $parsed = \parse_url($baseUrl);
        if ($parsed === false) {
            throw new ConfigurationException("The base URL isn't a valid URL.");
        }
        if (isset($parsed['user']) || isset($parsed['pass'])) {
            throw new ConfigurationException(
                'The base URL must not have a user name or password in it.',
            );
        }
        if (\array_key_exists('query', $parsed) || \array_key_exists('fragment', $parsed)) {
            throw new ConfigurationException(
                'The base URL must not have a query string or a fragment.',
            );
        }
        $scheme = \strtolower($parsed['scheme'] ?? '');
        $host = $parsed['host'] ?? '';
        if ($host === '' || ($scheme !== 'https' && ($scheme !== 'http' || !self::isLoopback($host)))) {
            throw new ConfigurationException('The base URL must be an https URL, except to a loopback host.');
        }
        $path = $parsed['path'] ?? '';
        if (\str_ends_with($path, '/')) {
            $path = \substr($path, 0, -1);
        }
        $candidate = \str_ends_with($baseUrl, '/') ? \substr($baseUrl, 0, -1) : $baseUrl;
        if ($path === '') {
            throw new ConfigurationException(
                "The base URL {$candidate} has no path. Include the API version, for example ".self::EXAMPLE.'.',
            );
        }
        $segments = \explode('/', $path);
        if (\end($segments) === 'v1') {
            throw new ConfigurationException(
                "The base URL {$candidate} points at API v1, which this SDK doesn't support. "
                .'Use /v1.1 instead, for example '.self::EXAMPLE.'.',
            );
        }

        return $candidate;
    }

    /**
     * Whether a host is loopback: `localhost`, an IPv4 address in 127.0.0.0/8 or `::1`.
     */
    private static function isLoopback(string $host): bool
    {
        $bare = \trim($host, '[]');
        if (\strtolower($bare) === 'localhost') {
            return true;
        }
        if (\filter_var($bare, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = \ip2long($bare);

            return $long !== false && ($long & 0xFF00_0000) === 0x7F00_0000;
        }
        if (\filter_var($bare, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return \inet_pton($bare) === \inet_pton('::1');
        }

        return false;
    }
}

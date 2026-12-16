<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\Exception\ConfigurationException;

/**
 * The checks of a custom base URL, from the contract's "Requests" section.
 *
 * A base URL is the origin plus the version path, with one trailing slash removed and never trimmed. Its messages
 * never contain the URL's user information.
 *
 * @internal
 */
final class BaseUrl
{
    private const EXAMPLE = 'https://alsoaskedapi.com/v1.1';

    private function __construct() {}

    /**
     * A base URL without its trailing slash, which must be https, or http to a loopback host, and have a usable path.
     *
     * @throws ConfigurationException
     */
    public static function validate(string $baseUrl): string
    {
        if ($baseUrl === '') {
            throw new ConfigurationException(
                'The base URL is empty. Include the API version, for example '.self::EXAMPLE.'.',
            );
        }
        if (\preg_match('/^\s|\s$/D', $baseUrl) === 1) {
            throw new ConfigurationException(
                'The base URL has leading or trailing whitespace, which the SDK never trims. Remove it.',
            );
        }
        if (self::hasWhitespaceOrControl($baseUrl)) {
            throw new ConfigurationException('The base URL must not contain whitespace or control characters.');
        }
        if (\str_contains($baseUrl, '\\')) {
            throw new ConfigurationException('The base URL must not contain backslashes.');
        }
        $candidate = \str_ends_with($baseUrl, '/') ? \substr($baseUrl, 0, -1) : $baseUrl;
        if (\preg_match('~^([A-Za-z][A-Za-z0-9+.\-]*)://([^/?#]*)(.*)$~sD', $candidate, $match) !== 1) {
            throw new ConfigurationException('The base URL must be an https URL, except to a loopback host.');
        }
        [, $scheme, $authority, $path] = $match;
        if (\str_contains($authority, '@') || \str_contains($path, '?') || \str_contains($path, '#')) {
            throw new ConfigurationException(
                'The base URL must not have a query string, a fragment or a user name or password.',
            );
        }
        self::checkAuthority(\strtolower($scheme), $authority);
        self::checkPath($candidate, $path);
        if (\parse_url($candidate) === false) {
            throw new ConfigurationException("The base URL isn't a valid URL.");
        }

        return $candidate;
    }

    /**
     * Check the scheme, the host and the port of a base URL without user information.
     *
     * @throws ConfigurationException
     */
    private static function checkAuthority(string $scheme, string $authority): void
    {
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new ConfigurationException('The base URL must be an https URL, except to a loopback host.');
        }
        [$host, $port] = self::hostAndPort($authority);
        if ($host === '' || \preg_match('/^[\x21-\x7E]+$/D', $host) !== 1) {
            throw new ConfigurationException('The base URL must have a host of ASCII characters; use punycode (xn--).');
        }
        if ($port !== null && !self::isPort($port)) {
            throw new ConfigurationException('The base URL must have a port from 1 to 65535, or none.');
        }
        if ($scheme === 'http' && !self::isLoopback($host)) {
            throw new ConfigurationException('Plain http base URLs are allowed only to a loopback host.');
        }
    }

    /**
     * Whether the text holds a control character or whitespace, ASCII or Unicode.
     */
    private static function hasWhitespaceOrControl(string $text): bool
    {
        return \preg_match('/[\x00-\x1F\x7F\s]/', $text) === 1
            || \preg_match('/[\p{Cc}\s]/u', $text) === 1;
    }

    /**
     * Refuse a path that is empty, has an empty segment, a dot segment or ends in `v1`, the path of API v1.
     *
     * @throws ConfigurationException
     */
    private static function checkPath(string $candidate, string $path): void
    {
        if ($path === '') {
            throw new ConfigurationException(
                "The base URL {$candidate} has no path. Include the API version, for example ".self::EXAMPLE.'.',
            );
        }
        $segments = \explode('/', $path);
        if (\in_array('', \array_slice($segments, 1), true)) {
            throw new ConfigurationException('The base URL has an empty path segment (//). Remove the extra slash.');
        }
        foreach ($segments as $segment) {
            $decoded = \rawurldecode($segment);
            if ($decoded === '.' || $decoded === '..') {
                throw new ConfigurationException('The base URL must not contain dot segments (`.` or `..`).');
            }
        }
        if (\end($segments) === 'v1') {
            throw new ConfigurationException(
                "The base URL {$candidate} points at API v1, which this SDK doesn't support. "
                .'Use /v1.1 instead, for example '.self::EXAMPLE.'.',
            );
        }
    }

    /**
     * The host of an authority, brackets kept for an IPv6 address, and its port text, or null when it gives none.
     *
     * @return array{0: string, 1: null|string}
     */
    private static function hostAndPort(string $authority): array
    {
        $end = \str_starts_with($authority, '[') ? \strpos($authority, ']') : false;
        $colon = \strpos($authority, ':', $end === false ? 0 : $end);
        if ($colon === false) {
            return [$authority, null];
        }

        return [\substr($authority, 0, $colon), \substr($authority, $colon + 1)];
    }

    /**
     * Whether the text of a port is a number from 1 to 65535.
     */
    private static function isPort(string $port): bool
    {
        return \preg_match('/^[0-9]{1,5}$/D', $port) === 1 && (int) $port >= 1 && (int) $port <= 65_535;
    }

    /**
     * Whether a host, as written, is a loopback host: `localhost`, a four-part dotted-decimal `127.x.y.z` or `[::1]`.
     */
    private static function isLoopback(string $host): bool
    {
        if (\strtolower($host) === 'localhost' || $host === '[::1]') {
            return true;
        }
        if (\preg_match('/^127\.([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})$/D', $host, $octets) !== 1) {
            return false;
        }

        return (int) $octets[1] <= 255 && (int) $octets[2] <= 255 && (int) $octets[3] <= 255;
    }
}

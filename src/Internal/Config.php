<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception\ConfigurationException;

/**
 * The validated options of a client, and the one place that reads the process environment.
 *
 * @internal
 */
final readonly class Config
{
    public ?Environment $environment;

    public string $baseUrl;

    /** Retries after no response, a 5xx or a 429. */
    public int $maxRetries;

    /** Seconds per attempt, or null for the defaults of each call. */
    public ?float $requestTimeout;

    /** The longest 429 Retry-After to sleep before a retry, in seconds. */
    public float $maxRetryWait;

    public string $userAgent;

    /**
     * Held in a SensitiveParameterValue, which print_r, var_dump, var_export and json_encode show without its content.
     */
    private \SensitiveParameterValue $key;

    /**
     * Check the options of a client and keep them.
     *
     * @param null|Environment $environment an assertion of the environment the key is for, or null to take it from the
     *                                      key
     * @param null|string $baseUrl the origin and version path, or null for the environment's
     *
     * @throws ConfigurationException
     */
    public function __construct(
        #[\SensitiveParameter]
        string $apiKey,
        ?Environment $environment,
        ?string $baseUrl,
        Tuning $tuning,
    ) {
        self::validateApiKey($apiKey);
        $this->key = new \SensitiveParameterValue($apiKey);
        self::validateLimits($tuning);
        $resolved = self::resolveEnvironment($apiKey, $environment, $baseUrl);
        $this->environment = $resolved;
        $this->baseUrl = $baseUrl === null ? self::environmentBaseUrl($resolved) : self::validateBaseUrl($baseUrl);
        $this->maxRetries = $tuning->maxRetries;
        $this->requestTimeout = $tuning->requestTimeout === null ? null : (float) $tuning->requestTimeout;
        $this->maxRetryWait = (float) $tuning->maxRetryWait;
        $suffix = $tuning->userAgentSuffix;
        $this->userAgent = 'also-asked-php/'.Defaults::VERSION.' (PHP/'.PHP_VERSION.')'
            .($suffix !== null && $suffix !== '' ? ' '.$suffix : '');
    }

    /**
     * The value of an environment variable from `getenv()`, `$_ENV` or `$_SERVER`, or null when it is set in none.
     */
    public static function environmentVariable(string $name): ?string
    {
        $value = \getenv($name);
        if (\is_string($value)) {
            return $value;
        }
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? null;

        return \is_string($value) ? $value : null;
    }

    /**
     * The API key.
     */
    public function apiKey(): string
    {
        $key = $this->key->getValue();

        return \is_string($key) ? $key : '';
    }

    /**
     * Refuse an API key that is empty or has whitespace or control characters.
     *
     * @throws ConfigurationException
     */
    private static function validateApiKey(
        #[\SensitiveParameter]
        string $apiKey,
    ): void {
        if ($apiKey === '') {
            throw new ConfigurationException('The API key is empty.');
        }
        if (\preg_match('/[\s\p{Cc}]/u', $apiKey) === 1 || \preg_match('/[\x00-\x20\x7F]/', $apiKey) === 1) {
            throw new ConfigurationException('The API key contains whitespace or control characters.');
        }
    }

    /**
     * Check the numeric options and the User-Agent suffix.
     *
     * @throws ConfigurationException
     */
    private static function validateLimits(Tuning $tuning): void
    {
        $requestTimeout = $tuning->requestTimeout;
        $maxRetryWait = $tuning->maxRetryWait;
        $userAgentSuffix = $tuning->userAgentSuffix;
        if ($requestTimeout !== null && (!\is_finite($requestTimeout) || $requestTimeout <= 0)) {
            throw new ConfigurationException('requestTimeout must be a finite number of seconds, greater than zero.');
        }
        if ($tuning->maxRetries < 0) {
            throw new ConfigurationException('maxRetries must be a non-negative integer.');
        }
        if (!\is_finite($maxRetryWait) || $maxRetryWait < 0) {
            throw new ConfigurationException('maxRetryWait must be a finite number of seconds, at least zero.');
        }
        if ($userAgentSuffix !== null && \preg_match('/[\x00-\x1F\x7F]/', $userAgentSuffix) === 1) {
            throw new ConfigurationException('userAgentSuffix must be text without control characters.');
        }
    }

    /**
     * The environment of the client: the asserted one, or the one the key's prefix names.
     *
     * @throws ConfigurationException when the key is for another environment, or has no known prefix and no base URL is
     *                                given
     */
    private static function resolveEnvironment(
        #[\SensitiveParameter]
        string $apiKey,
        ?Environment $environment,
        ?string $baseUrl,
    ): ?Environment {
        $inferred = match (true) {
            \str_starts_with($apiKey, 'aa-live-') => Environment::Live,
            \str_starts_with($apiKey, 'aa-sandbox-') => Environment::Sandbox,
            default => null,
        };
        if ($environment !== null && $inferred !== null && $inferred !== $environment) {
            throw new ConfigurationException("The API key is for {$inferred->value}, not {$environment->value}.");
        }
        if ($baseUrl === null && $inferred === null) {
            throw new ConfigurationException("The API key's prefix isn't recognised; pass baseUrl to use it.");
        }

        return $environment ?? $inferred;
    }

    /**
     * The base URL of an environment.
     */
    private static function environmentBaseUrl(?Environment $environment): string
    {
        return $environment === Environment::Live ? Defaults::LIVE_BASE_URL : Defaults::SANDBOX_BASE_URL;
    }

    /**
     * A base URL without its trailing slash, which must be https, or http to a loopback host, and have a path.
     *
     * @throws ConfigurationException
     */
    private static function validateBaseUrl(string $baseUrl): string
    {
        $candidate = \trim($baseUrl);
        if ($candidate === '') {
            throw new ConfigurationException(
                'The base URL is empty. Include the API version, for example https://alsoaskedapi.com/v1.1.',
            );
        }
        if (\str_ends_with($candidate, '/')) {
            $candidate = \substr($candidate, 0, -1);
        }
        $parts = \parse_url($candidate);
        if ($parts === false) {
            throw new ConfigurationException("The base URL isn't a valid URL.");
        }
        self::validateUrlParts($parts, $candidate);

        return $candidate;
    }

    /**
     * Check the scheme, host and path of a parsed base URL.
     *
     * @param array<string, int|string> $parts
     *
     * @throws ConfigurationException
     */
    private static function validateUrlParts(array $parts, string $candidate): void
    {
        $scheme = \strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if (($scheme !== 'http' && $scheme !== 'https') || $host === '') {
            throw new ConfigurationException('The base URL must be an https URL, except to a loopback host.');
        }
        if (!isset($parts['path']) || $parts['path'] === '') {
            throw new ConfigurationException(
                "The base URL {$candidate} has no path. "
                .'Include the API version, for example https://alsoaskedapi.com/v1.1.',
            );
        }
        if (self::hasExtras($parts, $candidate)) {
            throw new ConfigurationException(
                'The base URL must not have a query string, a fragment or a user name or password.',
            );
        }
        if ($scheme === 'http' && !self::isLoopback($host)) {
            throw new ConfigurationException('Plain http base URLs are allowed only to a loopback host.');
        }
    }

    /**
     * Whether a base URL carries a query string, a fragment or user information, which would corrupt the paths.
     *
     * @param array<string, int|string> $parts
     */
    private static function hasExtras(array $parts, string $candidate): bool
    {
        $keys = \array_intersect(['query', 'fragment', 'user', 'pass'], \array_keys($parts));

        return $keys !== [] || \str_contains($candidate, '?') || \str_contains($candidate, '#');
    }

    /**
     * Whether a host is `localhost` or a loopback IP address.
     */
    private static function isLoopback(string $host): bool
    {
        $host = \trim($host, '[]');
        if (\strtolower($host) === 'localhost') {
            return true;
        }
        // inet_pton warns about a host that isn't an address, which only means that it is no loopback address.
        $packed = @\inet_pton($host);
        if ($packed === false) {
            return false;
        }

        return match (\strlen($packed)) {
            4 => $packed[0] === "\x7F",
            16 => $packed === \str_repeat("\0", 15)."\x01",
            default => false,
        };
    }
}

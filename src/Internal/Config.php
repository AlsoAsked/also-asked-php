<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Exception\InvalidArgumentException;
use AlsoAsked\Api\Model\Coordinates;
use AlsoAsked\Api\SearchOptions;

/**
 * The validated options of a client.
 *
 * @internal
 */
final readonly class Config
{
    private const KEY_PATTERN = '/^[\x21\x23-\x2B\x2D-\x5B\x5D-\x7E]{1,255}$/D';

    public ?Environment $environment;
    public string $baseUrl;
    public ?float $requestTimeout;
    public float $maxRetryWait;
    public string $userAgent;

    /** Held in a SensitiveParameterValue, which print_r, var_dump, var_export and json_encode show without its content. */
    private \SensitiveParameterValue $key;

    /**
     * @throws ConfigurationException
     */
    public function __construct(
        #[\SensitiveParameter]
        string $apiKey,
        ?Environment $environment,
        ?string $baseUrl,
        float|int|null $requestTimeout,
        public int $maxRetries,
        float|int $maxRetryWait,
        ?string $userAgentSuffix,
    ) {
        self::validateApiKey($apiKey);
        $this->key = new \SensitiveParameterValue($apiKey);
        if ($requestTimeout !== null && (!\is_finite($requestTimeout) || $requestTimeout < 0)) {
            throw new ConfigurationException('requestTimeout must be a finite number of seconds, at least zero.');
        }
        if ($maxRetries < 0) {
            throw new ConfigurationException('maxRetries must be a non-negative integer.');
        }
        if (!\is_finite($maxRetryWait) || $maxRetryWait < 0) {
            throw new ConfigurationException('maxRetryWait must be a finite number of seconds, at least zero.');
        }
        if ($userAgentSuffix !== null && \preg_match('/[\x00-\x1F\x7F]/', $userAgentSuffix) === 1) {
            throw new ConfigurationException('userAgentSuffix must be text without control characters.');
        }

        $inferred = match (true) {
            \str_starts_with($apiKey, 'aa-live-') => Environment::Live,
            \str_starts_with($apiKey, 'aa-sandbox-') => Environment::Sandbox,
            default => null,
        };
        if ($environment !== null) {
            if ($inferred !== null && $inferred !== $environment) {
                throw new ConfigurationException("The API key is for {$inferred->value}, not {$environment->value}.");
            }
            if ($baseUrl === null && $inferred === null) {
                throw new ConfigurationException("The API key's prefix isn't recognised; pass baseUrl to use it.");
            }
            $inferred = $environment;
        }
        if ($baseUrl === null) {
            if ($inferred === null) {
                throw new ConfigurationException("The API key's prefix isn't recognised; pass baseUrl to use it.");
            }
            $resolved = $inferred === Environment::Live ? Defaults::LIVE_BASE_URL : Defaults::SANDBOX_BASE_URL;
        } else {
            $resolved = self::validateBaseUrl($baseUrl);
        }

        $this->environment = $inferred;
        $this->baseUrl = $resolved;
        $this->requestTimeout = $requestTimeout === null ? null : (float) $requestTimeout;
        $this->maxRetryWait = (float) $maxRetryWait;
        $this->userAgent = 'also-asked-php/'.Defaults::VERSION.' (PHP/'.PHP_VERSION.')'
            .($userAgentSuffix !== null && $userAgentSuffix !== '' ? ' '.$userAgentSuffix : '');
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function searchId(string $searchId): string
    {
        if (\preg_match('/^[A-Za-z0-9]+$/D', $searchId) !== 1) {
            throw new InvalidArgumentException('searchId must be a non-empty run of ASCII letters and digits.', 'searchId');
        }

        return \rawurlencode($searchId);
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function idempotencyKey(string $key): string
    {
        if (\preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException(
                'idempotencyKey must be 1 to 255 visible ASCII characters, with no space, double quote, comma, backslash, CR or LF.',
                'idempotencyKey',
            );
        }

        return $key;
    }

    /**
     * @param array<array-key, mixed>|string $terms
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    public static function terms(array|string $terms): array
    {
        $values = \is_string($terms) ? [$terms] : $terms;
        if ($values === [] || !\array_is_list($values)) {
            throw new InvalidArgumentException('terms must be a non-empty list of strings.', 'terms');
        }
        $strings = [];
        foreach ($values as $term) {
            if (!\is_string($term)) {
                throw new InvalidArgumentException('terms must be a non-empty list of strings.', 'terms');
            }
            if (\preg_match('//u', $term) !== 1) {
                throw new InvalidArgumentException('terms must be valid UTF-8 text.', 'terms');
            }
            $strings[] = $term;
        }

        return $strings;
    }

    /**
     * Check the text options that go into the request body.
     *
     * @throws InvalidArgumentException
     */
    public static function textOptions(?SearchOptions $options): void
    {
        foreach (['language' => $options?->language, 'region' => $options?->region] as $name => $value) {
            if (\is_string($value) && \preg_match('//u', $value) !== 1) {
                throw new InvalidArgumentException("{$name} must be valid UTF-8 text.", $name);
            }
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function coordinates(?Coordinates $coordinates): ?Coordinates
    {
        if ($coordinates !== null && (!\is_finite($coordinates->latitude) || !\is_finite($coordinates->longitude))) {
            throw new InvalidArgumentException('coordinates must hold two finite numbers.', 'coordinates');
        }

        return $coordinates;
    }

    public function apiKey(): string
    {
        $key = $this->key->getValue();

        return \is_string($key) ? $key : '';
    }

    /**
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
     * @throws ConfigurationException
     */
    private static function validateBaseUrl(string $baseUrl): string
    {
        $candidate = \trim($baseUrl);
        if ($candidate === '') {
            throw new ConfigurationException('The base URL is empty. Include the API version, for example https://alsoaskedapi.com/v1.1.');
        }
        if (\str_ends_with($candidate, '/')) {
            $candidate = \substr($candidate, 0, -1);
        }
        $parts = \parse_url($candidate);
        if ($parts === false) {
            throw new ConfigurationException("The base URL isn't a valid URL.");
        }
        $scheme = \strtolower($parts['scheme'] ?? '');
        $host = $parts['host'] ?? '';
        if (($scheme !== 'http' && $scheme !== 'https') || $host === '') {
            throw new ConfigurationException('The base URL must be an https URL, except to a loopback host.');
        }
        if (!isset($parts['path']) || $parts['path'] === '') {
            throw new ConfigurationException("The base URL {$candidate} has no path. Include the API version, for example https://alsoaskedapi.com/v1.1.");
        }
        if ($scheme === 'http' && !self::isLoopback($host)) {
            throw new ConfigurationException('Plain http base URLs are allowed only to a loopback host.');
        }

        return $candidate;
    }

    private static function isLoopback(string $host): bool
    {
        $host = \trim($host, '[]');
        if (\strtolower($host) === 'localhost') {
            return true;
        }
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

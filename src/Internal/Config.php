<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception\ConfigurationException;
use Psr\Log\LoggerInterface;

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

    /** Total seconds per attempt, including the response body, or null for the default. */
    public ?float $requestTimeout;

    /** The longest 429 Retry-After to sleep before a retry, in seconds. */
    public float $maxRetryWait;

    public string $userAgent;

    /**
     * Held in a SensitiveParameterValue, which print_r, var_dump, var_export and json_encode show without its content.
     */
    private \SensitiveParameterValue $key;

    /**
     * The optional debug logger; its messages never carry the API key.
     */
    private ?LoggerInterface $logger;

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
        $this->baseUrl = $baseUrl === null ? self::environmentBaseUrl($resolved) : BaseUrl::validate($baseUrl);
        $this->maxRetries = $tuning->maxRetries;
        $this->requestTimeout = $tuning->requestTimeout === null ? null : (float) $tuning->requestTimeout;
        $this->maxRetryWait = (float) $tuning->maxRetryWait;
        $this->logger = $tuning->logger;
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
     * Send one debug diagnostic to the configured logger, with any API key redacted.
     *
     * A logger is a diagnostic hook, never part of the call: its exception is caught and dropped.
     */
    public function log(string $message): void
    {
        if ($this->logger === null) {
            return;
        }
        $apiKey = $this->apiKey();
        if ($apiKey !== '') {
            $message = \str_replace($apiKey, '[redacted]', $message);
        }

        try {
            $this->logger->debug($message);
        } catch (\Throwable) {
            // A throwing logger must not lose a call or the search it created.
        }
    }

    /**
     * The resolved options of the client and the limits every client shares, as defaults.json names them.
     *
     * The conformance runner's construction check compares them with the contract's defaults.
     *
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        return [
            'requestTimeout' => $this->requestTimeout ?? Defaults::REQUEST_TIMEOUT,
            'maxRetries' => $this->maxRetries,
            'maxRetryWait' => $this->maxRetryWait,
            'waitTimeout' => Defaults::WAIT_TIMEOUT,
            'backoffBase' => Defaults::BACKOFF_BASE,
            'backoffCap' => Defaults::BACKOFF_CAP,
            'retryAfterJitter' => [0, 1],
            'conflictMinimumWait' => Defaults::CONFLICT_MINIMUM_WAIT,
            'conflictIntervalCap' => Defaults::CONFLICT_INTERVAL_CAP,
            'startSearchConflictBudget' => Defaults::START_SEARCH_CONFLICT_BUDGET,
            'bodyInactivityLimit' => Defaults::BODY_INACTIVITY_LIMIT,
            'serverSynchronousWait' => Defaults::SERVER_SYNCHRONOUS_WAIT,
            'asyncFirstMargin' => Defaults::ASYNC_FIRST_MARGIN,
            'pollGaps' => Defaults::POLL_GAPS,
            'pollInterval' => Defaults::POLL_INTERVAL,
            'bodyExcerptLength' => Defaults::BODY_EXCERPT_LENGTH,
            'webhookMaxBodyBytes' => Defaults::WEBHOOK_MAX_BODY_BYTES,
            'webhookTolerance' => Defaults::WEBHOOK_TOLERANCE,
            'idempotencyKeyRetention' => Defaults::IDEMPOTENCY_KEY_RETENTION,
            'idempotencyKeyClaimTimeout' => Defaults::IDEMPOTENCY_KEY_CLAIM_TIMEOUT,
            'iterateSearchesCount' => Defaults::ITERATE_SEARCHES_COUNT,
        ];
    }

    /**
     * Refuse an API key that is empty or isn't printable ASCII without spaces, as a header can only carry that.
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
        if (\preg_match('/[^\x21-\x7E]/', $apiKey) === 1) {
            throw new ConfigurationException('The API key must be printable ASCII without spaces.');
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
        if ($userAgentSuffix !== null && \preg_match('/[^\x20-\x7E]/', $userAgentSuffix) === 1) {
            throw new ConfigurationException('userAgentSuffix must be printable ASCII.');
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
}

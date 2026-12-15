<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

use AlsoAsked\Api\Internal\Time\Clock;
use Psr\Http\Message\ResponseInterface;

/**
 * The state of one Guzzle transfer that its callbacks share.
 *
 * That is when it started, when the headers came in and whether the SDK stopped it for outliving a limit.
 *
 * @internal
 */
final class GuzzleTransfer
{
    /**
     * curl reports progress about once a second, so a limit is applied up to half a second early, which keeps the call
     * within a second and a half of it.
     */
    private const TICK = 0.5;

    private readonly float $started;

    private float $lastChange;

    private mixed $lastBytes = 0;

    private ?float $headersAt = null;

    private bool $stopped = false;

    private ?ResponseInterface $captured = null;

    /**
     * A transfer's state, which starts counting from now.
     *
     * @param float $timeToHeaders seconds the transfer may take to the response headers
     * @param float $bodyInactivityLimit seconds the body may go without a byte
     */
    public function __construct(
        private readonly Clock $clock,
        private readonly float $timeToHeaders,
        private readonly float $bodyInactivityLimit,
    ) {
        $this->started = $clock->monotonic();
        $this->lastChange = $this->started;
    }

    /**
     * Keep the response whose headers have come in, and when they did.
     */
    public function headersArrived(ResponseInterface $response): void
    {
        $this->captured = $response;
        $this->headersAt = $this->clock->monotonic();
        $this->lastChange = $this->headersAt;
        $this->lastBytes = 0;
    }

    /**
     * The response whose headers came in before the transfer broke, or null when none did.
     */
    public function captured(): ?ResponseInterface
    {
        return $this->captured;
    }

    /**
     * Whether the transfer has outlived its header limit or its body inactivity limit.
     *
     * It is given the bytes downloaded so far.
     */
    public function shouldStop(mixed $downloaded): bool
    {
        $now = $this->clock->monotonic();
        if ($this->headersAt === null) {
            $this->stopped = $now - $this->started >= self::stopAfter($this->timeToHeaders);
        } elseif ($downloaded !== $this->lastBytes) {
            $this->lastBytes = $downloaded;
            $this->lastChange = $now;
        } else {
            $this->stopped = $now - $this->lastChange >= self::stopAfter($this->bodyInactivityLimit);
        }

        return $this->stopped;
    }

    /**
     * Whether a failure of the transfer was a timeout: the SDK stopped it, or it looks like the limit of its phase.
     */
    public function timedOut(\Throwable $failure): bool
    {
        $beforeHeaders = $this->headersAt === null;
        $limit = $beforeHeaders ? $this->timeToHeaders : $this->bodyInactivityLimit;
        $phaseStart = $beforeHeaders ? $this->started : $this->lastChange;

        return $this->stopped || Wire::looksLikeTimeout($failure, $this->clock->monotonic() - $phaseStart, $limit);
    }

    /**
     * Seconds of silence after which a limit is applied: the limit less one tick, but never under half the limit.
     */
    private static function stopAfter(float $limit): float
    {
        return \max($limit - self::TICK, $limit / 2);
    }
}

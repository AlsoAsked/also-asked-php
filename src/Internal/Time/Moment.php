<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Time;

/**
 * Points in time as dates: from the clock's Unix seconds, and as the RFC 3339 text the messages use.
 *
 * @internal
 */
final class Moment
{
    private const FORMAT = 'Y-m-d\TH:i:s\Z';

    private function __construct() {}

    /**
     * The date for Unix seconds with a fraction, in UTC.
     *
     * @throws \LogicException when the seconds are not finite, or are outside the range a date can hold
     */
    public static function at(float $seconds): \DateTimeImmutable
    {
        $moment = \is_finite($seconds)
            ? \DateTimeImmutable::createFromFormat('U.u', \sprintf('%.6F', $seconds))
            : false;
        if ($moment === false) {
            throw new \LogicException('A moment needs finite Unix seconds within the range a date can hold.');
        }

        return $moment->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * A date as RFC 3339 in UTC to the second.
     */
    public static function rfc3339(\DateTimeInterface $moment): string
    {
        $utc = \DateTimeImmutable::createFromInterface($moment)->setTimezone(new \DateTimeZone('UTC'));

        return $utc->format(self::FORMAT);
    }

    /**
     * Unix seconds as RFC 3339 in UTC, cut to the second.
     */
    public static function rfc3339At(float $seconds): string
    {
        return (new \DateTimeImmutable('@'.(int) \floor($seconds)))->format(self::FORMAT);
    }
}

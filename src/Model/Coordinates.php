<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Model;

/**
 * A point to search from, or the point a search was made from: a latitude and longitude in degrees.
 */
final readonly class Coordinates
{
    /**
     * Create coordinates for the `coordinates` search input.
     *
     * Both values must be finite numbers; NaN and infinity raise InvalidArgumentException when the search is sent. The
     * API checks the ranges.
     */
    public function __construct(
        /** The latitude in degrees. */
        public float $latitude,
        /** The longitude in degrees. */
        public float $longitude,
    ) {}
}

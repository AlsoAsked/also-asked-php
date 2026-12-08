<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

/**
 * Raised from a curl progress callback when a request outlives the time-to-headers or the body inactivity limit.
 *
 * @internal
 */
final class GuzzleTimeout extends \RuntimeException {}

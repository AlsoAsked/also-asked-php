<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

/**
 * The requestTimeout, the body inactivity limit or the deadline ran out before a response arrived.
 */
final class ApiTimeoutException extends ApiConnectionException {}

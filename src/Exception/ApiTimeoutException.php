<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

/**
 * The requestTimeout or deadline ran out before a response arrived, or the body stopped arriving after its headers.
 */
final class ApiTimeoutException extends ApiConnectionException {}

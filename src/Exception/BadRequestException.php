<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

/**
 * The API couldn't read the request body (`invalid_body`).
 */
final class BadRequestException extends ApiException {}

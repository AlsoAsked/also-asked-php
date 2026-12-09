<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

/**
 * The API key is missing, wrong or has API access turned off (`missing_api_key`, `api_access_disabled`,
 * `invalid_api_key`).
 */
final class AuthenticationException extends ApiException {}

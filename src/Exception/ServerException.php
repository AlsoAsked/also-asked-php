<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

/**
 * The API failed (`internal_server`); the request created no charged search, or its incomplete terms were refunded.
 */
final class ServerException extends ApiException {}

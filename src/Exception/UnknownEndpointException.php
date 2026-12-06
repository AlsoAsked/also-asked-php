<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

/**
 * No endpoint exists at the path (`unknown_endpoint`), most often a base URL without `/v1.1`.
 */
final class UnknownEndpointException extends ApiException {}

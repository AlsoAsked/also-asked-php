<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

/**
 * The account has too few credits for the search (`insufficient_credits`).
 */
final class InsufficientCreditsException extends ApiException {}

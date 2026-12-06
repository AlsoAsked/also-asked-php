<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

/**
 * The account's plan doesn't include API access (`insufficient_plan`).
 */
final class InsufficientPlanException extends ApiException {}

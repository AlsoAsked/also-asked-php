<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Enum;

/**
 * The account's plan, for comparing with an Account's planType.
 */
enum PlanType: string
{
    /** The Free plan. */
    case Free = 'free';

    /** The Basic plan. */
    case Basic = 'basic';

    /** The Lite plan. */
    case Lite = 'lite';

    /** The Pro plan. */
    case Pro = 'pro';
}

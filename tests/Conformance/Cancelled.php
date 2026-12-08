<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

/**
 * The scripted cancellation of a call, thrown from a sleep; an Error so that no SDK code that catches exceptions sees it.
 */
final class Cancelled extends \Error {}

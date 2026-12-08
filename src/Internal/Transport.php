<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

/**
 * Sends one attempt and returns its reply as soon as the headers arrive.
 *
 * @internal
 */
interface Transport
{
    /**
     * @throws TransportFailure when no response arrived
     */
    public function send(Request $request): Reply;
}

<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

use AlsoAsked\Api\Internal\Http\Reply;
use AlsoAsked\Api\Internal\Http\Request;

/**
 * Sends one attempt and returns its reply as soon as the headers arrive.
 *
 * @internal
 */
interface Transport
{
    /**
     * Whether the transport's timeout is known to the SDK and set per request.
     */
    public function hasKnownTimeout(): bool;

    /**
     * Send a request and return its reply once the headers are in.
     *
     * @throws TransportFailure when no response arrived
     * @throws RequestBuildFailure when the request cannot be built
     */
    public function send(Request $request): Reply;
}

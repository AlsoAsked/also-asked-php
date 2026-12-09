<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\Internal\Operation\History;
use AlsoAsked\Api\Internal\Operation\Resources;
use AlsoAsked\Api\Internal\Operation\SearchLifecycle;

/**
 * The parts a client delegates to, wired over one configuration, transport and set of seams.
 *
 * @internal
 */
final readonly class Engine
{
    public function __construct(
        public Config $config,
        public Seams $seams,
        public Resources $resources,
        public History $history,
        public SearchLifecycle $lifecycle,
    ) {}
}

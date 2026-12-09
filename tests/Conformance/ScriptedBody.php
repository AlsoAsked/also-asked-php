<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

use AlsoAsked\Api\Internal\Http\BodyFailure;
use AlsoAsked\Api\Internal\Http\BodyStream;

/**
 * A scripted body: its chunks, then a failure when the script cuts the body off.
 */
final class ScriptedBody implements BodyStream
{
    private int $next = 0;

    /**
     * @param list<string> $chunks
     */
    public function __construct(private readonly array $chunks, private readonly ?string $failure = null) {}

    #[\Override]
    public function read(): ?string
    {
        if ($this->next < \count($this->chunks)) {
            return $this->chunks[$this->next++];
        }
        if ($this->failure !== null) {
            throw new BodyFailure($this->failure);
        }

        return null;
    }

    #[\Override]
    public function close(): void {}
}

<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\Model\ResponseMeta;

/**
 * The serialised form of a model that leaves out `meta`, which describes one call and not the data.
 *
 * @internal
 */
trait ExcludesMeta
{
    /**
     * The properties `serialize()` keeps: all but `meta`.
     *
     * @return array<mixed>
     */
    public function __serialize(): array
    {
        $data = \get_object_vars($this);
        unset($data['meta']);

        return $data;
    }

    /**
     * Restore what serialize() kept; the restored model has no response metadata: null where the property allows it,
     * and otherwise an empty one.
     *
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $data['meta'] = (new \ReflectionProperty($this, 'meta'))->getType()?->allowsNull() === true ? null : new ResponseMeta(null, null, null, null);
        foreach ($data as $name => $value) {
            (new \ReflectionProperty($this, (string) $name))->setValue($this, $value);
        }
    }
}

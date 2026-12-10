<?php

// expect: AlsoAsked\Api\Internal\RuleFixture\NoSummary needs a one-line summary.
// expect: AlsoAsked\Api\Internal\RuleFixture\TwoLines needs a one-line summary.
// expect: AlsoAsked\Api\Internal\RuleFixture\TagsOnly needs a one-line summary.
// expect: AlsoAsked\Api\Internal\RuleFixture\InternalMethods::undocumented() needs a one-line summary.
// expect: AlsoAsked\Api\Internal\RuleFixture\InternalMethods::tagsOnly() needs a one-line summary.
// expect: AlsoAsked\Api\Internal\RuleFixture\PublicMembers::PUBLIC_CONSTANT needs a one-line summary.
// expect: AlsoAsked\Api\Internal\RuleFixture\PublicMembers::$property needs a one-line summary.
// expect: AlsoAsked\Api\Internal\RuleFixture\PublicMembers::method() needs a one-line summary.
// expect: AlsoAsked\Api\Internal\RuleFixture\ParamOnAProperty::$name has an @param

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\RuleFixture;

final class NoSummary {}

/**
 * A summary that runs over
 * two lines.
 *
 * @internal
 */
final class TwoLines {}

/**
 * @internal
 */
final class TagsOnly {}

/**
 * A type whose methods the rule holds to a summary.
 *
 * @internal
 */
final class InternalMethods
{
    public function __construct(public readonly int $promoted) {}

    #[\Override]
    public function __toString(): string
    {
        return '';
    }

    public function undocumented(): void {}

    public function tagsOnly(): void {}

    /**
     * Does one thing.
     */
    public function documented(): void {}
}

/**
 * A public type whose public members need a summary.
 */
final class PublicMembers
{
    public const PUBLIC_CONSTANT = 1;

    /** Documented. */
    public const DOCUMENTED_CONSTANT = 2;

    public int $property = 0;

    /** Documented. */
    public int $documentedProperty = 0;

    public function method(): void {}

    /**
     * Documented.
     */
    public function documentedMethod(): void {}

    private function hidden(): void {}
}

/**
 * An internal type with an @param on a property.
 *
 * @internal
 */
final class ParamOnAProperty
{
    /**
     * @param string $name wrong place
     */
    public string $name = '';
}

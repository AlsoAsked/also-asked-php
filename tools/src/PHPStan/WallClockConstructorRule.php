<?php

declare(strict_types=1);

namespace AlsoAsked\Tooling\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Keeps the wall clock behind the Clock seam: a date made in src/ needs the text to parse.
 *
 * `new DateTime` and `new DateTimeImmutable` take it as the first argument or the one named `datetime`, and it may not
 * be empty or `now`: a call with only a time zone, or with `'now'`, reads the clock. The tests and the tools are left
 * out, as is any code that isn't in a class of the SDK.
 *
 * @implements Rule<New_>
 */
final class WallClockConstructorRule implements Rule
{
    private const string NAMESPACE = 'AlsoAsked\Api\\';

    private const array CLASSES = ['datetime', 'datetimeimmutable'];

    #[\Override]
    public function getNodeType(): string
    {
        return New_::class;
    }

    #[\Override]
    public function processNode(Node $node, Scope $scope): array
    {
        $class = $scope->getClassReflection()?->getName() ?? '';
        $named = $node->class instanceof Name ? \strtolower($scope->resolveName($node->class)) : '';
        if (
            !\str_starts_with($class, self::NAMESPACE)
            || \str_starts_with($class, self::NAMESPACE.'Tests\\')
            || !\in_array(\ltrim($named, '\\'), self::CLASSES, true)
        ) {
            return [];
        }
        $text = self::textArgument($node);
        if ($text !== null && !self::readsTheClock($text)) {
            return [];
        }

        return [
            RuleErrorBuilder::message('A date made without the text to parse reads the clock; use the Clock seam.')
                ->identifier('alsoasked.wallClock')
                ->build(),
        ];
    }

    /**
     * The argument that carries the text to parse: the first one, or the one named `datetime`.
     */
    private static function textArgument(New_ $node): ?Arg
    {
        foreach ($node->args as $position => $arg) {
            if (!$arg instanceof Arg) {
                continue;
            }
            if ($arg->name?->toString() === 'datetime' || ($arg->name === null && $position === 0)) {
                return $arg;
            }
        }

        return null;
    }

    /**
     * Whether the text is one that parses to the current time: `''` or `now`, in any case.
     */
    private static function readsTheClock(Arg $text): bool
    {
        $value = $text->value;

        return $value instanceof String_ && \in_array(\strtolower(\trim($value->value)), ['', 'now'], true);
    }
}

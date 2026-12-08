<?php

declare(strict_types=1);

namespace AlsoAsked\Tooling\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Fails when a type in src/ has neither `@internal` nor a one-line summary, or when a public constant, case,
 * property or method of a non-internal type has no summary (plan section 3, PHP doc rules).
 *
 * @implements Rule<InClassNode>
 */
final class PublicDocSummaryRule implements Rule
{
    private const string NAMESPACE = 'AlsoAsked\Api\\';

    /** The members PHP itself declares on every backed enum. */
    private const array ENUM_BUILT_INS = ['cases', 'from', 'tryFrom', 'name', 'value'];

    #[\Override]
    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    #[\Override]
    public function processNode(Node $node, Scope $scope): array
    {
        $class = $node->getClassReflection();
        $name = $class->getName();
        if (!\str_starts_with($name, self::NAMESPACE) || \str_starts_with($name, self::NAMESPACE.'Tests\\')) {
            return [];
        }
        $native = $class->getNativeReflection();
        $classDoc = $native->getDocComment();
        if (self::isInternal($classDoc)) {
            return [];
        }

        $errors = [];
        if (!self::hasSummary($classDoc)) {
            $errors[] = self::error(\sprintf('%s has neither @internal nor a one-line summary.', $name), $node->getStartLine());
        }
        $isEnum = $native->isEnum();

        foreach ($native->getReflectionConstants() as $constant) {
            if (!$constant->isPublic() || $constant->getDeclaringClass()->getName() !== $name) {
                continue;
            }
            $doc = $constant->getDocComment();
            if (!self::isInternal($doc) && !self::hasSummary($doc)) {
                $errors[] = self::error(\sprintf('%s::%s has no one-line summary.', $name, $constant->getName()), $node->getStartLine());
            }
        }

        foreach ($native->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->getDeclaringClass()->getName() !== $name || ($isEnum && \in_array($property->getName(), self::ENUM_BUILT_INS, true))) {
                continue;
            }
            $doc = $property->getDocComment();
            if (!self::isInternal($doc) && !self::hasSummary($doc)) {
                $errors[] = self::error(\sprintf('%s::$%s has no one-line summary.', $name, $property->getName()), $node->getStartLine());
            }
        }

        foreach ($native->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== $name || ($isEnum && \in_array($method->getName(), self::ENUM_BUILT_INS, true))) {
                continue;
            }
            $doc = $method->getDocComment();
            if (!self::isInternal($doc) && !self::hasSummary($doc)) {
                $line = $method->getStartLine();
                $errors[] = self::error(\sprintf('%s::%s() has no one-line summary.', $name, $method->getName()), \is_int($line) ? $line : $node->getStartLine());
            }
        }

        return $errors;
    }

    private static function error(string $message, int $line): IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)->identifier('alsoasked.docSummary')->line($line)->build();
    }

    private static function isInternal(false|string|null $doc): bool
    {
        return \is_string($doc) && \preg_match('/^\s*\*?\s*@internal\b/m', $doc) === 1;
    }

    /**
     * Whether a doc comment has text before its first tag.
     */
    private static function hasSummary(false|string|null $doc): bool
    {
        if (!\is_string($doc)) {
            return false;
        }
        foreach (\explode("\n", $doc) as $line) {
            $text = \trim((string) \preg_replace('#^\s*(/\*\*|\*/|\*)?#', '', $line));
            $text = \trim((string) \preg_replace('#\*/$#', '', $text));
            if ($text === '') {
                continue;
            }

            return !\str_starts_with($text, '@');
        }

        return false;
    }
}

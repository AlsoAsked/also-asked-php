<?php

declare(strict_types=1);

namespace AlsoAsked\Tooling\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Holds the documentation of src/ to its standard, in two modes by whether a type is `@internal`.
 *
 * A public type needs a one-line summary on itself and on each public constant, case, property and method. An internal
 * type needs one on itself and on every method, private ones included, except a constructor that only promotes
 * properties and an `#[\Override]`. A summary is one sentence on one line, before any blank line or tag, so the detail
 * goes in a paragraph after it. A promoted or public property of an internal type whose type is nullable, a float or a
 * bool needs a line too, either on the property or as the constructor's `@param`; what the type alone says isn't
 * checked, nor are constants of internal types or the code in tools/src. A docblock of tags alone is no summary, and a
 * property never takes an `@param`.
 *
 * @implements Rule<InClassNode>
 */
final class DocSummaryRule implements Rule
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
        $errors = [];
        if (!self::hasSummary($classDoc)) {
            $errors[] = self::error(\sprintf('%s needs a one-line summary.', $name), $node->getStartLine());
        }
        $members = self::isInternal($classDoc)
            ? $this->internalErrors($node, $native)
            : $this->publicErrors($node, $native);

        return [...$errors, ...$members];
    }

    /**
     * The members of a public type that lack a summary: its public constants, properties and methods.
     *
     * @param \ReflectionClass<object> $native
     *
     * @return list<IdentifierRuleError>
     */
    private function publicErrors(InClassNode $node, \ReflectionClass $native): array
    {
        $line = $node->getStartLine();

        return [
            ...$this->undocumentedConstants($native, $line),
            ...$this->undocumentedProperties($native, $line),
            ...$this->undocumentedMethods($native, $line),
        ];
    }

    /**
     * The public constants and cases of a type that have no summary.
     *
     * @param \ReflectionClass<object> $native
     *
     * @return list<IdentifierRuleError>
     */
    private function undocumentedConstants(\ReflectionClass $native, int $line): array
    {
        $errors = [];
        foreach ($native->getReflectionConstants() as $constant) {
            $own = $constant->getDeclaringClass()->getName() === $native->getName();
            if ($constant->isPublic() && $own && !self::isDocumented($constant->getDocComment())) {
                $errors[] = self::missing($native, $constant->getName(), $line);
            }
        }

        return $errors;
    }

    /**
     * The public properties of a type that have no summary.
     *
     * @param \ReflectionClass<object> $native
     *
     * @return list<IdentifierRuleError>
     */
    private function undocumentedProperties(\ReflectionClass $native, int $line): array
    {
        $errors = [];
        foreach ($native->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($this->isOwnMember($property, $native) && !self::isDocumented($property->getDocComment())) {
                $errors[] = self::missing($native, '$'.$property->getName(), $line);
            }
        }

        return $errors;
    }

    /**
     * The public methods of a type that have no summary.
     *
     * @param \ReflectionClass<object> $native
     *
     * @return list<IdentifierRuleError>
     */
    private function undocumentedMethods(\ReflectionClass $native, int $line): array
    {
        $errors = [];
        foreach ($native->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($this->isOwnMember($method, $native) && !self::isDocumented($method->getDocComment())) {
                $errors[] = self::missing($native, $method->getName().'()', self::lineOf($method, $line));
            }
        }

        return $errors;
    }

    /**
     * What an internal type lacks: a summary on each method, and a line on the properties that need one.
     *
     * @param \ReflectionClass<object> $native
     *
     * @return list<IdentifierRuleError>
     */
    private function internalErrors(InClassNode $node, \ReflectionClass $native): array
    {
        $errors = [];
        $original = $node->getOriginalNode();
        foreach ($native->getMethods() as $method) {
            if (!$this->isOwnMember($method, $native) || self::isExemptMethod($method, $original)) {
                continue;
            }
            if (!self::hasSummary($method->getDocComment())) {
                $line = self::lineOf($method, $node->getStartLine());
                $errors[] = self::missing($native, $method->getName().'()', $line);
            }
        }

        return [...$errors, ...$this->propertyErrors($node, $native)];
    }

    /**
     * The properties of an internal type that carry an `@param`, or that need a line and have none.
     *
     * @param \ReflectionClass<object> $native
     *
     * @return list<IdentifierRuleError>
     */
    private function propertyErrors(InClassNode $node, \ReflectionClass $native): array
    {
        $errors = [];
        $line = $node->getStartLine();
        $constructor = $native->hasMethod('__construct') ? $native->getMethod('__construct')->getDocComment() : '';
        foreach ($native->getProperties() as $property) {
            if ($property->getDeclaringClass()->getName() !== $native->getName()) {
                continue;
            }
            $name = $native->getName().'::$'.$property->getName();
            $doc = $property->getDocComment();
            if (\is_string($doc) && \str_contains($doc, '@param')) {
                $errors[] = self::error("{$name} has an @param, which belongs on the constructor.", $line);
            } elseif (
                self::needsLine($property)
                && !self::isDocumented($doc)
                && !self::documentsParam((string) $constructor, $property->getName())
            ) {
                $errors[] = self::error("{$name} needs a line that says what its null, unit or flag means.", $line);
            }
        }

        return $errors;
    }

    /**
     * Whether a member is declared by the class itself, and isn't one PHP gives every enum.
     *
     * @param \ReflectionClass<object> $native
     */
    private function isOwnMember(\ReflectionMethod|\ReflectionProperty $member, \ReflectionClass $native): bool
    {
        return $member->getDeclaringClass()->getName() === $native->getName()
            && !($native->isEnum() && \in_array($member->getName(), self::ENUM_BUILT_INS, true));
    }

    /**
     * The first line of a method, or a fallback when the reflection has none.
     */
    private static function lineOf(\ReflectionMethod $method, int $fallback): int
    {
        $line = $method->getStartLine();

        return \is_int($line) ? $line : $fallback;
    }

    /**
     * Whether a method needs no summary: an `#[\Override]`, or a constructor that only promotes its parameters.
     */
    private static function isExemptMethod(\ReflectionMethod $method, ClassLike $class): bool
    {
        if ($method->getAttributes(\Override::class) !== []) {
            return true;
        }
        $declaration = $class->getMethod($method->getName());

        return $method->isConstructor() && $declaration instanceof ClassMethod && self::onlyPromotes($declaration);
    }

    /**
     * Whether a constructor has an empty body and promotes every parameter it takes.
     */
    private static function onlyPromotes(ClassMethod $constructor): bool
    {
        foreach ($constructor->params as $param) {
            if ($param->flags === 0) {
                return false;
            }
        }

        return $constructor->stmts === [];
    }

    /**
     * Whether a property's type is one whose meaning its name can't give: a nullable one, a float or a flag.
     */
    private static function needsLine(\ReflectionProperty $property): bool
    {
        $type = $property->getType();
        if ($type === null || (!$property->isPublic() && !$property->isPromoted())) {
            return false;
        }

        return $type->allowsNull() || \in_array((string) $type, ['float', 'bool'], true);
    }

    /**
     * Whether a constructor docblock has an `@param` line for a parameter.
     */
    private static function documentsParam(string $constructorDoc, string $name): bool
    {
        return \preg_match('/@param\b[^\n]*\$'.\preg_quote($name, '/').'\b/', $constructorDoc) === 1;
    }

    /**
     * The error for a member that has no summary.
     *
     * @param \ReflectionClass<object> $native
     */
    private static function missing(\ReflectionClass $native, string $member, int $line): IdentifierRuleError
    {
        return self::error(\sprintf('%s::%s needs a one-line summary.', $native->getName(), $member), $line);
    }

    /**
     * An error of this rule.
     */
    private static function error(string $message, int $line): IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)->identifier('alsoasked.docSummary')->line($line)->build();
    }

    /**
     * Whether a member is documented: it has a summary, or it is marked `@internal`.
     */
    private static function isDocumented(false|string|null $doc): bool
    {
        return self::isInternal($doc) || self::hasSummary($doc);
    }

    /**
     * Whether a doc comment marks its element `@internal`.
     */
    private static function isInternal(false|string|null $doc): bool
    {
        return \is_string($doc) && \preg_match('/^\s*\*?\s*@internal\b/m', $doc) === 1;
    }

    /**
     * Whether a doc comment opens with a one-line summary: one line of text before any blank line or tag.
     */
    private static function hasSummary(false|string|null $doc): bool
    {
        if (!\is_string($doc)) {
            return false;
        }
        $paragraph = [];
        foreach (self::textLines($doc) as $text) {
            if ($text === '' && $paragraph === []) {
                continue;
            }
            if ($text === '' || \str_starts_with($text, '@')) {
                break;
            }
            $paragraph[] = $text;
        }

        return \count($paragraph) === 1;
    }

    /**
     * The lines of a doc comment without its asterisks and the space around them.
     *
     * @return list<string>
     */
    private static function textLines(string $doc): array
    {
        $lines = [];
        foreach (\explode("\n", $doc) as $line) {
            $text = \trim((string) \preg_replace('#^\s*(/\*\*|\*/|\*)?#', '', $line));
            $lines[] = \trim((string) \preg_replace('#\*/$#', '', $text));
        }

        return $lines;
    }
}

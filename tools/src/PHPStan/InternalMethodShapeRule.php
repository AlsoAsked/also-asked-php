<?php

declare(strict_types=1);

namespace AlsoAsked\Tooling\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\BinaryOp\LogicalXor;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\MatchArm;
use PhpParser\Node\NullableType;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\Case_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Switch_;
use PhpParser\Node\Stmt\While_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Keeps the methods of src/Internal small and honest: at most five parameters, and no boolean that selects what the
 * method does.
 *
 * The constructor of a value object may take as many parameters as it holds. A value object is a readonly class that
 * promotes every parameter of that constructor and has no other method whose body is more than one `return`, so a
 * service with injected collaborators is held to the limit. A boolean that a method only stores or passes on is data,
 * not a flag, so only one that a condition of the method (an `if`, a loop, a `switch`, a `match`, a ternary or a
 * boolean operator) reads is reported, constructors included.
 *
 * @implements Rule<InClassNode>
 */
final class InternalMethodShapeRule implements Rule
{
    private const string NAMESPACE = 'AlsoAsked\Api\Internal\\';

    private const int MAX_PARAMETERS = 5;

    #[\Override]
    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    #[\Override]
    public function processNode(Node $node, Scope $scope): array
    {
        $class = $node->getClassReflection();
        if (!\str_starts_with($class->getName(), self::NAMESPACE)) {
            return [];
        }
        $methods = $node->getOriginalNode()->getMethods();
        $isValueObject = $class->isReadOnly() && self::isValueObject($methods);
        $errors = [];
        foreach ($methods as $method) {
            $name = $class->getName().'::'.$method->name->toString().'()';
            $isValueConstructor = $isValueObject && $method->name->toString() === '__construct'
                && self::promotesEveryParameter($method);
            $errors = [
                ...$errors,
                ...($isValueConstructor ? [] : $this->parameterCountErrors($method, $name)),
                ...$this->flagErrors($method, $name),
            ];
        }

        return $errors;
    }

    /**
     * Whether no method but the constructor does more than return a value.
     *
     * @param list<ClassMethod> $methods
     */
    private static function isValueObject(array $methods): bool
    {
        foreach ($methods as $method) {
            $body = $method->stmts ?? [];
            if ($method->name->toString() !== '__construct' && $body !== [] && !self::isTrivial($body)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a body is one `return`.
     *
     * @param array<Node\Stmt> $body
     */
    private static function isTrivial(array $body): bool
    {
        return \count($body) === 1 && \current($body) instanceof Return_;
    }

    /**
     * Whether every parameter of a method is a promoted property.
     */
    private static function promotesEveryParameter(ClassMethod $method): bool
    {
        foreach ($method->params as $param) {
            if ($param->flags === 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * An error when a method takes more parameters than the limit.
     *
     * @return list<IdentifierRuleError>
     */
    private function parameterCountErrors(ClassMethod $method, string $name): array
    {
        $count = \count($method->params);
        if ($count <= self::MAX_PARAMETERS) {
            return [];
        }
        $message = "{$name} takes {$count} parameters; at most ".self::MAX_PARAMETERS.' are allowed.';

        return [self::error($message, 'parameterCount', $method)];
    }

    /**
     * An error of this rule, at the line of a method.
     */
    private static function error(string $message, string $identifier, ClassMethod $method): IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)
            ->identifier('alsoasked.'.$identifier)
            ->line($method->getStartLine())
            ->build()
        ;
    }

    /**
     * An error for each boolean parameter that a condition of the method reads.
     *
     * @return list<IdentifierRuleError>
     */
    private function flagErrors(ClassMethod $method, string $name): array
    {
        $errors = [];
        foreach ($method->params as $param) {
            $variable = $param->var;
            $isFlag = self::isBool($param) && $variable instanceof Variable && \is_string($variable->name);
            if ($isFlag && self::isRead($method, $variable)) {
                $message = "{$name} takes the boolean flag \${$variable->name}; make two methods instead.";
                $errors[] = self::error($message, 'boolFlag', $method);
            }
        }

        return $errors;
    }

    /**
     * Whether a parameter is declared `bool` or `?bool`.
     */
    private static function isBool(Param $param): bool
    {
        $type = $param->type instanceof NullableType ? $param->type->type : $param->type;

        return $type instanceof Identifier && $type->toLowerString() === 'bool';
    }

    /**
     * Whether a condition of the method, a negation or a boolean operation uses the variable.
     */
    private static function isRead(ClassMethod $method, Variable $variable): bool
    {
        $finder = new NodeFinder();
        $conditions = $finder->find($method->stmts ?? [], static fn (Node $node): bool => self::isCondition($node));
        foreach ($conditions as $condition) {
            $uses = $finder->findFirst(
                self::testedPart($condition),
                static fn (Node $inner): bool => $inner instanceof Variable && $inner->name === $variable->name,
            );
            if ($uses !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a node tests a value: an `if`, any loop, a `switch`, a `match`, a ternary, a negation or `&&` and `||`.
     */
    private static function isCondition(Node $node): bool
    {
        return $node instanceof If_ || $node instanceof ElseIf_ || $node instanceof While_ || $node instanceof Do_
            || $node instanceof For_ || $node instanceof Switch_ || $node instanceof Case_ || $node instanceof Ternary
            || $node instanceof Match_ || $node instanceof MatchArm || $node instanceof BooleanNot
            || $node instanceof BooleanAnd || $node instanceof BooleanOr || $node instanceof LogicalAnd
            || $node instanceof LogicalOr || $node instanceof LogicalXor;
    }

    /**
     * The part of a condition that is tested: its condition, or its operands.
     *
     * @return list<Node>
     */
    private static function testedPart(Node $condition): array
    {
        return match (true) {
            $condition instanceof BooleanNot => [$condition->expr],
            $condition instanceof BooleanAnd, $condition instanceof BooleanOr, $condition instanceof LogicalAnd,
            $condition instanceof LogicalOr, $condition instanceof LogicalXor => [$condition->left, $condition->right],
            $condition instanceof If_, $condition instanceof ElseIf_, $condition instanceof While_,
            $condition instanceof Do_, $condition instanceof Switch_, $condition instanceof Match_,
            $condition instanceof Ternary => [$condition->cond],
            $condition instanceof Case_ => $condition->cond === null ? [] : [$condition->cond],
            $condition instanceof For_ => \array_values($condition->cond),
            $condition instanceof MatchArm => $condition->conds ?? [],
            default => [],
        };
    }
}

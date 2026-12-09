<?php

declare(strict_types=1);

namespace AlsoAsked\Tooling\Architecture;

use PHPat\Selector\Selector;
use PHPat\Test\Attributes\TestRule;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;

/**
 * The dependency rules of the SDK's namespaces, checked by PHPStan through phpat.
 */
final class Layering
{
    /**
     * The SDK never reaches into its tests or its tooling.
     */
    #[TestRule]
    public function sdkIsIndependentOfTestsAndTooling(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('AlsoAsked\Api'))
            ->excluding(Selector::inNamespace('AlsoAsked\Api\Tests'))
            ->shouldNot()->dependOn()
            ->classes(Selector::inNamespace('AlsoAsked\Api\Tests'), Selector::inNamespace('AlsoAsked\Tooling'))
            ->because('the SDK ships without its tests or tooling')
        ;
    }

    /**
     * Every class is final, so a caller can't extend it, except the two exception bases that are extended.
     * php-cs-fixer's final_class would make those final too, so this rule names the exceptions.
     */
    #[TestRule]
    public function classesAreFinal(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::AllOf(Selector::isStandardClass(), Selector::inNamespace('AlsoAsked\Api')))
            ->excluding(
                Selector::isAbstract(),
                Selector::inNamespace('AlsoAsked\Api\Tests'),
                Selector::classname('AlsoAsked\Api\Exception\ApiException'),
                Selector::classname('AlsoAsked\Api\Exception\ApiConnectionException'),
            )
            ->should()->beFinal()
            ->because('only the exception bases are extended')
        ;
    }
}

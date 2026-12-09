<?php

declare(strict_types=1);

namespace AlsoAsked\Tooling\Architecture;

use PHPat\Selector\Selector;
use PHPat\Selector\SelectorInterface;
use PHPat\Test\Attributes\TestRule;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;

/**
 * The dependency rules of the SDK's namespaces, checked by PHPStan through phpat.
 *
 * Under `Internal` the layers are Time, Decode, Http (with its Transport adapters), Error, Retry and Operation, and a
 * layer depends only on layers named here:
 *
 * - Time depends on no other layer, and Decode only on the public models.
 * - Http reads Time and Decode; the transports read Http and Time.
 * - Error reads Http, Decode and Time, and Retry reads those and Error; only Retry and the wiring name a transport.
 * - Operation may read every layer.
 *
 * `Config`, `Defaults` and `Seams` read Time only, and only Retry and Operation (and the wiring) may read `Config`
 * or `Seams`. `ClientFactory` and `Engine` are the top: nothing below names them, and only `ClientFactory` names the
 * public client facade.
 */
final class Layering
{
    private const string ROOT = 'AlsoAsked\Api\\';

    private const string INTERNAL = self::ROOT.'Internal\\';

    /**
     * The SDK never reaches into its tests or its tooling.
     */
    #[TestRule]
    public function sdkIsIndependentOfTestsAndTooling(): Rule
    {
        return PHPat::rule()
            ->classes(self::within('', excluding: ['Tests']))
            ->shouldNot()->dependOn()
            ->classes(self::within('Tests'), Selector::inNamespace('AlsoAsked\Tooling'))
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
            ->classes(Selector::AllOf(
                Selector::inNamespace(self::ROOT),
                Selector::NoneOf(
                    Selector::isInterface(),
                    Selector::isTrait(),
                    Selector::isEnum(),
                    Selector::isAbstract(),
                ),
            ))
            ->excluding(
                Selector::inNamespace(self::ROOT.'Tests'),
                Selector::classname(self::ROOT.'Exception\ApiException'),
                Selector::classname(self::ROOT.'Exception\ApiConnectionException'),
            )
            ->should()->beFinal()
            ->because('only the exception bases are extended')
        ;
    }

    /**
     * Time depends on no other layer.
     */
    #[TestRule]
    public function timeDependsOnNothingInternal(): Rule
    {
        return self::layer('Time', ['Decode', 'Http', 'Error', 'Retry', 'Operation']);
    }

    /**
     * Decode turns JSON into models and knows no other layer.
     */
    #[TestRule]
    public function decodeKnowsOnlyTheModels(): Rule
    {
        return self::layer('Decode', ['Time', 'Http', 'Error', 'Retry', 'Operation']);
    }

    /**
     * Http is one exchange: it reads Time and Decode, and knows nothing of errors, retries or operations.
     */
    #[TestRule]
    public function httpIsBelowErrorsAndRetries(): Rule
    {
        return PHPat::rule()
            ->classes(self::within('Internal\Http', excluding: ['Internal\Http\Transport']))
            ->shouldNot()->dependOn()
            ->classes(
                self::within('Internal\Http\Transport'),
                ...self::namespaces(['Error', 'Retry', 'Operation']),
                ...self::wiring(),
            )
            ->because('an HTTP exchange knows nothing of the retries and errors above it')
        ;
    }

    /**
     * The transports adapt HTTP clients and know only Http and Time.
     */
    #[TestRule]
    public function transportsKnowOnlyHttpAndTime(): Rule
    {
        return self::layer('Http\Transport', ['Decode', 'Error', 'Retry', 'Operation']);
    }

    /**
     * Errors are built from responses and know nothing of the retries that raise them.
     */
    #[TestRule]
    public function errorsAreBelowRetries(): Rule
    {
        return PHPat::rule()
            ->classes(self::within('Internal\Error'))
            ->shouldNot()->dependOn()
            ->classes(
                self::within('Internal\Http\Transport'),
                ...self::namespaces(['Retry', 'Operation']),
                ...self::wiring(),
            )
            ->because('the error factory reads a CallFacts snapshot, never the retry state')
        ;
    }

    /**
     * Retries know nothing of the operations that start them.
     */
    #[TestRule]
    public function retriesAreBelowOperations(): Rule
    {
        return PHPat::rule()
            ->classes(self::within('Internal\Retry'))
            ->shouldNot()->dependOn()
            ->classes(
                Selector::classname(self::INTERNAL.'ClientFactory'),
                Selector::classname(self::INTERNAL.'Engine'),
                ...self::namespaces(['Operation']),
            )
            ->because('a call is built by an operation and sent by the requester, not the other way round')
        ;
    }

    /**
     * Operations are wired by the factory and know nothing of it.
     */
    #[TestRule]
    public function operationsDoNotKnowTheWiring(): Rule
    {
        return PHPat::rule()
            ->classes(self::within('Internal\Operation'))
            ->shouldNot()->dependOn()
            ->classes(Selector::classname(self::INTERNAL.'ClientFactory'), Selector::classname(self::INTERNAL.'Engine'))
            ->because('the wiring is the top of the layers')
        ;
    }

    /**
     * Only the retries and the wiring name a transport: no other layer and no public class does.
     */
    #[TestRule]
    public function transportsNamedOnlyByRetryAndWiring(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::AllOf(
                Selector::inNamespace(self::ROOT),
                Selector::NoneOf(
                    self::within('Internal\Retry'),
                    self::within('Internal\Http\Transport'),
                    self::within('Tests'),
                    Selector::classname(self::INTERNAL.'ClientFactory'),
                ),
            ))
            ->shouldNot()->dependOn()
            ->classes(self::within('Internal\Http\Transport'))
            ->because('a transport is chosen by the wiring and used by the requester, and nothing else sends a request')
        ;
    }

    /**
     * Internal code never names the public facades, except the factory that builds the client.
     */
    #[TestRule]
    public function internalNeverNamesPublicFacades(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::AllOf(
                self::within('Internal'),
                Selector::NoneOf(Selector::classname(self::INTERNAL.'ClientFactory')),
            ))
            ->shouldNot()->dependOn()
            ->classes(
                Selector::classname(self::ROOT.'AlsoAskedClient'),
                Selector::classname(self::ROOT.'Webhooks'),
                self::within('Testing'),
            )
            ->because('the internals sit below the public facades that call them')
        ;
    }

    /**
     * The configuration, the defaults and the seams read Time only.
     */
    #[TestRule]
    public function configurationKnowsOnlyTime(): Rule
    {
        return PHPat::rule()
            ->classes(
                Selector::classname(self::INTERNAL.'Config'),
                Selector::classname(self::INTERNAL.'Defaults'),
                Selector::classname(self::INTERNAL.'Seams'),
            )
            ->shouldNot()->dependOn()
            ->classes(...self::namespaces(['Decode', 'Http', 'Error', 'Retry', 'Operation']))
            ->because('configuration is read by the layers, it never reads them')
        ;
    }

    /**
     * The public models and enums use Internal only for the trait that leaves `meta` out of their serialised form.
     */
    #[TestRule]
    public function modelsUseInternalOnlyForTheMetaTrait(): Rule
    {
        return PHPat::rule()
            ->classes(self::within('Model'), self::within('Enum'))
            ->shouldNot()->dependOn()
            ->classes(Selector::inNamespace(self::INTERNAL))
            ->excluding(Selector::classname(self::INTERNAL.'ExcludesMeta'))
            ->because('the models are the public data and carry no behaviour of the internals')
        ;
    }

    /**
     * The exceptions use Internal only for the context that every error carries.
     */
    #[TestRule]
    public function exceptionsUseInternalOnlyForTheContext(): Rule
    {
        return PHPat::rule()
            ->classes(self::within('Exception'))
            ->shouldNot()->dependOn()
            ->classes(Selector::inNamespace(self::INTERNAL))
            ->excluding(Selector::classname(self::INTERNAL.'Error\ErrorContext'))
            ->because('the exceptions are the public errors and carry no behaviour of the internals')
        ;
    }

    /**
     * A layer that depends on none of the given layers, nor on the wiring.
     *
     * @param string $layer the layer, relative to `Internal`
     * @param list<string> $forbidden the layers it may not depend on, relative to `Internal`
     */
    private static function layer(string $layer, array $forbidden): Rule
    {
        return PHPat::rule()
            ->classes(self::within('Internal\\'.$layer))
            ->shouldNot()->dependOn()
            ->classes(...self::namespaces($forbidden), ...self::wiring())
            ->because("{$layer} is below the layers it may not name")
        ;
    }

    /**
     * The classes of a namespace relative to the SDK's, less any given sub-namespaces.
     *
     * @param list<string> $excluding
     */
    private static function within(string $namespace, array $excluding = []): SelectorInterface
    {
        $selector = Selector::inNamespace(self::ROOT.$namespace);
        if ($excluding === []) {
            return $selector;
        }
        $others = \array_map(self::sdkNamespace(...), $excluding);

        return Selector::AllOf($selector, Selector::NoneOf(...$others));
    }

    /**
     * The selector of a namespace relative to the SDK's.
     */
    private static function sdkNamespace(string $namespace): SelectorInterface
    {
        return Selector::inNamespace(self::ROOT.$namespace);
    }

    /**
     * The selectors of layers of Internal.
     *
     * @param list<string> $layers
     *
     * @return list<SelectorInterface>
     */
    private static function namespaces(array $layers): array
    {
        return \array_map(self::internalNamespace(...), $layers);
    }

    /**
     * The selector of a layer of Internal.
     */
    private static function internalNamespace(string $layer): SelectorInterface
    {
        return Selector::inNamespace(self::INTERNAL.$layer);
    }

    /**
     * The classes at the root of Internal that wire the layers together and read the options.
     *
     * @return list<SelectorInterface>
     */
    private static function wiring(): array
    {
        return [
            Selector::classname(self::INTERNAL.'ClientFactory'),
            Selector::classname(self::INTERNAL.'Engine'),
            Selector::classname(self::INTERNAL.'Config'),
            Selector::classname(self::INTERNAL.'Seams'),
        ];
    }
}

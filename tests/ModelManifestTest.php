<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Enum\WebhookFormatValue;
use AlsoAsked\Api\Internal\Decode\AccountHydrator;
use AlsoAsked\Api\Internal\Decode\Coerce;
use AlsoAsked\Api\Internal\Decode\DecodeFailure;
use AlsoAsked\Api\Internal\Decode\FieldErrorHydrator;
use AlsoAsked\Api\Internal\Decode\SearchHydrator;
use AlsoAsked\Api\Internal\Decode\SearchPageHydrator;
use AlsoAsked\Api\Internal\Decode\WebhookEventHydrator;
use AlsoAsked\Api\Internal\Http\MetaCopy;
use AlsoAsked\Api\Internal\Http\Response;
use AlsoAsked\Api\Model\Coordinates;
use AlsoAsked\Api\Model\RateLimit;
use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Model\Search;
use AlsoAsked\Api\Tests\Conformance\Support;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The PHP models follow the contract's model manifest in both directions, including their decoding defaults.
 *
 * @internal
 */
#[CoversNothing]
final class ModelManifestTest extends TestCase
{
    public function testTheModelsMatchTheManifestInBothDirections(): void
    {
        $models = $this->manifestModels();
        $manifestNames = \array_keys($models);
        \sort($manifestNames);
        self::assertSame($manifestNames, self::phpModelNames());

        foreach ($models as $name => $model) {
            self::assertModel((string) $name, $model, $models);
        }
    }

    public function testEveryModelDecodesItsManifestFields(): void
    {
        $models = $this->manifestModels();
        foreach ($models as $name => $model) {
            $actual = self::hydrate((string) $name, self::fixture((string) $name, $models));
            self::assertSame('AlsoAsked\Api\Model\\'.$name, $actual::class);
            self::assertDecodedFields((string) $name, $model, $actual);
        }
    }

    public function testEveryModelDecodesMissingFieldsToTheirManifestDefaults(): void
    {
        $models = $this->manifestModels();
        foreach ($models as $name => $model) {
            foreach (self::fields($model) as $field) {
                self::assertMissingField((string) $name, $field, $models);
            }
        }
    }

    public function testEveryJsonModelDecodesNullFieldsLikeMissingFields(): void
    {
        $models = $this->manifestModels();
        foreach ($models as $name => $model) {
            if (($model['fromHeaders'] ?? false) === true) {
                continue;
            }
            foreach (self::fields($model) as $field) {
                self::assertNullField((string) $name, $field, $models);
            }
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function manifestModels(): array
    {
        if (!Support::present()) {
            if (Support::inCi()) {
                self::fail('The conformance submodule is empty; run git submodule update --init');
            }
            self::markTestSkipped('Run git submodule update --init for the model manifest.');
        }
        $data = Support::json(Support::root().'/spec/models.json');
        $models = $data['models'] ?? null;
        \assert(\is_array($models));
        $out = [];
        foreach ($models as $name => $model) {
            \assert(\is_array($model));
            $out[(string) $name] = self::stringKeyed($model);
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private static function phpModelNames(): array
    {
        $files = \glob(\dirname(__DIR__).'/src/Model/*.php');
        self::assertIsArray($files);
        $names = \array_map(static fn (string $path): string => \basename($path, '.php'), $files);
        \sort($names);

        return $names;
    }

    /**
     * @param array<string, mixed> $model
     * @param array<string, array<string, mixed>> $models
     */
    private static function assertModel(string $name, array $model, array $models): void
    {
        $class = 'AlsoAsked\Api\Model\\'.$name;
        self::assertTrue(\class_exists($class), $name);
        $reflection = new \ReflectionClass($class);
        $concepts = [];
        foreach (self::fields($model) as $field) {
            $concept = self::fieldString($field, 'concept');
            $concepts[] = $concept;
            self::assertFieldType($reflection, $concept, $field, $model, $models);
        }
        $properties = [];
        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->getDeclaringClass()->getName() !== $reflection->getName()) {
                continue;
            }
            $propertyName = $property->getName();
            if ($propertyName === 'meta' && \in_array($name, ['Account', 'Search', 'SearchPage'], true)) {
                continue;
            }
            $properties[] = $propertyName;
        }
        \sort($concepts);
        \sort($properties);
        self::assertSame($concepts, $properties, $name.' concept fields');
    }

    /**
     * @param \ReflectionClass<object> $reflection
     * @param array<string, mixed> $field
     * @param array<string, mixed> $model
     * @param array<string, array<string, mixed>> $models
     */
    private static function assertFieldType(\ReflectionClass $reflection, string $concept, array $field, array $model, array $models): void
    {
        self::assertTrue($reflection->hasProperty($concept), $reflection->getName().'::'.$concept);
        $type = $reflection->getProperty($concept)->getType();
        self::assertInstanceOf(\ReflectionNamedType::class, $type);
        $expected = self::expectedPhpType($field, $model);
        self::assertSame($expected['name'], $type->getName(), $reflection->getName().'::'.$concept);
        self::assertSame($expected['nullable'], $type->allowsNull(), $reflection->getName().'::'.$concept);
        if (self::kindOf(self::typeOf($field)) === 'list') {
            self::assertListItemDocblock($reflection, $concept, self::typeOf($field), $models);
        }
    }

    /**
     * @param \ReflectionClass<object> $reflection
     * @param array<string, mixed> $type
     * @param array<string, array<string, mixed>> $models
     */
    private static function assertListItemDocblock(\ReflectionClass $reflection, string $concept, array $type, array $models): void
    {
        $items = $type['items'] ?? null;
        \assert(\is_array($items));

        /** @var array<string, mixed> $items */
        $constructor = $reflection->getConstructor();
        self::assertNotNull($constructor);
        $doc = $constructor->getDocComment();
        self::assertIsString($doc);
        $pattern = '/@param\s+list<([^>]+)>\s+\$'.\preg_quote($concept, '/').'\b/';
        self::assertSame(1, \preg_match($pattern, $doc, $matches), $reflection->getName().'::'.$concept);
        self::assertSame(self::expectedDocItem($items, $models), \ltrim($matches[1] ?? '', '\\'));
    }

    /**
     * @param array<string, mixed> $items
     * @param array<string, array<string, mixed>> $models
     */
    private static function expectedDocItem(array $items, array $models): string
    {
        $kind = self::kindOf($items);
        if ($kind === 'string' || $kind === 'integer' || $kind === 'boolean' || $kind === 'number') {
            return ['string' => 'string', 'integer' => 'int', 'boolean' => 'bool', 'number' => 'float'][$kind];
        }
        $name = self::typeName($items);
        if ($kind === 'model') {
            self::assertArrayHasKey($name, $models);

            return $name;
        }
        self::assertSame('enum', $kind);

        return $name.'Value';
    }

    /**
     * @param array<string, mixed> $field
     * @param array<string, mixed> $model
     *
     * @return array{name: string, nullable: bool}
     */
    private static function expectedPhpType(array $field, array $model): array
    {
        $type = self::typeOf($field);
        $kind = self::kindOf($type);
        $name = match ($kind) {
            'string' => 'string',
            'boolean' => 'bool',
            'integer' => 'int',
            'number' => 'float',
            'datetime' => 'DateTimeImmutable',
            'enum' => 'AlsoAsked\Api\Enum\\'.self::typeName($type).'Value',
            'model' => 'AlsoAsked\Api\Model\\'.self::typeName($type),
            'list' => 'array',
            default => self::fail('Unexpected manifest type '.$kind),
        };
        if ($kind === 'enum' || $kind === 'model') {
            self::assertTrue(\class_exists($name), $name);
        }

        return ['name' => $name, 'nullable' => self::nullable($field, $model)];
    }

    /**
     * @param array<string, mixed> $field
     * @param array<string, mixed> $model
     */
    private static function nullable(array $field, array $model): bool
    {
        if (\array_key_exists('modelNullable', $field)) {
            $nullable = $field['modelNullable'];
            \assert(\is_bool($nullable));

            return $nullable;
        }
        $fromHeaders = $model['fromHeaders'] ?? false;
        \assert(\is_bool($fromHeaders));
        if ($fromHeaders) {
            $optional = $field['optional'] ?? false;
            \assert(\is_bool($optional));

            return $optional;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $model
     */
    private static function assertDecodedFields(string $name, array $model, object $actual): void
    {
        $values = \get_object_vars($actual);
        foreach (self::fields($model) as $field) {
            $concept = self::fieldString($field, 'concept');
            if ($concept === 'search') {
                $search = $values[$concept] ?? null;
                self::assertInstanceOf(Search::class, $search);
                self::assertSame('value', $search->id);

                continue;
            }
            if ($concept === 'format') {
                $format = $values[$concept] ?? null;
                self::assertInstanceOf(WebhookFormatValue::class, $format);
                self::assertSame('v1.1', $format->value);

                continue;
            }
            self::assertArrayHasKey($concept, $values, $name.'.'.$concept);
            self::assertSampleValue($values[$concept], self::typeOf($field), $name.'.'.$concept, $concept);
        }
    }

    /**
     * @param array<string, mixed> $type
     */
    private static function assertSampleValue(mixed $value, array $type, string $where, string $concept = ''): void
    {
        $kind = self::kindOf($type);
        match ($kind) {
            'string' => self::assertSame('value', $value, $where),
            'boolean' => self::assertTrue($value, $where),
            'integer' => self::assertSame(7, $value, $where),
            'number' => self::assertEqualsWithDelta($concept === 'longitude' ? 2.5 : 1.5, $value, 0.000001, $where),
            'datetime' => self::assertDateTime($value, $type, $where),
            'enum' => self::assertEnum($value, $type, $where),
            'model' => self::assertModelValue($value, $type, $where),
            'list' => self::assertListValue($value, $type, $where),
            default => self::fail('Unexpected manifest type '.$kind),
        };
    }

    /**
     * @param array<string, mixed> $type
     */
    private static function assertDateTime(mixed $value, array $type, string $where): void
    {
        self::assertInstanceOf(\DateTimeImmutable::class, $value, $where);
        $from = $type['from'] ?? null;
        $timestamp = \is_string($from) && \str_contains($from, 'Unix') ? 1_796_126_400 : 1_796_128_496;
        self::assertSame($timestamp, $value->getTimestamp(), $where);
    }

    /**
     * @param array<string, mixed> $type
     */
    private static function assertEnum(mixed $value, array $type, string $where): void
    {
        $class = 'AlsoAsked\Api\Enum\\'.self::typeName($type).'Value';
        self::assertClassOf($class, $value, $where);
        $sample = self::sampleEnum($type);
        $properties = \get_object_vars($value);
        self::assertSame($sample, $properties['value'] ?? null, $where);
    }

    /**
     * @param array<string, mixed> $type
     */
    private static function assertModelValue(mixed $value, array $type, string $where): void
    {
        $name = self::typeName($type);
        self::assertClassOf('AlsoAsked\Api\Model\\'.$name, $value, $where);
        if ($name === 'Coordinates') {
            self::assertInstanceOf(Coordinates::class, $value, $where);
            self::assertSame(1.5, $value->latitude, $where);
            self::assertSame(2.5, $value->longitude, $where);
        } elseif ($name === 'RateLimit') {
            self::assertInstanceOf(RateLimit::class, $value, $where);
            self::assertSame(7, $value->limit, $where);
            self::assertSame(7, $value->remaining, $where);
            self::assertSame(1_796_126_400, $value->resetAt->getTimestamp(), $where);
        } elseif ($name === 'Search') {
            self::assertInstanceOf(Search::class, $value, $where);
            self::assertSame('value', $value->id, $where);
        }
    }

    /**
     * @param array<string, mixed> $type
     */
    private static function assertListValue(mixed $value, array $type, string $where): void
    {
        self::assertIsArray($value, $where);
        $items = $type['items'] ?? null;
        \assert(\is_array($items));

        /** @var array<string, mixed> $items */
        $kind = self::kindOf($items);
        if ($kind === 'string') {
            self::assertSame(['value'], $value, $where);
        } elseif ($kind === 'integer') {
            self::assertSame([7], $value, $where);
        } else {
            self::assertSame('model', $kind, $where);
            self::assertNotSame([], $value, $where);
            foreach ($value as $item) {
                self::assertClassOf('AlsoAsked\Api\Model\\'.self::typeName($items), $item, $where);
            }
        }
    }

    /**
     * @param array<string, mixed> $field
     * @param array<string, array<string, mixed>> $models
     */
    private static function assertMissingField(string $name, array $field, array $models): void
    {
        $wire = $field['wire'] ?? null;
        if ($wire === null || $wire === '*' || !\array_key_exists('missing', $field)) {
            return;
        }
        $missing = $field['missing'];
        if ($missing === 'derived' || $missing === 'the remaining fields, decoded as Search') {
            return;
        }
        $fixture = self::fixture($name, $models);
        self::removeField($fixture, $field);
        if ($missing === 'error' || $missing === 'malformed') {
            try {
                self::hydrate($name, $fixture);
                self::fail($name.'.'.self::fieldString($field, 'concept').' should fail without a value');
            } catch (DecodeFailure $failure) {
                self::assertNotSame('', $failure->getMessage());
            }

            return;
        }
        $actual = self::hydrate($name, $fixture);
        $values = \get_object_vars($actual);
        $concept = self::fieldString($field, 'concept');
        self::assertArrayHasKey($concept, $values);
        self::assertMissingValue($values[$concept], $field, $name.'.'.$concept);
    }

    /**
     * @param array<string, mixed> $field
     * @param array<string, array<string, mixed>> $models
     */
    private static function assertNullField(string $name, array $field, array $models): void
    {
        $wire = $field['wire'] ?? null;
        if ($wire === null || $wire === '*' || !\array_key_exists('missing', $field)) {
            return;
        }
        $missing = $field['missing'];
        if ($missing === 'derived' || $missing === 'the remaining fields, decoded as Search') {
            return;
        }
        $fixture = self::fixture($name, $models);
        self::setField($fixture, $field, null);
        $concept = self::fieldString($field, 'concept');
        $isId = $missing === 'error' || ($name === 'WebhookEvent' && $concept === 'eventId');
        if ($isId) {
            try {
                self::hydrate($name, $fixture);
                self::fail($name.'.'.$concept.' should fail with null');
            } catch (DecodeFailure $failure) {
                self::assertNotSame('', $failure->getMessage());
            }

            return;
        }
        $actual = self::hydrate($name, $fixture);
        $values = \get_object_vars($actual);
        self::assertArrayHasKey($concept, $values);
        self::assertMissingValue($values[$concept], $field, $name.'.'.$concept);
    }

    /**
     * @param array<string, mixed> $fixture
     * @param array<string, mixed> $field
     */
    private static function setField(array &$fixture, array $field, mixed $value): void
    {
        $wire = $field['wire'] ?? null;
        if (\is_array($wire)) {
            foreach ($wire as $name) {
                \assert(\is_string($name));
                $fixture[$name] = $value;
            }

            return;
        }
        \assert(\is_string($wire));
        $fixture[$wire] = $value;
    }

    /**
     * @param array<string, mixed> $fixture
     * @param array<string, mixed> $field
     */
    private static function removeField(array &$fixture, array $field): void
    {
        $wire = $field['wire'] ?? null;
        if (\is_array($wire)) {
            foreach ($wire as $name) {
                \assert(\is_string($name));
                unset($fixture[$name]);
            }

            return;
        }
        \assert(\is_string($wire));
        if ($wire === 'X-RateLimit-*') {
            unset(
                $fixture['X-RateLimit-Limit'],
                $fixture['X-RateLimit-Remaining'],
                $fixture['X-RateLimit-Reset'],
            );

            return;
        }
        unset($fixture[$wire]);
    }

    /**
     * @param array<string, mixed> $field
     */
    private static function assertMissingValue(mixed $value, array $field, string $where): void
    {
        \assert(\array_key_exists('missing', $field));
        $missing = $field['missing'];
        if ($missing === null) {
            self::assertNull($value, $where);

            return;
        }
        if ($missing === false) {
            self::assertFalse($value, $where);

            return;
        }
        if ($missing === 0) {
            self::assertSame(0, $value, $where);

            return;
        }
        if ($missing === []) {
            self::assertSame([], $value, $where);

            return;
        }
        if ($missing === '') {
            $type = self::typeOf($field);
            if (self::kindOf($type) === 'enum') {
                $class = 'AlsoAsked\Api\Enum\\'.self::typeName($type).'Value';
                self::assertClassOf($class, $value, $where);
                $properties = \get_object_vars($value);
                self::assertSame('', $properties['value'] ?? null, $where);
            } else {
                self::assertSame('', $value, $where);
            }

            return;
        }
        if ($missing === '1970-01-01T00:00:00Z') {
            self::assertInstanceOf(\DateTimeImmutable::class, $value, $where);
            self::assertSame(0, $value->getTimestamp(), $where);

            return;
        }
        self::fail('Unexpected missing description '.$where);
    }

    /**
     * @param array<string, array<string, mixed>> $models
     *
     * @return array<string, mixed>
     */
    private static function fixture(string $name, array $models, int $depth = 0): array
    {
        if ($name === 'WebhookEvent') {
            return self::webhookFixture($models);
        }
        if ($name === 'ResponseMeta') {
            return self::responseMetaFixture($models);
        }
        if ($name === 'Coordinates') {
            return ['latitude' => 1.5, 'longitude' => 2.5];
        }
        self::assertArrayHasKey($name, $models);
        $fixture = [];
        foreach (self::fields($models[$name]) as $field) {
            $wire = $field['wire'] ?? null;
            if ($wire === null || $wire === '*') {
                continue;
            }
            $concept = self::fieldString($field, 'concept');
            if (\is_array($wire)) {
                $sample = self::sampleValue($field, $models, $depth);
                \assert(\is_array($sample));
                foreach ($wire as $key) {
                    \assert(\is_string($key));
                    $fixture[$key] = $sample[$key] ?? null;
                }

                continue;
            }
            \assert(\is_string($wire));
            if ($name === 'Result' && $concept === 'results' && $depth > 0) {
                $fixture[$wire] = [];

                continue;
            }
            $fixture[$wire] = self::sampleValue($field, $models, $depth);
        }

        return $fixture;
    }

    /**
     * @param array<string, array<string, mixed>> $models
     *
     * @return array<string, mixed>
     */
    private static function webhookFixture(array $models): array
    {
        $fixture = self::fixture('Search', $models);
        foreach (self::fields($models['WebhookEvent'] ?? self::fail('No WebhookEvent model')) as $field) {
            $wire = $field['wire'] ?? null;
            if ($wire === null || $wire === '*') {
                continue;
            }
            \assert(\is_string($wire));
            $fixture[$wire] = self::sampleValue($field, $models, 0);
        }

        return $fixture;
    }

    /**
     * @param array<string, array<string, mixed>> $models
     *
     * @return array<string, mixed>
     */
    private static function responseMetaFixture(array $models): array
    {
        $fixture = [];
        foreach (self::fields($models['ResponseMeta'] ?? self::fail('No ResponseMeta model')) as $field) {
            $wire = self::fieldString($field, 'wire');
            if ($wire === 'X-RateLimit-*') {
                foreach (self::fixture('RateLimit', $models) as $header => $value) {
                    $fixture[$header] = $value;
                }

                continue;
            }
            if ($wire === 'Idempotent-Replayed') {
                $fixture[$wire] = 'true';

                continue;
            }
            $fixture[$wire] = self::sampleValue($field, $models, 0);
        }

        return $fixture;
    }

    /**
     * @param array<string, mixed> $field
     * @param array<string, array<string, mixed>> $models
     */
    private static function sampleValue(array $field, array $models, int $depth): mixed
    {
        $type = self::typeOf($field);
        $kind = self::kindOf($type);
        if ($kind === 'list') {
            $items = $type['items'] ?? null;
            \assert(\is_array($items));

            /** @var array<string, mixed> $items */
            if (self::kindOf($items) === 'model') {
                $itemName = self::typeName($items);
                $childDepth = $itemName === 'Result' ? $depth + 1 : $depth;

                return [self::fixture($itemName, $models, $childDepth)];
            }

            return [self::sampleValue(['type' => $items], $models, $depth)];
        }
        if ($kind === 'model') {
            return self::fixture(self::typeName($type), $models, $depth);
        }

        $from = $type['from'] ?? null;
        $unix = \is_string($from) && \str_contains($from, 'Unix');

        return match ($kind) {
            'string' => 'value',
            'boolean' => true,
            'integer' => 7,
            'number' => 1.5,
            'datetime' => $unix ? '1796126400' : '2026-12-01T12:34:56Z',
            'enum' => self::sampleEnum($type),
            default => self::fail('Unexpected manifest type '.$kind),
        };
    }

    /**
     * @param array<string, mixed> $type
     */
    private static function sampleEnum(array $type): string
    {
        $values = $type['values'] ?? null;
        \assert(\is_array($values));
        $value = $values[0] ?? null;
        \assert(\is_string($value));

        return $value;
    }

    /**
     * @param array<string, mixed> $wire
     */
    private static function hydrate(string $name, array $wire): object
    {
        $meta = new ResponseMeta(null, null, null, null);
        $result = match ($name) {
            'Search' => SearchHydrator::hydrate($wire, $meta),
            'SearchSummary' => SearchPageHydrator::hydrate(['results' => [$wire], 'total' => 1, 'page' => 1], $meta)->results[0] ?? null,
            'SearchPage' => SearchPageHydrator::hydrate($wire, $meta),
            'Query' => SearchHydrator::hydrate(['id' => 's', 'queries' => [$wire]], $meta)->queries[0] ?? null,
            'Result' => SearchHydrator::hydrate(['id' => 's', 'queries' => [['term' => 't', 'results' => [$wire]]]], $meta)->queries[0]->results[0] ?? null,
            'Account' => AccountHydrator::hydrate($wire, $meta),
            'FieldError' => FieldErrorHydrator::hydrate([$wire])[0] ?? null,
            'WebhookEvent' => WebhookEventHydrator::hydrate(\json_encode($wire, JSON_THROW_ON_ERROR)),
            'Coordinates' => Coerce::coordinates($wire),
            'RateLimit' => self::hydrateRateLimit($wire),
            'ResponseMeta' => self::hydrateResponseMeta($wire),
            default => self::fail('No hydrator for '.$name),
        };
        self::assertIsObject($result, $name);

        return $result;
    }

    /**
     * @param array<string, mixed> $wire
     */
    private static function hydrateRateLimit(array $wire): RateLimit
    {
        $headers = [];
        foreach ($wire as $header => $value) {
            \assert(\is_scalar($value));
            $headers[] = [(string) $header, (string) $value];
        }
        $rate = (new Response(200, $headers, ''))->meta()->rateLimit;
        self::assertInstanceOf(RateLimit::class, $rate);

        return $rate;
    }

    /**
     * @param array<string, mixed> $wire
     */
    private static function hydrateResponseMeta(array $wire): ResponseMeta
    {
        $headers = [];
        foreach ($wire as $header => $value) {
            $header = (string) $header;
            if ($header === 'Idempotency-Key (request)' || $header === 'Idempotent-Replayed') {
                continue;
            }
            \assert(\is_scalar($value));
            $headers[] = [$header, (string) $value];
        }
        $key = $wire['Idempotency-Key (request)'] ?? null;
        $key = \is_string($key) ? $key : null;
        $replayed = ($wire['Idempotent-Replayed'] ?? null) === 'true';
        $meta = (new Response(200, $headers, ''))->meta($key);

        return $key === null ? $meta : MetaCopy::withKey($meta, $key, $replayed);
    }

    /**
     * @param array<string, mixed> $model
     *
     * @return list<array<string, mixed>>
     */
    private static function fields(array $model): array
    {
        $fields = $model['fields'] ?? null;
        \assert(\is_array($fields));
        $out = [];
        foreach ($fields as $field) {
            \assert(\is_array($field));
            $out[] = self::stringKeyed($field);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $field
     *
     * @return array<string, mixed>
     */
    private static function typeOf(array $field): array
    {
        $type = $field['type'] ?? null;
        \assert(\is_array($type));

        return self::stringKeyed($type);
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $value): array
    {
        $out = [];
        foreach ($value as $key => $item) {
            $out[(string) $key] = $item;
        }

        return $out;
    }

    /**
     * @phpstan-assert object $value
     */
    private static function assertClassOf(string $class, mixed $value, string $where): void
    {
        self::assertIsObject($value, $where);
        self::assertSame($class, $value::class, $where);
    }

    /**
     * @param array<string, mixed> $value
     */
    private static function kindOf(array $value): string
    {
        $kind = $value['kind'] ?? null;
        \assert(\is_string($kind));

        return $kind;
    }

    /**
     * @param array<string, mixed> $value
     */
    private static function typeName(array $value): string
    {
        $name = $value['name'] ?? null;
        \assert(\is_string($name));

        return $name;
    }

    /**
     * @param array<string, mixed> $field
     */
    private static function fieldString(array $field, string $key): string
    {
        $value = $field[$key] ?? null;
        \assert(\is_string($value));

        return $value;
    }
}
